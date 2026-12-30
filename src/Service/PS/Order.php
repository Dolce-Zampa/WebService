<?php
declare(strict_types=1);

namespace PS\Webservice\Service\PS;

use Illuminate\Support\Facades\Log;
use Illuminate\Database\Capsule\Manager as Database;
use PS\Webservice\Domain\Entities\CartEntity;
use PS\Webservice\Domain\Entities\CustomerEntity;
use PS\Webservice\Domain\Entities\OrderEntity;
use PS\Webservice\Domain\Models\CartStorage;
use PS\Webservice\Domain\Object\ConfirmOrderSession;
use PS\Webservice\Domain\Object\Discount;
use PS\Webservice\Facades\JsonDataStorage;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\Cart;
use PS\Webservice\Service\PS\PrestashopServiceInterface;
use PS\Webservice\Traits\UseCache;
use PS\Webservice\Traits\UuidGenerator;

class Order extends Cart implements PrestashopServiceInterface
{

    use UseCache;

    public function __construct(HttpServiceInterface $httpService)
    {
        parent::__construct($httpService);
    }

    public function getOrderByCartId(int|string $cartId, int|string|null $customerId = null, int|string|null $guestId = null): ?OrderEntity
    {

        // find reference order from cache
        $cachedOrder = JsonDataStorage::carts()->createQuery()->where('id_cart', (string) $cartId)->fetchAll();
        if (empty($cachedOrder)) {
            Log::debug("Order retrieved from cache for cart {$cartId}");
            throw new \RuntimeException("Order retrieved from cache for cart {$cartId}");
        }

        $queryString = http_build_query([
            'reference' => $cachedOrder[0]['reference'],
            'id_customer' => $customerId, 'id_guest' => $guestId,
        ]);

        $this->setCheckoutModuleRoute('order', "/orders?{$queryString}", ['reference' => $cachedOrder[0]['reference'], 'id_customer' => $customerId, 'id_guest' => $guestId]);

        try {
            $response = $this->httpService->invoke('GET');
            $data = $response->toArray();
            if ($response->failed() || empty($data['data'])) {
                return null;
            }
            return OrderEntity::create($data['data']['order'], $this);
        } catch (\Exception $e) {
            Log::error("Exception occurred while retrieving order for cart {$cartId}: " . $e->getMessage());
            return null;
        }
    }

    public function getOrderListFromUserId(?string $customerId = null): ?array
    {
        $queryString = http_build_query([
            'id_customer' => $customerId,
        ]);

        $this->setCheckoutModuleRoute('order', "/orders?{$queryString}", ['id_customer' => $customerId]);

        try {
            $response = $this->httpService->invoke('GET');
        } catch (\Exception $e) {
            Log::error("Exception occurred while retrieving orders for customer {$customerId}" . $e->getMessage());
            return null;
        }

        $data = $response->toArray();
        if ($response->getHttpCode() >= 400 || !isset($data['data']['orders']) || !is_array($data['data']['orders'])) {
            return null;
        }

        $orders = [];
        foreach ($data['data']['orders'] as $row) {
            if (is_array($row)) {
                $orders[] = OrderEntity::create($row, $this)->toArray();
            }
        }

        return $orders;
    }

    public function orderDetails(string $orderId): ?OrderEntity
    {
        $queryString = http_build_query([
            'id_order' => $orderId,
        ]);
        $this->setCheckoutModuleRoute('order', "/orders?{$queryString}", ['id_order' => $orderId]);

        try {
            $response = $this->httpService->invoke('GET');
        } catch (\Exception $e) {
            Log::error("Exception occurred while retrieving order with id {$orderId}" . $e->getMessage());
            return null;
        }

        $responseData = $response->toArray();
        $orderData = $responseData['data']['order'] ?? null;
        if (!is_array($orderData)) {
            return null;
        }
        if (!array_key_exists('customer', $orderData) || $orderData['customer'] === null) {
            $orderData['customer'] = $responseData['data']['customer'] ?? [];
        }

        return OrderEntity::create($orderData, $this);
    }

    public function newOrder(CartEntity $cart): CartEntity
    {
        $this->setCheckoutModuleRoute('order', '/orders');

        try {
            $response = $this->httpService->invoke('POST', $cart->generatePayload());
        } catch (\Exception $e) {
            Log::error('Failed to create order', ['exception_type' => get_class($e)]);
            throw new \RuntimeException('Failed to create order.');
        }

        return $cart;
    }

