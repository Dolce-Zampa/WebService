<?php
require_once dirname(__FILE__) . '/../../classes/MlabFactoryApiBaseModuleFrontController.php';

require_once dirname(__FILE__) . '/../../classes/MlabFactoryCartNotes.php';
require_once dirname(__FILE__) . '/../../classes/MlabNecklaceCart.php';
require_once dirname(__FILE__) . '/../../classes/MlabNecklacePreview.php';
require_once dirname(__FILE__) . '/../../classes/MlabFactoryHarnessCart.php';

class webserviceapicartModuleFrontController extends MlabFactoryApiBaseModuleFrontController
{
    protected $harnessWrite = false;
    protected function handleRequest()
    {
        $method = strtoupper((string) $_SERVER['REQUEST_METHOD']);
        $this->assertRequestMethod(array('GET', 'POST', 'PUT', 'DELETE'));

        if ($method === 'GET') {
            return $this->handleGetRequest();
        }

        if ($method === 'DELETE') {
            return $this->handleDeleteRequest();
        }

        $payload = $this->getJsonPayload();
        if ($method === 'POST' && ($payload['action'] ?? null) === 'claim_guest_cart') {
            return ['cart' => MlabFactoryApiHelper::serializeCart($this->claimGuestCart($payload))];
        }

        return $this->handleWriteRequest();
    }

    protected function claimGuestCart(array $payload): Cart
    {
        $cartId = (int) ($payload['id_cart'] ?? 0);
        $customerId = (int) ($payload['id_customer'] ?? 0);
        if ($cartId <= 0 || $customerId <= 0) {
            throw new MlabFactoryApiException('Invalid cart association.', 422);
        }
        $customer = MlabFactoryApiHelper::ensureCustomerExists($customerId);
        $db = Db::getInstance();
        if (!$db->execute('START TRANSACTION')) {
            throw new MlabFactoryApiException('Unable to lock the cart.', 503);
        }
        try {
            $locked = $db->executeS('SELECT id_cart FROM `' . _DB_PREFIX_ . 'cart` WHERE id_cart=' . $cartId . ' FOR UPDATE', true, false);
            if (!$locked) throw new MlabFactoryApiException('Cart unavailable.', 404);
            $cart = MlabNecklacePreview::ownedCart(
                ['id' => $cartId, 'previewAccessKey' => $payload['previewAccessKey'] ?? null],
                $customerId,
                (int) $this->context->shop->id
            );
            if ((int) $cart->id_customer === 0) {
                if ((int) $cart->id_guest <= 0 || $cart->orderExists()) {
                    throw new MlabFactoryApiException('Guest cart unavailable.', 409);
                }
                MlabFactoryCoupon::setContext($cart, $this->context);
                $this->resetGuestCheckout($db, $cart);
                $cart->id_customer = $customerId;
                $cart->id_guest = 0;
                $cart->secure_key = (string) $customer->secure_key;
                $cart->id_address_delivery = 0;
                $cart->id_address_invoice = 0;
                $cart->setDeliveryOption(null);
                if (!$cart->update() || !$db->delete('webserviceapi_necklace_guest_owner', 'id_cart=' . $cartId)) {
                    throw new MlabFactoryApiException('Unable to associate the cart.', 503);
                }
            }
            if (!$db->execute('COMMIT')) throw new MlabFactoryApiException('Unable to commit cart association.', 503);
        } catch (Throwable $error) {
            $db->execute('ROLLBACK');
            Product::flushPriceCache();
            throw $error;
        }
        MlabFactoryCoupon::setContext($cart, $this->context);
        $cart->getProducts(true);
        return $cart;
    }

