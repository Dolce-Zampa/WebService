<?php
require_once dirname(__FILE__) . '/../../classes/MlabFactoryApiBaseModuleFrontController.php';
require_once dirname(__FILE__) . '/../../classes/MlabNecklaceCart.php';
require_once dirname(__FILE__) . '/../../classes/MlabFactoryHarnessCart.php';

class webserviceapiorderModuleFrontController extends MlabFactoryApiBaseModuleFrontController
{
    protected function handleRequest()
    {
        $method = strtoupper((string) $_SERVER['REQUEST_METHOD']);
        $this->assertRequestMethod(array('GET', 'POST'));

        if ($method === 'GET') {
            return $this->handleGetRequest();
        }

        $payload = $this->getJsonPayload();
        MlabFactoryApiHelper::requireFields($payload, array('id_cart'));

        if (isset($payload['action']) && $payload['action'] === 'settle_stripe_bank_transfer') {
            return $this->settleStripeBankTransfer($payload);
        }
        if (isset($payload['action']) && $payload['action'] === 'settle_gift_card') {
            return $this->settleGiftCard($payload);
        }

        $cart = new Cart((int) $payload['id_cart']);
        if (!Validate::isLoadedObject($cart)) {
            throw new MlabFactoryApiException('Cart not found.', 404, array('id_cart' => (int) $payload['id_cart']));
        }
        $existingOrderId = (int) Order::getIdByCartId((int) $cart->id);
        $this->assertConfirmationOwner($cart, $payload, $existingOrderId > 0);
        if ($existingOrderId > 0) {
            $order = new Order($existingOrderId);
            if ((int) $order->id_customer !== (int) $cart->id_customer) {
                throw new MlabFactoryApiException('Order owner changed.', 409);
            }
            return ['message' => 'Order already exists for this cart.', 'order' => MlabFactoryApiHelper::serializeOrder($order)];
        }

        if (!count($cart->getProducts())) {
            throw new MlabFactoryApiException('Cart is empty.', 422, array('id_cart' => (int) $cart->id));
        }
        $hasHarness = MlabFactoryHarnessCart::validateCart($this->module, $cart);
        if ($hasHarness && empty($payload['checkout_snapshot_id'])) MlabFactoryHarnessCart::changed();

        // Determine if this is a guest or registered customer
        $isGuest = (int) $cart->id_customer === 0 && (int) $cart->id_guest > 0;

        if ($isGuest) {
            // Guest checkout - create temporary customer from guest and cart data
            $customer = MlabFactoryApiHelper::createCustomerFromGuest($cart, $payload);
        } else {
            // Registered customer
            $customer = MlabFactoryApiHelper::ensureCustomerExists((int) $cart->id_customer);
        }

        if (!empty($payload['delivery_address']) && is_array($payload['delivery_address'])) {
            $deliveryAddress = $isGuest
                ? $this->claimGuestCheckoutAddress($cart, 'id_address_delivery', $customer, $payload['delivery_address'])
                : MlabFactoryApiHelper::ensureAddressForCustomer($customer, $payload['delivery_address']);
            $cart->id_address_delivery = (int) $deliveryAddress->id;
        }

        if (!empty($payload['invoice_address']) && is_array($payload['invoice_address'])) {
            $invoiceAddress = $isGuest
                ? $this->claimGuestCheckoutAddress($cart, 'id_address_invoice', $customer, $payload['invoice_address'])
                : MlabFactoryApiHelper::ensureAddressForCustomer($customer, $payload['invoice_address']);
            $cart->id_address_invoice = (int) $invoiceAddress->id;
        }

        if (!(int) $cart->id_address_delivery || !(int) $cart->id_address_invoice) {
            throw new MlabFactoryApiException('Delivery and invoice addresses are required before finalizing the order.', 422);
        }

        $carrierId = MlabFactoryApiHelper::resolveCarrierId($cart, $payload);
        if ($carrierId > 0) {
            $cart->id_carrier = $carrierId;
            $cart->setDeliveryOption(array((int) $cart->id_address_delivery => $carrierId . ','));
        }

        // Update cart with customer if it was a guest
        if ($isGuest) {
            $cart->id_customer = (int) $customer->id;
        }

        // The cart's secure_key must match the customer's, otherwise PaymentModule::validateOrder()
        // will reject the order with "Secure key does not match" (e.g. guest checkout, where the
        // cart was created before the customer existed and therefore has a different secure_key).
        $cart->secure_key = (string) $customer->secure_key;

        if (!$cart->update()) {
            throw new MlabFactoryApiException('Unable to update cart before order creation.', 500);
        }

        $paymentModuleName = (string) MlabFactoryApiHelper::getValue($payload, 'payment_module', Configuration::get(webserviceapi::CONFIG_PAYMENT_MODULE));
        $paymentModule = MlabFactoryApiHelper::resolvePaymentModule($paymentModuleName);
        $orderStateId = (int) MlabFactoryApiHelper::getValue($payload, 'id_order_state');
        if (!empty($payload['stripe_bank_transfer_pending'])) {
            $pendingState = new OrderState($orderStateId);
            if ($orderStateId <= 0 || $orderStateId === 2
                || !Validate::isLoadedObject($pendingState) || $pendingState->paid || $pendingState->logable || $pendingState->invoice) {
                throw new MlabFactoryApiException('Bank transfer pending state is not configured.', 500);
            }
        }
        $paymentLabel = (string) MlabFactoryApiHelper::getValue($payload, 'payment_label', $paymentModule->displayName);
        $amountPaid = (float) MlabFactoryApiHelper::getValue($payload, 'amount_paid', $cart->getOrderTotal(true, Cart::BOTH));

        $this->context->cart = $cart;
        $this->context->customer = $customer;
        $this->context->currency = new Currency((int) $cart->id_currency);
        $this->context->language = new Language((int) $cart->id_lang);
        $countryState = Address::getCountryAndState((int) $cart->id_address_delivery);
        $countryId = is_array($countryState) && !empty($countryState['id_country'])
            ? (int) $countryState['id_country']
            : (int) Configuration::get('PS_COUNTRY_DEFAULT');
        $this->context->country = new Country($countryId);

        if (!empty($payload['coupon_code'])) {
            $result = $this->applyCouponToCart($cart, trim((string) $payload['coupon_code']));
            if (!$result['success']) {
                throw new MlabFactoryApiException($result['error'], 422);
            }
        }
        foreach ($cart->getCartRules(CartRule::FILTER_ACTION_ALL, false) as $existing) {
            $error = MlabFactoryCoupon::error(new CartRule((int) $existing['id_cart_rule']), $cart, $this->context);
            if ($error !== null) {
                throw new MlabFactoryApiException($error, 422);
            }
        }
        if (!array_key_exists('amount_paid', $payload)) {
            $amountPaid = (float) $cart->getOrderTotal(true, Cart::BOTH);
        }
        $hasNecklaces = MlabNecklaceCart::validateCart($cart, false);
        $checkoutSnapshotId = (string) MlabFactoryApiHelper::getValue($payload, 'checkout_snapshot_id', '');
        if ($hasNecklaces && $checkoutSnapshotId === '') {
            throw new MlabFactoryApiException('An immutable checkout snapshot is required for necklaces.', 409);
        }
        if ($checkoutSnapshotId !== '') {
            // A paid snapshot is immutable. In particular, the legacy generic
            // fee product must never be used to reconcile a protected cart.
            MlabFactoryHarnessCart::validateCart($this->module, $cart);
            $this->assertCheckoutSnapshotMatchesCart($cart, $checkoutSnapshotId, $carrierId, $amountPaid, $payload);
        } elseif (count($cart->getCartRules(CartRule::FILTER_ACTION_ALL, false))) {
            if (!is_finite($amountPaid) || $amountPaid < 0 || abs($amountPaid - (float) $cart->getOrderTotal(true, Cart::BOTH)) > 0.01) {
                throw new MlabFactoryApiException('Paid amount does not match the discounted cart total.', 422);
            }
        } else {
            $this->addCustomCartRule($cart, $amountPaid);
        }


        $paymentModule->validateOrder(
            (int) $cart->id,
            $orderStateId,
            $amountPaid,
            $paymentLabel,
            null,
            array(),
            (int) $cart->id_currency,
            false,
            $customer->secure_key
        );

        $orderId = (int) $paymentModule->currentOrder;
        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order)) {
            throw new MlabFactoryApiException('Order was not created.', 500, array('id_cart' => (int) $cart->id));
        }

        MlabNecklaceCart::captureOrder($order, $cart);
        return array(
            'message' => 'Order finalized successfully.',
            'order' => MlabFactoryApiHelper::serializeOrder($order),
            'cart' => MlabFactoryApiHelper::serializeCart($cart),
            'guest_registered' => $isGuest,
        );
    }

    /** Complete a pending order only after both payment sources are recorded. */
    private function settleGiftCard(array $payload)
    {
        $cartId = (int) $payload['id_cart'];
        $snapshotId = (string) ($payload['checkout_snapshot_id'] ?? '');
        $pendingState = (int) ($payload['pending_state_id'] ?? 0);
        if ($cartId <= 0 || !preg_match('/^[a-f0-9]{32}$/D', $snapshotId) || $pendingState <= 0 || $pendingState === 2) {
            throw new MlabFactoryApiException('Invalid gift card settlement.', 422);
        }
        $lockName = 'mlabgc-settle-' . $cartId;
        $db = Db::getInstance();
        if ((int) $db->getValue("SELECT GET_LOCK('" . pSQL($lockName) . "', 5)") !== 1) {
            throw new MlabFactoryApiException('Order settlement is busy.', 409);
        }
        try {
            $snapshot = $db->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'stripe_checkout_snapshots` WHERE `id`=\''
                . pSQL($snapshotId) . '\' AND `cart_id`=' . $cartId);
            if (!$snapshot || empty($snapshot['gift_card_payment_verified_at'])) {
                throw new MlabFactoryApiException('Gift card payment is not verified.', 409);
            }
            $verification = json_decode((string) $snapshot['verification_payload'], true);
            $gift = $verification['gift_card'] ?? null;
            $reservationId = $gift['reservation_id'] ?? null;
            $giftCents = $gift['gift_card_cents'] ?? null;
            $stripeCents = $gift['stripe_cents'] ?? null;
            $platformCents = $gift['platform_cents'] ?? 0;
            $totalCents = $verification['totals']['grand_total_cents'] ?? null;
            if (!is_string($reservationId) || !preg_match('/^[a-f0-9]{32}$/D', $reservationId)
                || $reservationId !== ($snapshot['gift_card_reservation_id'] ?? null)
                || !is_int($giftCents) || $giftCents <= 0 || !is_int($stripeCents) || $stripeCents < 0
                || !is_int($platformCents) || $platformCents < 0 || $platformCents >= 50
                || ($platformCents > 0 && $stripeCents !== 0)
                || !is_int($totalCents) || $giftCents + $stripeCents + $platformCents !== $totalCents) {
                throw new MlabFactoryApiException('Invalid gift card checkout snapshot.', 409);
            }
            $rows = $db->executeS('SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_cart`=' . $cartId);
            if (!is_array($rows) || count($rows) !== 1) {
                throw new MlabFactoryApiException('Order requires manual reconciliation.', 409);
            }
            $order = new Order((int) $rows[0]['id_order']);
            $reservation = $db->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'mlabgc_reservations` WHERE `id`=\''
                . pSQL($reservationId) . '\' AND `id_shop`=' . (int) $order->id_shop);
            if (!Validate::isLoadedObject($order) || !$reservation || $reservation['status'] !== 'captured'
                || (int) $reservation['order_id'] !== (int) $order->id || (int) $reservation['cart_id'] !== $cartId
                || (int) $reservation['amount_cents'] !== $giftCents || (int) $reservation['refunded_cents'] !== 0
                || $this->minorAmount($order->total_paid_tax_incl) !== $totalCents
                || strtoupper((string) (new Currency((int) $order->id_currency))->iso_code) !== (string) $verification['currency']) {
                throw new MlabFactoryApiException('Captured gift card does not match the order.', 409);
            }
            $state = new OrderState($pendingState);
            $paidState = new OrderState(2);
            if (!Validate::isLoadedObject($state) || $state->paid || $state->logable || $state->invoice
                || !Validate::isLoadedObject($paidState) || !$paidState->paid || !$paidState->logable) {
                throw new MlabFactoryApiException('Gift card order states are not configured.', 500);
            }
            $stripeId = (string) ($snapshot['stripe_payment_intent_id'] ?? '');
            if ($stripeCents > 0 && !preg_match('/^pi_[A-Za-z0-9]+$/D', $stripeId)) {
                throw new MlabFactoryApiException('Missing verified Stripe payment.', 409);
            }
            $expected = ['giftcard:' . $reservationId => ['Gift card', $giftCents]];
            if ($stripeCents > 0) {
                $expected[$stripeId] = ['Stripe', $stripeCents];
            }
            if ($platformCents > 0) {
                $expected['platform:' . $reservationId] = ['Contributo piattaforma', $platformCents];
            }
            $recorded = [];
            foreach ($order->getOrderPayments() as $payment) {
                $reference = (string) $payment->transaction_id;
                if (!isset($expected[$reference]) || isset($recorded[$reference])
                    || $this->minorAmount($payment->amount) !== $expected[$reference][1]) {
                    throw new MlabFactoryApiException('Order payment requires manual reconciliation.', 409);
                }
                $recorded[$reference] = true;
            }
            if ((int) $order->current_state !== 2) {
                $outOfStockPending = (int) Configuration::get('PS_OS_OUTOFSTOCK_UNPAID');
                $actualState = new OrderState((int) $order->current_state);
                if (((int) $order->current_state !== $pendingState
                    && ($outOfStockPending <= 0 || (int) $order->current_state !== $outOfStockPending))
                    || !Validate::isLoadedObject($actualState) || $actualState->paid || $actualState->logable || $actualState->invoice
                    || $order->hasInvoice()) {
                    throw new MlabFactoryApiException('Order is no longer awaiting gift card payment.', 409);
                }
                foreach ($expected as $reference => [$label, $amount]) {
                    if (!isset($recorded[$reference]) && !$order->addOrderPayment($amount / 100, $label, $reference)) {
                        throw new MlabFactoryApiException('Unable to record order payment.', 500);
                    }
                }
                $order->setCurrentState(2);
                $order = new Order((int) $order->id);
                if ((int) $order->current_state !== 2) {
                    throw new MlabFactoryApiException('Unable to confirm gift card order.', 500);
                }
            } elseif (count($recorded) !== count($expected)) {
                throw new MlabFactoryApiException('Paid order requires payment reconciliation.', 409);
            }
            if (!$db->execute('UPDATE `' . _DB_PREFIX_ . 'stripe_checkout_snapshots` SET `order_id`=' . (int) $order->id
                . ', `gift_card_settled_at`=COALESCE(`gift_card_settled_at`, UTC_TIMESTAMP()), `updated_at`=UTC_TIMESTAMP()'
                . ' WHERE `id`=\'' . pSQL($snapshotId) . '\'')) {
                throw new MlabFactoryApiException('Unable to record gift card settlement.', 500);
            }
            return ['action' => 'settle_gift_card', 'order_id' => (int) $order->id];
        } finally {
            $db->getValue("SELECT RELEASE_LOCK('" . pSQL($lockName) . "')");
        }
    }

    private function settleStripeBankTransfer(array $payload)
    {
        $cartId = (int) $payload['id_cart'];
        $paymentIntent = isset($payload['payment_intent']) ? (string) $payload['payment_intent'] : '';
        if ($cartId <= 0 || !preg_match('/^pi_[A-Za-z0-9]+$/D', $paymentIntent)) {
            throw new MlabFactoryApiException('Invalid Stripe payment correlation.', 422);
        }
        $pendingState = isset($payload['pending_state_id']) ? (int) $payload['pending_state_id'] : 0;
        $paidState = 2;
        $state = new OrderState($pendingState);
        $paidOrderState = new OrderState($paidState);
        if ($pendingState <= 0 || $paidState <= 0 || $pendingState === $paidState
            || !Validate::isLoadedObject($state) || $state->paid || $state->logable || $state->invoice
            || !Validate::isLoadedObject($paidOrderState) || !$paidOrderState->paid || !$paidOrderState->logable) {
            throw new MlabFactoryApiException('Bank transfer order states are not configured.', 500);
        }
        $rows = Db::getInstance()->executeS('SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_cart` = ' . $cartId);
        if (empty($rows)) {
            throw new MlabFactoryApiException('Order not found for cart.', 404);
        }
        // PrestaShop shares a payment reference across multishipping orders;
        // do not guess how to split a single Stripe payment between them.
        if (count($rows) !== 1) {
            throw new MlabFactoryApiException('Multiple orders for this cart require manual payment reconciliation.', 409);
        }
        foreach ($rows as $row) {
            $order = new Order((int) $row['id_order']);
            if (!Validate::isLoadedObject($order) || (string) $order->payment !== 'Bonifico bancario (Stripe)') {
                continue;
            }
            $paymentRecorded = false;
            foreach ($order->getOrderPayments() as $payment) {
                if ((string) $payment->transaction_id === $paymentIntent) {
                    $paymentRecorded = true;
                    break;
                }
            }
            if ((int) $order->current_state === $paidState || ($paymentRecorded && $order->hasBeenPaid())) {
                continue;
            }
            $outOfStockPending = (int) Configuration::get('PS_OS_OUTOFSTOCK_UNPAID');
            if ((int) $order->current_state !== $pendingState && ($outOfStockPending <= 0 || (int) $order->current_state !== $outOfStockPending)) {
                throw new MlabFactoryApiException('Bank transfer order is no longer awaiting payment.', 409);
            }
            if ($order->hasInvoice()) {
                throw new MlabFactoryApiException('Bank transfer order with an existing invoice requires manual payment reconciliation.', 409);
            }
            if (!$paymentRecorded && !$order->addOrderPayment((float) $order->total_paid_tax_incl, 'Bonifico bancario (Stripe)', $paymentIntent)) {
                throw new MlabFactoryApiException('Unable to record Stripe bank transfer payment.', 500);
            }
            $order->setCurrentState($paidState);
            $order = new Order((int) $row['id_order']);
            if ((int) $order->current_state !== $paidState) {
                throw new MlabFactoryApiException('Unable to update bank transfer order state.', 500);
            }
        }
        return array('action' => 'settle_stripe_bank_transfer');
    }

    /**
     * Transfers a guest quote address to the customer created after payment.
     * The cart itself is the ownership boundary: only its currently attached
     * ownerless address can be claimed.
     */
    protected function claimGuestCheckoutAddress(Cart $cart, $property, Customer $customer, array $data)
    {
        $addressId = (int) $cart->$property;
        if ($addressId <= 0) {
            return MlabFactoryApiHelper::ensureAddressForCustomer($customer, $data);
        }

        $address = new Address($addressId);
        if (!Validate::isLoadedObject($address) || (int) $address->id_customer !== 0) {
            return MlabFactoryApiHelper::ensureAddressForCustomer($customer, $data);
        }

        $address->id_customer = (int) $customer->id;
        if (!$address->update()) {
            throw new MlabFactoryApiException('Unable to claim guest checkout address.', 500);
        }

        $data['id_address'] = $addressId;
        return MlabFactoryApiHelper::ensureAddressForCustomer($customer, $data);
    }

    private function addCustomCartRule(Cart $cart, float $amountPaid)
    {
        $cart = new Cart((int) $cart->id);

        // Totale reale calcolato da PrestaShop
        $psTotal = (float) $cart->getOrderTotal(true, Cart::BOTH);

        // Totale deciso dalla tua API
        $customTotal = (float) $amountPaid;

        // Differenza
        $difference = round($psTotal - $customTotal, 2);

        // Applichiamo regola solo se necessario
        if (abs($difference) > 0.01) {

            // Se differenza positiva → Sconto (OK, teniamo la tua logica originale)
            if ($difference > 0) {
                $cartRule = new CartRule();
                $defaultLang = (int) Configuration::get('PS_LANG_DEFAULT');
                $cartRule->name = [$defaultLang => 'Custom API price adjustment'];
                $cartRule->id_customer = (int) $cart->id_customer;
                $cartRule->quantity = 1;
                $cartRule->quantity_per_user = 1;
                $cartRule->reduction_amount = $difference;
                $cartRule->reduction_tax = true;
                $cartRule->date_from = date('Y-m-d H:i:s');
                $cartRule->date_to = date('Y-m-d H:i:s', strtotime('+1 hour'));
                $cartRule->active = 1;
                $cartRule->add();
                $cart->addCartRule($cartRule->id);
            }
            // Se differenza negativa → Sovrapprezzo (usiamo un PRODOTTO)
            else {
                $fee_amount = abs($difference); // Importo del sovrapprezzo (positivo)

                // 1. Definisci l'ID di un prodotto "fantasma" che userai come fee
                //    (es. ID 9999 - crealo manualmente dal backoffice, disabilitalo dalla vetrina)
                $id_product_fee = 151;

                // 2. Imposta un prezzo specifico temporaneo per questo prodotto/carrello
                $specific_price = new SpecificPrice();
                $specific_price->id_product = $id_product_fee;
                $specific_price->id_cart = (int) $cart->id; // Lega il prezzo a QUESTO carrello
                $specific_price->id_shop = (int) $cart->id_shop;
                $specific_price->id_currency = (int) $cart->id_currency;
                $specific_price->id_country = (int) Context::getContext()->country->id;
                $specific_price->id_customer = (int) $cart->id_customer;
                $specific_price->price = $fee_amount; // Qui imposti l'importo della fee
                $specific_price->from_quantity = 1;
                $specific_price->reduction_type = 'amount';
                $specific_price->reduction_tax = 1;
                $specific_price->reduction = 0;
                $specific_price->from = date('Y-m-d H:i:s');
                $specific_price->to = date('Y-m-d H:i:s', strtotime('+1 hour')); // Valido 1 ora

                try {
                    $specific_price->add();
                    // Aggiungi 1 pezzo del prodotto fee al carrello
                    $cart->updateQty(1, $id_product_fee);
                } catch (Exception $e) {
                    // Gestisci l'errore (es. logga)
                    PrestaShopLogger::addLog("Errore nell'aggiunta della fee: " . $e->getMessage());
                }
            }
        }
    }

    protected function handleGetRequest()
    {
        $trackingIds = (string) Tools::getValue('tracking_order_ids', '');
        if ($trackingIds !== '') {
            return $this->getTrackingForOrders($trackingIds);
        }
        $idOrder = (int) Tools::getValue('id_order');
        $reference = trim((string) Tools::getValue('reference'));
        $idCustomer = (int) Tools::getValue('id_customer');
        $idGuest = (int) Tools::getValue('id_guest');

        if ($idOrder <= 0 && $reference === '') {
            if ($idCustomer > 0 || $idGuest > 0) {
                return $this->getOrderHistory($idCustomer, $idGuest);
            }

            throw new MlabFactoryApiException('You must provide id_order or reference.', 422);
        }

        if ($idCustomer > 0 && $idGuest > 0) {
            throw new MlabFactoryApiException('Provide only one owner identifier: id_customer or id_guest.', 422);
        }

        $order = $idOrder > 0 ? new Order($idOrder) : $this->getOrderByReference($reference);
        if (!Validate::isLoadedObject($order)) {
            throw new MlabFactoryApiException('Order not found.', 404, array(
                'id_order' => $idOrder,
                'reference' => $reference,
            ));
        }

        if ($idCustomer > 0 && (int) $order->id_customer !== $idCustomer) {
            throw new MlabFactoryApiException('Order does not belong to the customer.', 422, array('id_order' => (int) $order->id));
        }

        if ($idGuest > 0) {
            $cart = new Cart((int) $order->id_cart);
            if (!Validate::isLoadedObject($cart) || (int) $cart->id_guest !== $idGuest) {
                throw new MlabFactoryApiException('Order does not belong to the guest.', 422, array('id_order' => (int) $order->id));
            }
        }

        if ($idCustomer <= 0 && $idGuest <= 0 && MlabNecklaceCart::orderRows($order)) {
            throw new MlabFactoryApiException('An order owner is required.', 403);
        }
        require_once dirname(__FILE__) . '/../../classes/MlabOrderTracking.php';
        $orderData = MlabFactoryApiHelper::serializeOrder($order);
        $orderData['tracking'] = MlabOrderTracking::forOrder($order);

        return array(
            'message' => 'Order retrieved successfully.',
            'order' => $orderData,
        );
    }

    private function getTrackingForOrders($rawIds)
    {
        if (!preg_match('/^[0-9]+(?:,[0-9]+){0,19}$/D', $rawIds)) {
            throw new MlabFactoryApiException('Invalid tracking order IDs.', 422);
        }
        require_once dirname(__FILE__) . '/../../classes/MlabOrderTracking.php';
        $result = array();
        foreach (array_unique(array_map('intval', explode(',', $rawIds))) as $id) {
            if ($id <= 0) {
                throw new MlabFactoryApiException('Invalid tracking order IDs.', 422);
            }
            $order = new Order($id);
            if (Validate::isLoadedObject($order)) {
                $result[(string) $id] = MlabOrderTracking::forOrder($order);
            }
        }
        return array('tracking_by_order' => $result);
    }

    protected function getOrderHistory(int $idCustomer, int $idGuest)
    {
        require_once dirname(__FILE__) . '/../../classes/MlabOrderTracking.php';
        $query = new DbQuery();
        $query->select('o.`id_order`');
        $query->from('orders', 'o');
        $query->leftJoin('cart', 'c', 'c.`id_cart` = o.`id_cart`');

        if ($idCustomer > 0) {
            $query->where('o.`id_customer` = ' . (int) $idCustomer);
        } elseif ($idGuest > 0) {
            $query->where('c.`id_guest` = ' . (int) $idGuest);
        } else {
            throw new MlabFactoryApiException('You must provide id_customer or id_guest.', 422);
        }
        $query->orderBy('o.`date_add` DESC');

        $rows = Db::getInstance()->executeS($query);

        $orders = [];
        foreach ($rows as $row) {
            $order = new Order((int) $row['id_order']);
            if (Validate::isLoadedObject($order)) {
                $orderData = MlabFactoryApiHelper::serializeOrder($order);
                $orderData['tracking'] = MlabOrderTracking::forOrder($order);
                $orders[] = $orderData;
            }
        }

        return array(
            'message' => 'Order history retrieved successfully.',
            'orders' => $orders,
        );
    }

    protected function getOrderByReference($reference)
    {
        $orderId = (int) Db::getInstance()->getValue(
            'SELECT `id_order`
            FROM `' . _DB_PREFIX_ . 'orders`
            WHERE `reference` = \'' . pSQL($reference) . '\'
            ORDER BY `id_order` DESC'
        );

        if ($orderId <= 0) {
            return null;
        }

        return new Order($orderId);
    }

    /**
     * A buyer may have completed Stripe Checkout while the PrestaShop cart is
     * still editable. Confirm only when that cart still equals the immutable
     * server quote stored with the Checkout Session.
     */
    private function assertConfirmationOwner(Cart $cart, array $payload, bool $alreadyOrdered)
    {
        $customer = (int) ($payload['id_customer'] ?? 0);
        $guest = (int) ($payload['id_guest'] ?? 0);
        $ownerMatches = $customer > 0
            ? $guest === 0 && (int) $cart->id_customer === $customer
            : $guest > 0 && (int) $cart->id_guest === $guest
                && ((int) $cart->id_customer === 0 || $alreadyOrdered || $this->isGuestConfirmationRetry($cart, $payload));
        if (!$ownerMatches) throw new MlabFactoryApiException('Checkout owner does not match the cart.', 409);
    }

    /**
     * A first confirmation can fail after the guest-derived customer was already
     * attached to the cart (coupon, snapshot or deadlock errors) but before
     * validateOrder ran. Accept the payment retry only when the attached customer
     * is the one the guest flow itself resolves: a guest customer, or the account
     * matching the checkout email. A registered customer's cart stays blocked.
     */
    private function isGuestConfirmationRetry(Cart $cart, array $payload)
    {
        $attached = new Customer((int) $cart->id_customer);
        if (!Validate::isLoadedObject($attached)) {
            return false;
        }
        if ((int) $attached->is_guest === 1) {
            return true;
        }
        $email = trim((string) ($payload['email'] ?? ''));
        return $email !== '' && strcasecmp((string) $attached->email, $email) === 0;
    }

    private function assertCheckoutSnapshotMatchesCart(Cart $cart, $snapshotId, $carrierId, $amountPaid, array $owner = [])
    {
        if (!is_string($snapshotId) || !preg_match('/^[a-f0-9]{32}$/D', $snapshotId)) {
            throw new MlabFactoryApiException('Invalid checkout snapshot identifier.', 422);
        }

        $row = Db::getInstance()->getRow(
            'SELECT `verification_payload` FROM `' . _DB_PREFIX_ . 'stripe_checkout_snapshots`'
            . ' WHERE `id` = \'' . pSQL($snapshotId) . '\''
        );
        if (!$row || empty($row['verification_payload'])) {
            throw new MlabFactoryApiException('Checkout snapshot not found.', 409);
        }
        $snapshot = json_decode((string) $row['verification_payload'], true);
        if (!is_array($snapshot) || !isset($snapshot['totals']) || !is_array($snapshot['totals']) || !isset($snapshot['lines']) || !is_array($snapshot['lines'])) {
            throw new MlabFactoryApiException('Checkout snapshot is invalid.', 409);
        }

        $currency = new Currency((int) $cart->id_currency);
        if ((int) ($snapshot['cart_id'] ?? 0) !== (int) $cart->id
            || (array_key_exists('customer_id', $snapshot) && (int) $snapshot['customer_id'] !== (int) ($owner['id_customer'] ?? 0))
            || (array_key_exists('guest_id', $snapshot) && (int) $snapshot['guest_id'] !== (int) ($owner['id_guest'] ?? 0))
            || (int) ($snapshot['carrier_id'] ?? 0) !== (int) $carrierId
            || strtoupper((string) ($snapshot['currency'] ?? '')) !== strtoupper((string) $currency->iso_code)
            || (int) ($snapshot['totals']['grand_total_cents'] ?? -1) !== $this->minorAmount($amountPaid)) {
            throw new MlabFactoryApiException('Checkout snapshot does not match the order confirmation.', 409);
        }

        if ($this->minorAmount($cart->getOrderTotal(true, Cart::BOTH)) !== (int) ($snapshot['totals']['grand_total_cents'] ?? -1)) {
            throw new MlabFactoryApiException('Cart total changed after Checkout was created.', 409);
        }

        $expectedLines = array();
        foreach ($snapshot['lines'] as $line) {
            if (!is_array($line)) {
                throw new MlabFactoryApiException('Checkout snapshot is invalid.', 409);
            }
            $expected = array(
                'product_id' => (int) ($line['product_id'] ?? 0),
                'product_attribute_id' => (int) ($line['product_attribute_id'] ?? 0),
                'customization_id' => (int) ($line['customization_id'] ?? 0),
                'necklace_hash' => $line['necklace_hash'] ?? null,
                'quantity' => (int) ($line['quantity'] ?? 0),
                'unit_amount_tax_incl_cents' => (int) ($line['unit_amount_tax_incl_cents'] ?? -1),
                'total_amount_tax_incl_cents' => (int) ($line['total_amount_tax_incl_cents'] ?? -1),
            );
            if (isset($line['harness_configuration_hash'])) $expected['harness_configuration_hash'] = (string) $line['harness_configuration_hash'];
            $expectedLines[] = $expected;
        }
        $actualLines = array();
        $necklaces = MlabNecklaceCart::cartRows($cart);
        foreach ($cart->getProducts() as $line) {
            $actual = array(
                'product_id' => (int) ($line['id_product'] ?? 0),
                'product_attribute_id' => (int) ($line['id_product_attribute'] ?? 0),
                'customization_id' => (int) ($line['id_customization'] ?? 0),
                'necklace_hash' => $necklaces[(int) ($line['id_customization'] ?? 0)]['configuration_hash'] ?? null,
                'quantity' => (int) ($line['cart_quantity'] ?? 0),
                'unit_amount_tax_incl_cents' => $this->minorAmount($line['price_wt'] ?? null),
                'total_amount_tax_incl_cents' => $this->minorAmount($line['total_wt'] ?? null),
            );
            $harness = MlabFactoryHarnessCart::stored($cart, (int) $line['id_product'], (int) ($line['id_customization'] ?? 0));
            if ($harness !== null) $actual['harness_configuration_hash'] = $harness['configurationHash'];
            $actualLines[] = $actual;
        }
        usort($expectedLines, array($this, 'sortSnapshotLines'));
        usort($actualLines, array($this, 'sortSnapshotLines'));
        if ($expectedLines !== $actualLines) {
            throw new MlabFactoryApiException('Cart products changed after Checkout was created.', 409);
        }
    }

    private function sortSnapshotLines($left, $right)
    {
        return strcmp(json_encode($left), json_encode($right));
    }

    private function minorAmount($amount)
    {
        if (!is_numeric($amount) || !is_finite((float) $amount) || (float) $amount < 0) {
            throw new MlabFactoryApiException('Invalid checkout amount.', 409);
        }
        return (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);
    }

    /**
     * Applica una cart rule (coupon) al carrello
     * 
     * @param Cart $cart
     * @param string $couponCode Codice sconto da applicare
     * @return array Risultato dell'operazione
     */
    private function applyCouponToCart(Cart $cart, string $couponCode): array
    {
        // Inizializza il contesto
        $context = Context::getContext();
        $context->cart = $cart;
        $context->customer = new Customer($cart->id_customer);

        // Cerca la cart rule per codice
        $cartRule = new CartRule(CartRule::getIdByCode($couponCode));

        if (!Validate::isLoadedObject($cartRule)) {
            return [
                'success' => false,
                'error' => 'Coupon code not found.'
            ];
        }

        $error = MlabFactoryCoupon::error($cartRule, $cart, $context);
        if ($error !== null) {
            return ['success' => false, 'error' => $error];
        }
        if (!MlabFactoryCoupon::contains($cart, $cartRule->id) && !$cart->addCartRule($cartRule->id)) {
            return ['success' => false, 'error' => 'Unable to apply coupon.'];
        }
        if (!$cart->update()) {
            return ['success' => false, 'error' => 'Unable to persist coupon.'];
        }

        return [
            'success' => true,
            'message' => 'Coupon applied successfully.',
            'cart_rule' => [
                'id' => $cartRule->id,
                'name' => $cartRule->name[(int) $cart->id_lang],
                'code' => $cartRule->code,
                'reduction_percent' => $cartRule->reduction_percent,
                'reduction_amount' => $cartRule->reduction_amount
            ]
        ];
    }
}