    protected function confirmOrder(ConfirmOrderSession $confirmSession): void
    {
        $errors = $confirmSession->validate();
        if (!empty($errors)) {
            throw new \InvalidArgumentException('Validation failed: ' . implode(', ', $errors));
        }

        $this->setCheckoutModuleRoute('order', '/orders');

        $orderData = [
            'id_cart' => $confirmSession->id_cart,
            'payment_module' => $confirmSession->payment_module,
            'payment_label' => $confirmSession->payment_label,
            'id_order_state' => $confirmSession->id_order_state,
            'amount_paid' => $confirmSession->amount_paid,
            'id_carrier' => $confirmSession->id_carrier,
            'coupon_code' => $confirmSession->coupon_code,
            'checkout_snapshot_id' => $confirmSession->checkout_snapshot_id,
            'stripe_bank_transfer_pending' => $confirmSession->stripe_bank_transfer_pending,
        ];

        // Add customer/guest identification
        if ($confirmSession->id_customer !== null) {
            $orderData['id_customer'] = $confirmSession->id_customer;
        } elseif ($confirmSession->id_guest !== null) {
            $orderData['id_guest'] = $confirmSession->id_guest;
        }

        // Add guest registration data if provided
        if ($confirmSession->shouldCreateAccount()) {
            $orderData['create_account'] = true;
            $orderData['newsletter'] = $confirmSession->newsletter;
            $orderData['email'] = $confirmSession->getCustomer()->email;
            $orderData['firstname'] = $confirmSession->getCustomer()->firstname;
            $orderData['lastname'] = $confirmSession->getCustomer()->lastname;

            if ($confirmSession->getCustomer()->password !== null) {
                $orderData['password'] = $confirmSession->getCustomer()->password;
            }
        } elseif ($confirmSession->getCustomer()->email !== null) {
            $orderData['email'] = $confirmSession->getCustomer()->email;
            $orderData['firstname'] = $confirmSession->getCustomer()->firstname;
            $orderData['lastname'] = $confirmSession->getCustomer()->lastname;
        }

        // Add addresses if provided
        if ($confirmSession->getDeliveryAddress() !== null) {
            $orderData['delivery_address'] = $confirmSession->getDeliveryAddress();
        }

        if ($confirmSession->getInvoiceAddress() !== null) {
            $orderData['invoice_address'] = $confirmSession->getInvoiceAddress();
        }

        try {
            $response = $this->httpService->invoke('POST', $orderData);

            $dataResponse = $response->toArray();
            $order = $dataResponse['data']['order'] ?? null;
            if ($response->failed() || ($dataResponse['success'] ?? false) !== true || !is_array($order)) {
                throw new \RuntimeException('Order confirmation failed.');
            }
            if ($confirmSession->id_customer !== null && (int) ($order['id_customer'] ?? 0) !== (int) $confirmSession->id_customer) {
                throw new \RuntimeException('Confirmed order has a different customer.');
            }

            Log::debug('Order confirmation completed', ['status' => $response->getHttpCode()]);

            // setup reference in storage for later retrieval in getOrderByCartId
            JsonDataStorage::carts()->insert(
                new CartStorage($order)
            );

        } catch (\Exception $e) {
            Log::error("Exception occurred while confirming order for cart {$confirmSession->id_cart}: " . $e->getMessage());
            throw new \RuntimeException("Failed to confirm order: " . $e->getMessage());
        }
    }

    public function findExistingStripeCoupon(string $couponName): ?\Stripe\Coupon
    {
        try {
            $coupons = \Stripe\Coupon::all(['limit' => 100]);

            foreach ($coupons->data as $coupon) {
                if ($coupon->name === $couponName) {
                    return $coupon;
                }
            }
            return null;
        } catch (\Stripe\Exception\ApiErrorException $e) {
            return null;
        }
    }

    public function confirmSessionOrder($cartId, $customerId, $guestId, $carrierId, $couponCode, $email, $firstname, $lastname, $customerDetails, $amountPaid, $paymentMethod = 'Online payment', ?string $checkoutSnapshotId = null, bool $stripeBankTransferPending = false): void
    {
        // finalize the order with a "payment_success" state. This will trigger the creation of the order in PrestaShop.
        $confirmSession = ConfirmOrderSession::create(
                [
                    'id_cart' => $cartId,
                    'id_customer' => $customerId,
                    'id_guest' => $guestId,
                    'order_state' => $stripeBankTransferPending ? $this->bankTransferPendingStateId() : ConfirmOrderSession::ORDER_STATE['confirm'],
                    'stripe_bank_transfer_pending' => $stripeBankTransferPending,
                    'amount_paid' => $amountPaid,
                    'payment_module' => $customerDetails->payment_module ?? null,
                    'create_account' => $customerDetails->create_account ?? false,
                    'newsletter' => $customerDetails->newsletter ?? false,
                    'id_carrier' => $carrierId,
                    'is_virtual' => $carrierId === 0,
                    'coupon_code' => $couponCode,
                    'payment_label' => $paymentMethod,
                    'checkout_snapshot_id' => $checkoutSnapshotId,
                ],
                $this
            );

        $confirmSession->setCustomer(
            CustomerEntity::create([
                'id' => null,
                'email' => $email,
                'firstname' => $firstname,
                'lastname' => $lastname,
                'phone' => $customerDetails->phone ?? null,
                'delivery_address' => is_array($customerDetails->delivery_address ?? null)
                    ? $customerDetails->delivery_address
                    : null,
                'invoice_address' => is_array($customerDetails->invoice_address ?? null)
                    ? $customerDetails->invoice_address
                    : null,
                'newsletter' => $customerDetails->newsletter ?? false,
            ], $this)
        );


        $this->confirmOrder($confirmSession);
    }