    private function resetGuestCheckout(Db $db, Cart $cart)
    {
        $rules = $db->executeS('SELECT id_cart_rule FROM `' . _DB_PREFIX_ . 'cart_cart_rule` WHERE id_cart=' . (int) $cart->id, true, false);
        if (!is_array($rules)) throw new MlabFactoryApiException('Unable to reset cart rules.', 503);
        foreach ($rules as $rule) {
            if (!$cart->removeCartRule((int) $rule['id_cart_rule'])) {
                throw new MlabFactoryApiException('Unable to reset cart rules.', 503);
            }
        }
        $protectionId = (int) MlabFactoryApiHelper::getPurchaseProtectionConfig(
            'purchase_protection_product_id', 'PURCHASE_PROTECTION_PRODUCT_ID'
        );
        if ($protectionId > 0) {
            foreach ($cart->getProducts(true) as $line) {
                if ((int) $line['id_product'] === $protectionId && !$cart->deleteProduct($protectionId)) {
                    throw new MlabFactoryApiException('Unable to reset purchase protection.', 503);
                }
            }
            if (!SpecificPrice::deleteByIdCart((int) $cart->id, $protectionId, 0)) {
                throw new MlabFactoryApiException('Unable to reset purchase protection price.', 503);
            }
            SpecificPrice::flushCache();
        }
    }

    protected function handleWriteRequest()
    {
        $payload = MlabFactoryApiHelper::getCartPayload($this->getJsonPayload());
        MlabFactoryApiHelper::requireFields($payload, array('products'));
        if (!is_array($payload['products'])) throw new MlabFactoryApiException('Products must be an array.', 422);
        $involved = MlabFactoryHarnessCart::preflight($this->module, (int) $this->context->shop->id, $payload);
        if (!$involved) return $this->handleWritePreparedRequest();
        $this->harnessWrite = true;
        $db = Db::getInstance();
        if (!$db->execute('START TRANSACTION')) MlabFactoryHarnessCart::changed();
        try {
            if (!empty($payload['id_cart'])) {
                // PrestaShop's getValue() appends LIMIT 1 after the locking clause.
                $db->executeS('SELECT id_cart FROM `' . _DB_PREFIX_ . 'cart` WHERE id_cart=' . (int) $payload['id_cart'] . ' FOR UPDATE', true, false);
                if (Order::getIdByCartId((int) $payload['id_cart'])) MlabFactoryHarnessCart::changed();
            }
            $result = $this->handleWritePreparedRequest();
            if (!$db->execute('COMMIT')) MlabFactoryHarnessCart::changed();
            return $result;
        } catch (Throwable $error) {
            $db->execute('ROLLBACK');
            Product::flushPriceCache();
            throw $error;
        }
    }