    protected function bankTransferPendingStateId(): int
    {
        $pendingId = filter_var(env('STRIPE_BANK_TRANSFER_PENDING_STATE_ID', 21), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($pendingId === false || $pendingId === ConfirmOrderSession::ORDER_STATE['confirm']) {
            throw new \RuntimeException('PrestaShop bank transfer order state is not configured.');
        }
        $state = Database::table('order_state')->where('id_order_state', $pendingId)->first(['paid', 'logable', 'invoice']);
        if ($state === null || (int) $state->paid !== 0 || (int) $state->logable !== 0 || (int) $state->invoice !== 0) {
            throw new \RuntimeException('PrestaShop bank transfer order state is not a pending payment state.');
        }
        return $pendingId;
    }

    public function giftCardPendingStateId(): int
    {
        return $this->bankTransferPendingStateId();
    }

    /** PrestaShop can accept an order even when its HTTP response is lost. */
    public function giftCardOrderIdForCart(int $cartId, string $snapshotId): ?int
    {
        if ($cartId < 1) {
            throw new \InvalidArgumentException('Invalid cart ID.');
        }
        $rows = Database::table('orders')->where('id_cart', $cartId)->get(['id_order', 'current_state', 'payment'])->all();
        if ($rows === []) {
            return null;
        }
        if (count($rows) !== 1 || (int) $rows[0]->id_order < 1 || (string) $rows[0]->payment !== 'Gift card') {
            throw new \RuntimeException('Gift card order requires reconciliation.');
        }
        $id = (int) $rows[0]->id_order;
        if ((int) $rows[0]->current_state === 2) {
            $boundOrder = Database::table('stripe_checkout_snapshots')->where('id', $snapshotId)->value('order_id');
            if ((int) $boundOrder !== $id) {
                throw new \RuntimeException('Paid order is not bound to the gift card checkout.');
            }
        } elseif ((int) $rows[0]->current_state !== $this->giftCardPendingStateId()) {
            $backorder = (int) Database::table('configuration')->where('name', 'PS_OS_OUTOFSTOCK_UNPAID')->value('value');
            if ($backorder < 1 || (int) $rows[0]->current_state !== $backorder) {
                throw new \RuntimeException('Gift card order is not pending settlement.');
            }
        }
        return $id;
    }

    public function settleGiftCardOrder(int $cartId, string $snapshotId): void
    {
        if ($cartId < 1 || !preg_match('/^[a-f0-9]{32}$/D', $snapshotId)) {
            throw new \InvalidArgumentException('Invalid gift card settlement.');
        }
        $this->setCheckoutModuleRoute('order', '/orders');
        $response = $this->httpService->invoke('POST', [
            'action' => 'settle_gift_card',
            'id_cart' => $cartId,
            'checkout_snapshot_id' => $snapshotId,
            'pending_state_id' => $this->giftCardPendingStateId(),
        ]);
        $data = $response->toArray();
        if ($response->failed() || ($data['success'] ?? false) !== true || ($data['data']['action'] ?? null) !== 'settle_gift_card') {
            throw new \RuntimeException('Failed to settle gift card order.');
        }
    }

    /** @return array{id:int,id_cart:int,current_state:int,reference:string} */
    public function giftCardOrderSummary(int $orderId, int $cartId): array
    {
        $order = Database::table('orders')->where('id_order', $orderId)->where('id_cart', $cartId)
            ->first(['id_order', 'id_cart', 'current_state', 'reference']);
        if ($order === null || (int) $order->current_state !== 2) {
            throw new \RuntimeException('Gift card order has not been confirmed.');
        }
        return ['id' => (int) $order->id_order, 'id_cart' => (int) $order->id_cart,
            'current_state' => (int) $order->current_state, 'reference' => (string) $order->reference];
    }

    public function settleStripeBankTransfer(int $cartId, string $paymentIntentId): void
    {
        $this->setCheckoutModuleRoute('order', '/orders');
        $response = $this->httpService->invoke('POST', [
            'action' => 'settle_stripe_bank_transfer',
            'id_cart' => $cartId,
            'payment_intent' => $paymentIntentId,
            'pending_state_id' => $this->bankTransferPendingStateId(),
        ]);
        $data = $response->toArray();
        if ($response->failed() || ($data['success'] ?? false) !== true || ($data['data']['action'] ?? null) !== 'settle_stripe_bank_transfer') {
            throw new \RuntimeException('Failed to settle Stripe bank transfer order.');
        }
    }

    public function createCouponCode(Discount $discount): string
    {
        $params = ['name' => $discount->name, 'duration' => $discount->duration];
        if ($discount->type === 'amount') {
            $params['amount_off'] = (int) round($discount->amount_off * 100);
            $params['currency'] = $discount->currency;
        } else {
            $params['percent_off'] = $discount->amount_off;
        }
        $stripeCoupon = \Stripe\Coupon::create($params);

        return $stripeCoupon->id;
    }

}