    protected function handleWritePreparedRequest()
    {
        $payload = MlabFactoryApiHelper::getCartPayload($this->getJsonPayload());
        MlabFactoryApiHelper::requireFields($payload, array('products'));
        if (!is_array($payload['products'])) {
            throw new MlabFactoryApiException('Products must be an array.', 422);
        }

        $idCustomer = (int) MlabFactoryApiHelper::getValue($payload, 'id_customer', 0);
        $idGuestProvided = array_key_exists('id_guest', $payload) ? (int) $payload['id_guest'] : 0;

        // Flag: il guest è stato generato automaticamente (non fornito dal client)
        $guestWasGenerated = false;
        $idGuest = $idGuestProvided;

        if ($idCustomer <= 0 && $idGuestProvided <= 0) {
            $idGuest = $this->createGuest();
            $guestWasGenerated = true;
        }

        $customer = null;
        if ($idCustomer > 0) {
            $customer = MlabFactoryApiHelper::ensureCustomerExists($idCustomer);
        }

        $cart = !empty($payload['id_cart']) ? new Cart((int) $payload['id_cart']) : new Cart();
        if (!empty($payload['id_cart']) && !Validate::isLoadedObject($cart)) {
            throw new MlabFactoryApiException('Cart not found.', 404, array('id_cart' => (int) $payload['id_cart']));
        }

        if ((int) $cart->id > 0) {
            $hasNecklaces = !empty(MlabNecklaceCart::cartRows($cart));
            if ($hasNecklaces && $idCustomer <= 0 && $idGuestProvided <= 0) {
                throw new MlabFactoryApiException('Cart owner is required.', 403);
            }
            if ($hasNecklaces && Order::getIdByCartId((int) $cart->id)) {
                throw new MlabFactoryApiException('Cart is linked to an existing order.', 409);
            }
            if ($idCustomer > 0 && (int) $cart->id_customer !== $idCustomer) {
                throw new MlabFactoryApiException(
                    'Cart does not belong to the customer.',
                    422,
                    array('id_cart' => (int) $cart->id)
                );
            }

            // Il check sul guest va fatto SOLO se l'utente ha fornito esplicitamente id_guest
            // (altrimenti verifichiamo contro il guest già presente sul carrello)
            if ($idCustomer <= 0) {
                if ((int) $cart->id_customer > 0 || $idGuestProvided <= 0) {
                    throw new MlabFactoryApiException('Cart owner is required.', 403);
                }
                $expectedGuest = $idGuestProvided > 0 ? $idGuestProvided : (int) $cart->id_guest;
                if ($expectedGuest > 0 && (int) $cart->id_guest !== $expectedGuest) {
                    throw new MlabFactoryApiException(
                        'Cart does not belong to the guest.',
                        422,
                        array(
                            'id_cart' => (int) $cart->id,
                            'id_guest' => $expectedGuest,
                            'correct_id_guest' => (int) $cart->id_guest,
                        )
                    );
                }
                // Se il carrello esiste già, mantieni il suo guest invece di sovrascriverlo
                if ($idGuestProvided <= 0 && (int) $cart->id_guest > 0) {
                    $idGuest = (int) $cart->id_guest;
                    $guestWasGenerated = false;
                }
            }
        }

        // --- GESTIONE INDIRIZZI ---
        $deliveryAddress = null;
        if ($customer) {
            if (!empty($payload['delivery_address']) && is_array($payload['delivery_address'])) {
                $deliveryAddress = MlabFactoryApiHelper::ensureAddressForCustomer(
                    $customer,
                    $payload['delivery_address'],
                    'API delivery'
                );
            } elseif (isset($payload['id_address_delivery']) && (int) $payload['id_address_delivery'] > 0) {
                $deliveryAddress = MlabFactoryApiHelper::ensureAddressForCustomer(
                    $customer,
                    array('id_address' => (int) $payload['id_address_delivery']),
                    'API delivery'
                );
            }
        }

        $invoiceAddress = null;
        if ($customer) {
            if (!empty($payload['invoice_address']) && is_array($payload['invoice_address'])) {
                $invoiceAddress = MlabFactoryApiHelper::ensureAddressForCustomer(
                    $customer,
                    $payload['invoice_address'],
                    'API invoice'
                );
            } elseif (isset($payload['id_address_invoice']) && (int) $payload['id_address_invoice'] > 0) {
                $invoiceAddress = MlabFactoryApiHelper::ensureAddressForCustomer(
                    $customer,
                    array('id_address' => (int) $payload['id_address_invoice']),
                    'API invoice'
                );
            }
        }

        // --- VALUTA ---
        $idCurrency = (int) MlabFactoryApiHelper::getValue(
            $payload,
            'id_currency',
            $this->harnessWrite && (int) $cart->id > 0 ? $cart->id_currency : Configuration::get('PS_CURRENCY_DEFAULT')
        );

        $cart->id_customer = $idCustomer;
        $cart->id_guest = $idGuest;
        $cart->id_currency = $idCurrency;
        $cart->id_lang = (int) MlabFactoryApiHelper::getValue(
            $payload,
            'id_lang',
            $customer ? $customer->id_lang : Configuration::get('PS_LANG_DEFAULT')
        );
        $cart->id_shop_group = (int) $this->context->shop->id_shop_group;
        $cart->id_shop = (int) $this->context->shop->id;

        // secure_key: usa quello del customer, altrimenti genera uno valido per il guest
        if ($customer) {
            $cart->secure_key = (string) $customer->secure_key;
        } elseif (empty($cart->secure_key)) {
            $cart->secure_key = md5(uniqid((string) mt_rand(), true));
        }

        $cart->id_address_delivery = $deliveryAddress
            ? (int) $deliveryAddress->id
            : (int) $cart->id_address_delivery;
        $cart->id_address_invoice = $invoiceAddress
            ? (int) $invoiceAddress->id
            : (int) $cart->id_address_invoice;

        $previewAccessKey = null;
        if (!$cart->id) {
            if (!$cart->add()) {
                throw new MlabFactoryApiException('Unable to create cart.', 500);
            }
            $previewAccessKey = MlabNecklacePreview::issueOwnerKey($cart);
        } elseif (!$cart->update()) {
            throw new MlabFactoryApiException('Unable to update cart.', 500);
        }

        // --- REPLACE PRODUCTS ---
        $replaceProducts = MlabFactoryApiHelper::getValue($payload, 'replace_products', false);
        if (MlabFactoryApiHelper::toBool($replaceProducts, false)) {
            foreach ($cart->getProducts() as $existingProduct) {
                $existingDeliveryAddress = isset($existingProduct['id_address_delivery'])
                    ? (int) $existingProduct['id_address_delivery']
                    : 0;

                $deleted = $cart->deleteProduct(
                    (int) $existingProduct['id_product'],
                    (int) $existingProduct['id_product_attribute'],
                    (int) $existingProduct['id_customization'],
                    $existingDeliveryAddress
                );
                if ($this->harnessWrite && !$deleted) MlabFactoryHarnessCart::changed();
            }
        }

        // --- AGGIUNTA PRODOTTI ---
        foreach ($payload['products'] as $productLine) {
            if (!is_array($productLine)) {
                throw new MlabFactoryApiException('Each product line must be an object.', 422);
            }

            MlabFactoryApiHelper::requireFields($productLine, array('id_product', 'quantity'));
            $quantity = (int) $productLine['quantity'];

            $productId = (int) $productLine['id_product'];
            $combinationId = (int) MlabFactoryApiHelper::getValue($productLine, 'id_product_attribute', 0);
            $customizationId = (int) MlabFactoryApiHelper::getValue($productLine, 'id_customization', 0);
            $deliveryAddressId = $cart->id_address_delivery ? (int) $cart->id_address_delivery : 0;

            [$necklace, $harness] = $this->resolveConfigurator($cart, $productLine);
            if ($necklace) {
                if (!empty($payload['id_cart']) && $idCustomer <= 0 && $idGuestProvided <= 0) {
                    throw new MlabFactoryApiException('Cart owner is required.', 403);
                }
                MlabNecklaceCart::mutate($cart, $productLine, $this->harnessWrite);
                continue;
            }

            // Validazione operatore
            $operation = $productLine['op'] ?? 'up';
            if ($operation !== null && !in_array($operation, array('up', 'down'), true)) {
                throw new MlabFactoryApiException(
                    'Invalid op value. Allowed: "up", "down".',
                    422,
                    array('op' => $operation)
                );
            }

            if ($harness) {
                MlabFactoryHarnessCart::mutate($this->module, $cart, $productLine);
                continue;
            }

            // --- GESTIONE CUSTOMIZZAZIONI ---
            $customFields = MlabFactoryApiHelper::getValue($productLine, 'customizations', array());
            $customizationFieldIds = array();

            if (!empty($customFields) && is_array($customFields)) {
                $product = new Product($productId);
                if (!Validate::isLoadedObject($product)) {
                    throw new MlabFactoryApiException(
                        'Product not found.',
                        404,
                        array('id_product' => $productId)
                    );
                }

                $allowedFields = $product->getCustomizationFieldIds();
                $allowedById = array();
                foreach ($allowedFields as $f) {
                    $allowedById[(int) $f['id_customization_field']] = (int) $f['type'];
                }

                foreach ($customFields as $field) {
                    if (!is_array($field)) {
                        throw new MlabFactoryApiException('Each customization field must be an object.', 422);
                    }
                    MlabFactoryApiHelper::requireFields($field, array('id_customization_field', 'value'));
                    $fieldId = (int) $field['id_customization_field'];

                    if (!isset($allowedById[$fieldId])) {
                        throw new MlabFactoryApiException(
                            'Invalid customization field for this product.',
                            422,
                            array(
                                'id_product' => $productId,
                                'id_customization_field' => $fieldId,
                            )
                        );
                    }

                    $type = $allowedById[$fieldId];

                    if ($type == Product::CUSTOMIZE_TEXTFIELD) {
                        $result = $cart->addTextFieldToProduct(
                            $productId,
                            $fieldId,
                            Product::CUSTOMIZE_TEXTFIELD,
                            (string) $field['value'],
                            true
                        );
                    } else {
                        $result = $cart->addPictureToProduct(
                            $productId,
                            $fieldId,
                            Product::CUSTOMIZE_FILE,
                            (string) $field['value'],
                            true
                        );
                    }

                    if (!$result) {
                        throw new MlabFactoryApiException(
                            'Unable to save customization field.',
                            422,
                            array('field' => $field)
                        );
                    }

                    // Salva l'id_customization associato a questo field
                    $customizationFieldIds[$fieldId] = (int) $result;
                }

                // Native addTextFieldToProduct/addPictureToProduct return the pending row ID.
                // getProductCustomization takes a field type, not a combination ID.
                $customizationId = (int) end($customizationFieldIds);
                if (!Db::getInstance()->update(
                    'customization',
                    array('id_product_attribute' => $combinationId, 'id_address_delivery' => $deliveryAddressId),
                    'id_customization = ' . $customizationId . ' AND id_cart = ' . (int) $cart->id . ' AND id_product = ' . $productId
                )) {
                    throw new MlabFactoryApiException('Unable to associate customization with cart row.', 500);
                }
            }
            // --- FINE GESTIONE CUSTOMIZZAZIONI ---

            // Notes use native text customization so distinct selections remain distinct rows.
            $notes = $productLine['notes'] ?? null;
            if ($notes !== null && $notes !== '') {
                $customizationId = MlabFactoryCartNotes::save($cart, $productId, $combinationId, $notes);
            }
            if ($customizationId > 0) {
                MlabFactoryCartNotes::assertOwned($cart, $productId, $combinationId, $customizationId);
            }

            $updated = $cart->updateQty(
                $quantity,
                $productId,
                $combinationId,
                $customizationId > 0 ? $customizationId : null,
                $operation,
                $deliveryAddressId,
                null,
                true,
                true
            );

            if ($updated <= 0) {
                $shopId = (int) Context::getContext()->shop->id;
                $failedProduct = new Product($productId, false, (int) Configuration::get('PS_LANG_DEFAULT'), $shopId);
                $failedCombination = $combinationId > 0 ? new Combination($combinationId) : null;
                $minimumQuantity = $combinationId > 0
                    ? (int) ProductAttribute::getAttributeMinimalQty($combinationId)
                    : (int) $failedProduct->minimal_quantity;
                $reason = 'cart_update_failed';
                if (!Validate::isLoadedObject($failedProduct)) {
                    $reason = 'product_not_found';
                } elseif ($failedCombination && (!Validate::isLoadedObject($failedCombination) || (int) $failedCombination->id_product !== $productId)) {
                    $reason = 'combination_does_not_belong_to_product';
                } elseif (!$failedProduct->available_for_order) {
                    $reason = 'product_not_available_for_order';
                } elseif (Configuration::isCatalogMode()) {
                    $reason = 'catalog_mode_enabled';
                } elseif ($updated === -1) {
                    $reason = 'minimum_quantity_not_met';
                }
                throw new MlabFactoryApiException(
                    'Unable to add product to cart.',
                    422,
                    array(
                        'product' => $productLine,
                        'reason' => $reason,
                        'update_result' => $updated,
                        'minimum_quantity' => $minimumQuantity,
                        'available_for_order' => (bool) $failedProduct->available_for_order,
                        'combination_product_id' => $failedCombination ? (int) $failedCombination->id_product : null,
                        'id_shop' => $shopId,
                    )
                );
            }
        }

        // --- CARRIER ---
        $carrierId = (int) MlabFactoryApiHelper::getValue($payload, 'id_carrier', 0);
        if ($carrierId > 0) {
            if (!Carrier::checkCarrierZone($carrierId, (int) $cart->id_address_delivery)) {
                // opzionale: validazione zona carrier
            }
            $cart->id_carrier = $carrierId;
            if ((int) $cart->id_address_delivery > 0) {
                $cart->setDeliveryOption(array((int) $cart->id_address_delivery => $carrierId . ','));
            }
        }

        if (!$cart->update()) {
            throw new MlabFactoryApiException('Unable to persist cart.', 500);
        }

        return array(
            'message' => !empty($payload['id_cart']) ? 'Cart updated successfully.' : 'Cart created successfully.',
            'cart' => MlabFactoryApiHelper::serializeCart($cart) + ($previewAccessKey ? ['preview_access_key' => $previewAccessKey] : []),
        );
    }

    protected function handleDeleteRequest()
    {
        $payload = $this->getJsonPayload();

        $idCart = (int) MlabFactoryApiHelper::getValue($payload, 'id_cart', 0);
        $idCustomer = (int) MlabFactoryApiHelper::getValue($payload, 'id_customer', 0);
        $idGuest = (int) MlabFactoryApiHelper::getValue($payload, 'id_guest', 0);

        if ($idCart <= 0) {
            throw new MlabFactoryApiException('You must provide id_cart.', 422);
        }

        if ($idCustomer <= 0 && $idGuest <= 0) {
            throw new MlabFactoryApiException('You must provide id_customer or id_guest.', 422);
        }

        $cart = new Cart($idCart);
        if (!Validate::isLoadedObject($cart)) {
            throw new MlabFactoryApiException('Cart not found.', 404, array('id_cart' => $idCart));
        }

        if ($idCustomer > 0 && (int) $cart->id_customer !== $idCustomer) {
            throw new MlabFactoryApiException(
                'Cart does not belong to the customer.',
                422,
                array('id_cart' => $idCart, 'id_customer' => $idCustomer)
            );
        }

        if ($idCustomer <= 0 && ((int) $cart->id_customer > 0 || (int) $cart->id_guest !== $idGuest)) {
            throw new MlabFactoryApiException(
                'Cart does not belong to the guest.',
                422,
                array('id_cart' => $idCart, 'id_guest' => $idGuest)
            );
        }

        $linkedOrder = (int) Db::getInstance()->getValue(
            'SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders`
             WHERE `id_cart` = ' . $idCart
        );
        if ($linkedOrder > 0) {
            throw new MlabFactoryApiException(
                'Cart is linked to an existing order and cannot be deleted.',
                422,
                array('id_cart' => $idCart, 'id_order' => $linkedOrder)
            );
        }

        foreach ($cart->getProducts() as $product) {
            $productDeliveryAddress = isset($product['id_address_delivery'])
                ? (int) $product['id_address_delivery']
                : 0;

            $cart->deleteProduct(
                (int) $product['id_product'],
                (int) $product['id_product_attribute'],
                (int) $product['id_customization'],
                $productDeliveryAddress
            );
        }

        if (!$cart->delete()) {
            throw new MlabFactoryApiException('Unable to delete cart.', 500, array('id_cart' => $idCart));
        }

        return array(
            'message' => 'Cart deleted successfully.',
            'id_cart' => $idCart,
        );
    }

    protected function resolveConfigurator(Cart $cart, array $line): array
    {
        $necklace = MlabNecklaceCart::applies($cart, $line);
        $harness = MlabFactoryHarnessCart::applies($this->module, $cart, $line);
        if (!$necklace || !$harness) {
            return [$necklace, $harness];
        }

        $id = (int) ($line['id_customization'] ?? 0);
        if ($id > 0 && !array_key_exists('necklace', $line) && !array_key_exists('harness', $line)
            && (($line['op'] ?? 'up') === 'down' || (int) $line['quantity'] === 0)) {
            $necklace = isset(MlabNecklaceCart::cartRows($cart)[$id]);
            $harness = MlabFactoryHarnessCart::stored($cart, (int) $line['id_product'], $id) !== null;
            if ($necklace !== $harness) {
                return [$necklace, $harness];
            }
        }

        throw new MlabFactoryApiException('Conflicting cart product configurations.', 422);
    }

    protected function handleGetRequest()
    {
        $idCustomer = (int) Tools::getValue('id_customer');
        $idGuest = (int) Tools::getValue('id_guest');
        $idCart = (int) Tools::getValue('id_cart');

        if ($idCustomer <= 0 && $idGuest <= 0) {
            throw new MlabFactoryApiException('You must provide id_customer or id_guest.', 422);
        }

        if ($idCustomer > 0 && $idGuest > 0) {
            throw new MlabFactoryApiException('Provide only one owner identifier: id_customer or id_guest.', 422);
        }

        $openAccountCart = (bool) Tools::getValue('open_account_cart');
        if ($openAccountCart && ($idCustomer <= 0 || $idGuest > 0)) {
            throw new MlabFactoryApiException('Customer is required.', 422);
        }
        $cart = $idCart > 0
            ? $this->getCartById($idCart, $idCustomer, $idGuest)
            : $this->getLatestOpenCart($idCustomer, $idGuest);

        // The idempotent claim retry may return a cart that already has an order;
        // ownership and shop are still enforced by getCartById and the shop check.
        $includeOrdered = $openAccountCart && (bool) Tools::getValue('include_ordered');
        if ($openAccountCart && ((int) $cart->id_shop !== (int) $this->context->shop->id || (!$includeOrdered && $cart->orderExists()))) {
            throw new MlabFactoryApiException('Open cart not found.', 404);
        }
        if ($openAccountCart) MlabFactoryCoupon::setContext($cart, $this->context);
        return array(
            'message' => 'Cart retrieved successfully.',
            'cart' => MlabFactoryApiHelper::serializeCart($cart),
        );
    }

    protected function getCartById($idCart, $idCustomer, $idGuest)
    {
        $cart = new Cart((int) $idCart);
        if (!Validate::isLoadedObject($cart)) {
            throw new MlabFactoryApiException('Cart not found.', 404, array('id_cart' => (int) $idCart));
        }

        if ($idCustomer > 0 && (int) $cart->id_customer !== (int) $idCustomer) {
            throw new MlabFactoryApiException(
                'Cart does not belong to the customer.',
                404,
                array('id_cart' => (int) $idCart)
            );
        }

        if ($idGuest > 0 && ((int) $cart->id_customer > 0 || (int) $cart->id_guest !== (int) $idGuest)) {
            throw new MlabFactoryApiException(
                'Cart does not belong to the guest.',
                404,
                array('id_cart' => (int) $idCart)
            );
        }

        return $cart;
    }

    protected function getLatestOpenCart($idCustomer, $idGuest)
    {
        $where = $idCustomer > 0
            ? 'c.`id_customer` = ' . (int) $idCustomer
            : 'c.`id_customer` = 0 AND c.`id_guest` = ' . (int) $idGuest;

        $shopFilter = '';
        if (isset($this->context->shop) && Validate::isLoadedObject($this->context->shop)) {
            $shopFilter = ' AND c.`id_shop` = ' . (int) $this->context->shop->id;
        }

        $cartId = (int) Db::getInstance()->getValue(
            'SELECT c.`id_cart`
            FROM `' . _DB_PREFIX_ . 'cart` c
            LEFT JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_cart` = c.`id_cart`)
            WHERE ' . $where . $shopFilter . ' AND o.`id_order` IS NULL
            ORDER BY c.`date_upd` DESC, c.`id_cart` DESC
            LIMIT 1'
        );

        if ($cartId <= 0) {
            throw new MlabFactoryApiException(
                'No open cart found for the requested owner.',
                404,
                array(
                    'id_customer' => (int) $idCustomer,
                    'id_guest' => (int) $idGuest,
                )
            );
        }

        return new Cart($cartId);
    }

    protected function createGuest()
    {
        $guest = new Guest();
        $guest->id_operating_system = 0;
        $guest->id_web_browser = 0;
        $guest->accept_language = '';
        $guest->mobile_theme = false;

        if (!$guest->add()) {
            throw new MlabFactoryApiException('Unable to create guest.', 500);
        }

        return (int) $guest->id;
    }
}
