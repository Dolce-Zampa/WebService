<?php
require_once __DIR__ . '/MlabFactoryCartNotes.php';
require_once __DIR__ . '/MlabFactoryApiException.php';
require_once __DIR__ . '/MlabNecklaceCart.php';
require_once __DIR__ . '/MlabFactoryHarnessCart.php';

class MlabFactoryApiHelper
{
    public static function getArrayValue(array $data, $key, array $fallbackKeys = array())
    {
        if (array_key_exists($key, $data)) {
            return $data[$key];
        }

        foreach ($fallbackKeys as $fallbackKey) {
            if (array_key_exists($fallbackKey, $data)) {
                return $data[$fallbackKey];
            }
        }

        return null;
    }

    public static function getValue(array $data, $key, $default = null)
    {
        if (array_key_exists($key, $data)) {
            return $data[$key];
        }

        if (is_null($default)) {
            throw new MlabFactoryApiException('Missing required field: ' . $key, 422);
        }

        return $default;
    }

    public static function requireFields(array $data, array $fields)
    {
        $missing = array();

        foreach ($fields as $field) {
            if (!array_key_exists($field, $data) || $data[$field] === '' || $data[$field] === null) {
                $missing[] = $field;
            }
        }

        if (!empty($missing)) {
            throw new MlabFactoryApiException('Missing required fields.', 422, array('missing_fields' => $missing));
        }
    }

    public static function toBool($value, $default = false)
    {
        if ($value === null || $value === '') {
            return (bool) $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower((string) $value), array('1', 'true', 'yes', 'y', 'on'), true);
    }

    /**
     * Read module settings from PrestaShop's parameters.php, with the standard
     * PrestaShop Configuration store as a fallback for existing installations.
     */
    public static function getPurchaseProtectionConfig($parameter, $configurationKey)
    {
        if (defined('_PS_ROOT_DIR_')) {
            $parametersFile = _PS_ROOT_DIR_ . '/app/config/parameters.php';
            if (is_file($parametersFile) && is_readable($parametersFile)) {
                $settings = require $parametersFile;
                if (is_array($settings) && isset($settings['parameters']) && is_array($settings['parameters'])
                    && array_key_exists($parameter, $settings['parameters'])
                    && $settings['parameters'][$parameter] !== null && $settings['parameters'][$parameter] !== '') {
                    return $settings['parameters'][$parameter];
                }
            }
        }

        if (class_exists('Configuration')) {
            $value = Configuration::get($configurationKey);
            if ($value !== false && $value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    public static function getCustomerPayload(array $payload)
    {
        $customer = self::getArrayValue($payload, 'customer');

        if (is_array($customer)) {
            return $customer;
        }

        return $payload;
    }

    public static function getCartPayload(array $payload)
    {
        $cart = self::getArrayValue($payload, 'cart');

        if (is_array($cart)) {
            return $cart;
        }

        return $payload;
    }

    public static function hashPassword($plainPassword)
    {
        $plainPassword = (string) $plainPassword;

        try {
            $crypto = \PrestaShop\PrestaShop\Adapter\ServiceLocator::get('\\PrestaShop\\PrestaShop\\Core\\Crypto\\Hashing');
            return $crypto->hash($plainPassword);
        } catch (Exception $e) {
            if (function_exists('password_hash')) {
                return password_hash($plainPassword, PASSWORD_BCRYPT);
            }
            return md5(_COOKIE_KEY_ . $plainPassword);
        }
    }

    public static function verifyPassword($plainPassword, $hashedPassword)
    {
        $plainPassword = (string) $plainPassword;
        $hashedPassword = (string) $hashedPassword;

        if ($hashedPassword === '') {
            return false;
        }

        try {
            $crypto = \PrestaShop\PrestaShop\Adapter\ServiceLocator::get('\\PrestaShop\\PrestaShop\\Core\\Crypto\\Hashing');
            return $crypto->checkHash($plainPassword, $hashedPassword);
        } catch (Exception $e) {
            if (function_exists('password_verify') && password_verify($plainPassword, $hashedPassword)) {
                return true;
            }
            return md5(_COOKIE_KEY_ . $plainPassword) === $hashedPassword;
        }
    }

    public static function getCustomerByEmail($email)
    {
        $sql = 'SELECT `id_customer` FROM `' . _DB_PREFIX_ . 'customer` 
                WHERE `email` = \'' . pSQL($email) . '\'
                AND `is_guest` = 0
                AND `deleted` = 0';
        
        $customerId = (int) Db::getInstance()->getValue($sql);

        if ($customerId <= 0) {
            return null;
        }

        $customer = new Customer($customerId);

        if (!Validate::isLoadedObject($customer)) {
            return null;
        }

        return $customer;
    }

    public static function createCustomerFromPayload(array $payload, $defaultActive)
    {
        $email = trim((string) self::getValue($payload, 'email'));
        if (!Validate::isEmail($email)) {
            throw new MlabFactoryApiException('Invalid email address.', 422);
        }

        if (self::getCustomerByEmail($email)) {
            throw new MlabFactoryApiException('Customer already exists.', 409, array('email' => $email));
        }

        $customer = new Customer();
        $customer->id_gender = (int) self::getValue($payload, 'id_gender', 0);
        $customer->firstname = trim((string) self::getValue($payload, 'firstname'));
        $customer->lastname = trim((string) self::getValue($payload, 'lastname'));
        $customer->email = $email;
        $customer->passwd = self::hashPassword(self::getValue($payload, 'password'));
        $customer->birthday = (string) self::getValue($payload, 'birthday', '');
        $customer->newsletter = (int) self::toBool(self::getValue($payload, 'newsletter', false));
        $customer->optin = (int) self::toBool(self::getValue($payload, 'optin', false));
        $customer->id_default_group = (int) self::getValue($payload, 'id_default_group', Configuration::get('PS_CUSTOMER_GROUP'));
        $customer->active = (int) self::toBool(self::getValue($payload, 'active', $defaultActive), $defaultActive);
        $customer->id_lang = (int) self::getValue($payload, 'id_lang', Configuration::get('PS_LANG_DEFAULT'));
        $customer->secure_key = md5(uniqid((string) mt_rand(), true));

        if (!$customer->validateFields(false) || !$customer->validateController()) {
            throw new MlabFactoryApiException('Invalid customer payload.', 422);
        }

        if (!$customer->add()) {
            throw new MlabFactoryApiException('Unable to create customer.', 500);
        }

        return $customer;
    }

    public static function serializeCustomer(Customer $customer)
    {
        return array(
            'id' => (int) $customer->id,
            'id_default_group' => (int) $customer->id_default_group,
            'id_gender' => (int) $customer->id_gender,
            'firstname' => (string) $customer->firstname,
            'lastname' => (string) $customer->lastname,
            'email' => (string) $customer->email,
            'birthday' => (string) $customer->birthday,
            'newsletter' => (bool) $customer->newsletter,
            'optin' => (bool) $customer->optin,
            'active' => (bool) $customer->active,
            'secure_key' => (string) $customer->secure_key,
        );
    }

    public static function serializeAddress(Address $address)
    {
        return array(
            'id' => (int) $address->id,
            'alias' => (string) $address->alias,
            'firstname' => (string) $address->firstname,
            'lastname' => (string) $address->lastname,
            'company' => (string) $address->company,
            'address1' => (string) $address->address1,
            'address2' => (string) $address->address2,
            'postcode' => (string) $address->postcode,
            'city' => (string) $address->city,
            'id_country' => (int) $address->id_country,
            'id_state' => (int) $address->id_state,
            'phone' => (string) $address->phone,
            'phone_mobile' => (string) $address->phone_mobile,
            'dni' => (string) $address->dni,
            'vat_number' => (string) $address->vat_number,
        );
    }

    private static function getCoverImage($product): int
    {
        $idImage = 0;
        $idProduct = (int) $product['id_product'];
        $idProductAttribute = (int) $product['id_product_attribute'];

        if ($idProductAttribute > 0) {
            // Query diretta alla tabella product_attribute_image
                    $sql = 'SELECT `id_image` 
                FROM `' . _DB_PREFIX_ . 'product_attribute_image` 
                WHERE `id_product_attribute` = ' . (int) $idProductAttribute;
        
                $images = Db::getInstance()->executeS($sql);
                
                // Prendi la prima immagine se esiste
                if (!empty($images) && isset($images[0]['id_image'])) {
                    $idImage = (int) $images[0]['id_image'];
                }
        }

        // Fallback all'immagine di copertina
        if ($idImage == 0) {
            $cover = Product::getCover($idProduct);
            $idImage = (int) ($cover['id_image'] ?? 0);
        }

        return $idImage;
    }

    public static function serializeCart(Cart $cart)
    {
        MlabFactoryHarnessCart::assertRuntime($cart);
        $cartProducts = $cart->getProducts();
        $protectionId = self::getPurchaseProtectionConfig('purchase_protection_product_id', 'PURCHASE_PROTECTION_PRODUCT_ID');
        $protectionId = (int) $protectionId;
        $metadataByProductId = array();
        $productIds = array_unique(array_map(function ($product) {
            return (int) $product['id_product'];
        }, $cartProducts));

        // Fetch metadata once for the whole cart, including repeated variants.
        if (!empty($productIds)) {
            $metadata = Db::getInstance()->executeS(
                'SELECT p.id_product, p.id_manufacturer, p.id_supplier, p.is_virtual,
                    m.name AS manufacturer_name, pl.link_rewrite,
                    c.active AS configurator_active, c.json AS configurator_json
                FROM `' . _DB_PREFIX_ . 'product` p
                LEFT JOIN `' . _DB_PREFIX_ . 'manufacturer` m ON m.id_manufacturer = p.id_manufacturer
                LEFT JOIN `' . _DB_PREFIX_ . 'webserviceapi_configurator` c ON c.id_product = p.id_product
                    AND c.id_shop = ' . (int) $cart->id_shop . '
                LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON pl.id_product = p.id_product
                    AND pl.id_lang = ' . (int) $cart->id_lang . '
                    AND pl.id_shop = ' . (int) $cart->id_shop . '
                WHERE p.id_product IN (' . implode(',', $productIds) . ')'
            );
            if ($metadata === false) {
                throw new MlabFactoryApiException('Unable to retrieve cart product metadata.', 500);
            }
            foreach ($metadata as $row) {
                $metadataByProductId[(int) $row['id_product']] = $row;
            }
        }

        $necklaces = MlabNecklaceCart::cartRows($cart);
        $products = array();
        foreach ($cartProducts as $product) {
            $metadata = $metadataByProductId[(int) $product['id_product']] ?? array();

            //get image id
            $idImage = self::getCoverImage($product);
            $customizationId = (int) ($product['id_customization'] ?? 0);
            $necklace = isset($necklaces[$customizationId]) ? MlabNecklaceCart::metadata($necklaces[$customizationId]) : null;
            $harness = MlabFactoryHarnessCart::stored($cart, (int) $product['id_product'], $customizationId);
            $products[] = array(
                'id_product' => (int) $product['id_product'],
                'id_image' => $idImage,
                'id_product_attribute' => (int) $product['id_product_attribute'],
                'id_customization' => (int) $product['id_customization'],
                'necklace' => $necklace,
                'notes' => MlabFactoryCartNotes::get($cart, (int) $product['id_product'], (int) $product['id_customization']),
                'requires_harness_quote' => $harness !== null || ($necklace === null && MlabFactoryHarnessQuote::isHarness($metadata)),
                'harness' => $harness,
                'name' => (string) $product['name'],
                'is_virtual' => (bool) ($metadata['is_virtual'] ?? $product['is_virtual'] ?? false),
                'is_purchase_protection' => $protectionId > 0 && (int) $product['id_product'] === $protectionId,
                'id_manufacturer' => (int) ($metadata['id_manufacturer'] ?? $product['id_manufacturer'] ?? 0),
                'manufacturer_name' => (string) ($metadata['manufacturer_name'] ?? ''),
                'id_supplier' => (int) ($metadata['id_supplier'] ?? $product['id_supplier'] ?? 0),
                'link_rewrite' => (string) ($metadata['link_rewrite'] ?? $product['link_rewrite'] ?? ''),
                'reference' => (string) $product['reference'],
                'attributes' => (string) ($product['attributes'] ?? ''),
                'quantity' => (int) $product['cart_quantity'],
                // price_wt/total_wt are tax-inclusive. Preserve the
                // corresponding tax-exclusive values when PrestaShop exposes
                // them so an immutable checkout snapshot can retain both.
                'price_tax_excl' => isset($product['price']) ? (float) $product['price'] : null,
                'total_tax_excl' => isset($product['total']) ? (float) $product['total'] : null,
                'price_wt' => (float) $product['price_wt'],
                'total_wt' => (float) $product['total_wt'],
            );
        }

        $cartRules = array();
        foreach ($cart->getCartRules(CartRule::FILTER_ACTION_ALL, false) as $cartRule) {
            $cartRules[] = array(
                'id' => isset($cartRule['id_cart_rule']) ? (int) $cartRule['id_cart_rule'] : 0,
                'code' => isset($cartRule['code']) ? (string) $cartRule['code'] : '',
                'name' => isset($cartRule['name']) ? (string) $cartRule['name'] : '',
                'description' => isset($cartRule['description']) ? (string) $cartRule['description'] : '',
                'reduction_percent' => isset($cartRule['reduction_percent']) ? (float) $cartRule['reduction_percent'] : 0.0,
                'reduction_amount' => isset($cartRule['reduction_amount']) ? (float) $cartRule['reduction_amount'] : 0.0,
            );
        }

        return array(
            'id' => (int) $cart->id,
            'id_customer' => (int) $cart->id_customer,
            'id_guest' => (int) $cart->id_guest,
            'id_currency' => (int) $cart->id_currency,
            'currency_iso' => (string) (new Currency((int) $cart->id_currency))->iso_code,
            'id_lang' => (int) $cart->id_lang,
            'id_address_delivery' => (int) $cart->id_address_delivery,
            'id_address_invoice' => (int) $cart->id_address_invoice,
            'id_carrier' => (int) $cart->id_carrier,
            'is_virtual' => !empty($products) && (bool) $cart->isVirtualCart(),
            'secure_key' => (string) $cart->secure_key,
            'totals' => array(
                'products_tax_incl' => (float) $cart->getOrderTotal(true, Cart::ONLY_PRODUCTS),
                'shipping_tax_incl' => (float) $cart->getOrderTotal(true, Cart::ONLY_SHIPPING),
                'grand_total_tax_incl' => (float) $cart->getOrderTotal(true, Cart::BOTH),
            ),
            'products' => $products,
            'cart_rules' => $cartRules,
        );
    }

    public static function serializeOrder(Order $order)
    {
        $necklaces = MlabNecklaceCart::orderRows($order);
        $orderRows = array();
        foreach ($order->getProducts() as $product) {
            $cover = Image::getCover((int) $product['product_id']);
            $orderRows[] = array(
                'id_product' => (int) $product['product_id'],
                'id_product_attribute' => (int) $product['product_attribute_id'],
                'id_customization' => (int) ($product['id_customization'] ?? 0),
                'necklace' => $necklaces[(int) ($product['id_customization'] ?? 0)] ?? null,
                'reference' => (string) $product['product_reference'],
                'name' => (string) $product['product_name'],
                'id_image' => !empty($cover['id_image']) ? (int) $cover['id_image'] : null,
                'quantity' => (int) $product['product_quantity'],
                'unit_price_tax_incl' => (float) $product['unit_price_tax_incl'],
                'total_price_tax_incl' => (float) $product['total_price_tax_incl'],
            );
        }

        $deliveryAddress = new Address((int) $order->id_address_delivery);
        $invoiceAddress = new Address((int) $order->id_address_invoice);
        $customer = new Customer((int) $order->id_customer);
        $currency = new Currency((int) $order->id_currency);

        return array(
            'id' => (int) $order->id,
            'reference' => (string) $order->reference,
            'id_cart' => (int) $order->id_cart,
            'id_carrier' => (int) $order->id_carrier,
            'id_lang' => (int) $order->id_lang,
            'id_customer' => (int) $order->id_customer,
            'id_currency' => (int) $order->id_currency,
            'current_state' => (int) $order->current_state,
            'current_state_name' => (string) self::getOrderStateName((int) $order->current_state, (int) $order->id_lang),
            'payment' => (string) $order->payment,
            'module' => (string) $order->module,
            'is_virtual' => (bool) $order->isVirtual(),
            'date_add' => (string) $order->date_add,
            'total_paid_tax_incl' => (float) $order->total_paid_tax_incl,
            'total_paid_tax_excl' => (float) $order->total_paid_tax_excl,
            'total_products_wt' => (float) $order->total_products_wt,
            'total_products' => (float) $order->total_products,
            'total_shipping_tax_incl' => (float) $order->total_shipping_tax_incl,
            'total_shipping_tax_excl' => (float) $order->total_shipping_tax_excl,
            'totals' => array(
                'products_tax_incl' => (float) $order->total_products_wt,
                'products_tax_excl' => (float) $order->total_products,
                'shipping_tax_incl' => (float) $order->total_shipping_tax_incl,
                'shipping_tax_excl' => (float) $order->total_shipping_tax_excl,
                'discounts_tax_incl' => (float) $order->total_discounts_tax_incl,
                'discounts_tax_excl' => (float) $order->total_discounts_tax_excl,
                'paid_tax_incl' => (float) $order->total_paid_tax_incl,
                'paid_tax_excl' => (float) $order->total_paid_tax_excl,
            ),
            'currency' => array(
                'id' => (int) $currency->id,
                'iso_code' => (string) $currency->iso_code,
                'sign' => (string) $currency->sign,
            ),
            'customer' => Validate::isLoadedObject($customer) ? self::serializeCustomer($customer) : null,
            'delivery_address' => Validate::isLoadedObject($deliveryAddress) ? self::serializeAddress($deliveryAddress) : null,
            'invoice_address' => Validate::isLoadedObject($invoiceAddress) ? self::serializeAddress($invoiceAddress) : null,
            'products' => $orderRows,
        );
    }

    public static function getOrderStateName($orderStateId, $languageId)
    {
        if ($orderStateId <= 0) {
            return '';
        }

        $languageId = $languageId > 0 ? (int) $languageId : (int) Configuration::get('PS_LANG_DEFAULT');

        return (string) Db::getInstance()->getValue(
            'SELECT osl.`name`
            FROM `' . _DB_PREFIX_ . 'order_state_lang` osl
            WHERE osl.`id_order_state` = ' . (int) $orderStateId . '
              AND osl.`id_lang` = ' . $languageId
        );
    }

    public static function ensureCustomerExists($customerId)
    {
        $customer = new Customer((int) $customerId);
        if (!Validate::isLoadedObject($customer)) {
            throw new MlabFactoryApiException('Customer not found.', 404, array('id_customer' => (int) $customerId));
        }

        return $customer;
    }

    public static function createCustomerFromGuest(Cart $cart, array $payload)
    {
        $guest = new Guest((int) $cart->id_guest);
        if (!Validate::isLoadedObject($guest)) {
            throw new MlabFactoryApiException('Guest not found.', 404, array('id_guest' => (int) $cart->id_guest));
        }

        // Get email from payload
        $email = trim((string) self::getValue($payload, 'email', ''));
        if (empty($email)) {
            throw new MlabFactoryApiException('Email is required for guest checkout.', 422);
        }

        // Check if customer already exists with this email. Guests must NOT be ignored here,
        // otherwise a customer created by a previous guest checkout would never be matched and
        // a new duplicate guest customer would be created on every subsequent checkout attempt.
        $existingCustomerId = (int) Customer::customerExists($email, true, false);

        if ($existingCustomerId > 0) {
            // Customer already exists - use existing customer
            $existingCustomer = new Customer($existingCustomerId);

            if (!Validate::isLoadedObject($existingCustomer)) {
                throw new MlabFactoryApiException('Customer found but cannot be loaded.', 500, array('id_customer' => $existingCustomerId));
            }

            // If customer was a guest and wants to upgrade to registered, update it
            $shouldRegister = self::toBool(self::getValue($payload, 'create_account', false));
            if ($existingCustomer->is_guest && $shouldRegister) {
                $existingCustomer->is_guest = 0;
                $existingCustomer->active = 1;
                $existingCustomer->id_default_group = (int) Configuration::get('PS_CUSTOMER_GROUP');

                // Update password if provided
                $plainPassword = trim((string) self::getValue($payload, 'password', ''));
                if (!empty($plainPassword)) {
                    $existingCustomer->passwd = self::hashPassword($plainPassword);
                } else {
                    $plainPassword = Tools::passwdGen(8);
                    $existingCustomer->passwd = self::hashPassword($plainPassword);
                }

                if ($existingCustomer->update()) {
                    // Send welcome email for the upgrade
                    Mail::Send(
                        (int) Configuration::get('PS_LANG_DEFAULT'),
                        'account',
                        Mail::l('Welcome!'),
                        array(
                            '{firstname}' => $existingCustomer->firstname,
                            '{lastname}' => $existingCustomer->lastname,
                            '{email}' => $existingCustomer->email,
                            '{passwd}' => $plainPassword
                        ),
                        $existingCustomer->email,
                        $existingCustomer->firstname . ' ' . $existingCustomer->lastname
                    );
                }
            }

            return $existingCustomer;
        }

        // Customer doesn't exist - create new one
        $shouldRegister = self::toBool(self::getValue($payload, 'create_account', false));

        if (!$shouldRegister) {
            // Guest checkout - create temporary customer
            $customer = new Customer();
            $customer->email = $email;
            $customer->firstname = trim((string) self::getValue($payload, 'firstname', 'Guest'));
            $customer->lastname = trim((string) self::getValue($payload, 'lastname', 'Customer'));
            $customer->passwd = md5(pSQL(_COOKIE_KEY_ . time()));
            $customer->is_guest = 1;
            $customer->id_default_group = (int) Configuration::get('PS_GUEST_GROUP');

            if (!$customer->validateFields(false) || !$customer->add()) {
                throw new MlabFactoryApiException('Unable to create guest customer.', 500);
            }

            return $customer;
        }

        // Create registered account
        $customer = new Customer();
        $customer->email = $email;
        $customer->firstname = trim((string) self::getValue($payload, 'firstname', 'Guest'));
        $customer->lastname = trim((string) self::getValue($payload, 'lastname', 'Customer'));

        // SAVE DELIVERY ADDRESS FIRST TO GET ID FOR CUSTOMER VALIDATION
        if (!empty($payload['delivery_address']) && is_array($payload['delivery_address'])) {
            $deliveryAddress = self::ensureAddressForCustomer($customer, $payload['delivery_address']);
            $customer->id_address_delivery = (int) $deliveryAddress->id;
        }

        // SAVE INVOICE ADDRESS FIRST TO GET ID FOR CUSTOMER VALIDATION
        if (!empty($payload['invoice_address']) && is_array($payload['invoice_address'])) {
            $invoiceAddress = self::ensureAddressForCustomer($customer, $payload['invoice_address']);
            $customer->id_address_invoice = (int) $invoiceAddress->id;
        }

        // Generate password if provided, otherwise random
        $plainPassword = trim((string) self::getValue($payload, 'password', ''));
        if (empty($plainPassword)) {
            $plainPassword = Tools::passwdGen(8);
        }
        $customer->passwd = self::hashPassword($plainPassword);

        $customer->is_guest = 0;
        $customer->active = 1;
        $customer->id_default_group = (int) Configuration::get('PS_CUSTOMER_GROUP');
        $customer->newsletter = self::toBool(self::getValue($payload, 'newsletter', false));
        $customer->optin = self::toBool(self::getValue($payload, 'optin', false));

        if (!$customer->validateFields(false) || !$customer->add()) {
            throw new MlabFactoryApiException('Unable to create customer account.', 500);
        }

        // Send welcome email if configured
        if (
            !Mail::Send(
                (int) Configuration::get('PS_LANG_DEFAULT'),
                'account',
                Mail::l('Welcome!'),
                array(
                    '{firstname}' => $customer->firstname,
                    '{lastname}' => $customer->lastname,
                    '{email}' => $customer->email,
                    '{passwd}' => $plainPassword
                ),
                $customer->email,
                $customer->firstname . ' ' . $customer->lastname
            )
        ) {
            // Email send failure is not critical, just log it
            PrestaShopLogger::addLog('Unable to send welcome email to: ' . $customer->email, 2);
        }

        return $customer;
    }


    public static function ensureAddressForCustomer(Customer $customer, array $data)
    {
        if (!empty($data['country'])) {
            $countryIso = strtoupper(trim((string) $data['country']));
            $countryId = preg_match('/^[A-Z]{2}$/', $countryIso) ? (int) Country::getByIso($countryIso) : 0;
            if ($countryId <= 0) {
                throw new MlabFactoryApiException('Address country is invalid.', 422);
            }
            $data['id_country'] = $countryId;
        }

        if (!empty($data['id_address'])) {
            $address = new Address((int) $data['id_address']);
            if (!Validate::isLoadedObject($address) || (int) $address->id_customer !== (int) $customer->id) {
                throw new MlabFactoryApiException('Address does not belong to the customer.', 422, array('id_address' => (int) $data['id_address']));
            }
            if (count($data) === 1 && isset($data['id_address'])) {
                return $address;
            }
        } else {
            $address = new Address();
            $address->id_customer = (int) $customer->id;
        }

        if (!Validate::isLoadedObject($address)) {
            self::requireFields($data, array('address1', 'city', 'postcode', 'id_country'));
        }

        $address->alias = !empty($data['alias']) ? (string) $data['alias'] : (!empty($address->alias) ? (string) $address->alias : 'home');
        $address->firstname = !empty($data['firstname']) ? (string) $data['firstname'] : (!empty($address->firstname) ? (string) $address->firstname : (string) $customer->firstname);
        $address->lastname = !empty($data['lastname']) ? (string) $data['lastname'] : (!empty($address->lastname) ? (string) $address->lastname : (string) $customer->lastname);
        $address->company = (string) self::getValue($data, 'company', (string) $address->company);
        $address->vat_number = (string) self::getValue($data, 'vat_number', (string) $address->vat_number);
        $address->dni = (string) self::getValue($data, 'dni', (string) $address->dni);
        $address->address1 = (string) self::getValue($data, 'address1', (string) $address->address1);
        $address->address2 = (string) self::getValue($data, 'address2', (string) $address->address2);
        $address->postcode = (string) self::getValue($data, 'postcode', (string) $address->postcode);
        $address->city = (string) self::getValue($data, 'city', (string) $address->city);
        $currentCountryId = (int) $address->id_country;
        $fallbackCountryId = $currentCountryId > 0 ? $currentCountryId : (int) Configuration::get('PS_COUNTRY_DEFAULT');
        $address->id_country = (int) self::getValue($data, 'id_country', $fallbackCountryId);
        $address->id_state = (int) self::getValue($data, 'id_state', (int) $address->id_state);
        $address->phone = (string) self::getValue($data, 'phone', (string) $address->phone);
        $address->phone_mobile = (string) self::getValue($data, 'phone_mobile', (string) $address->phone_mobile);
        $address->other = (string) self::getValue($data, 'other', (string) $address->other);

        // if (!$address->validateFields(false) || !$address->validateController()) {
        //     $payload = json_encode($address->getFields());
        //     throw new MlabFactoryApiException('Invalid address payload.' . $payload, 422);
        // }

        $result = Validate::isLoadedObject($address) ? $address->update() : $address->add();
        if (!$result) {
            throw new MlabFactoryApiException('Unable to save address.', 500);
        }

        return $address;
    }

    public static function resolveCarrierId(Cart $cart, array $payload)
    {
        $carrierId = (int) self::getValue($payload, 'id_carrier', 0);
        if ($carrierId > 0) {
            $carrier = new Carrier($carrierId);
            if (!Validate::isLoadedObject($carrier)) {
                throw new MlabFactoryApiException('Carrier not found.', 404, array('id_carrier' => $carrierId));
            }

            return $carrierId;
        }

        if ((int) $cart->isVirtualCart()) {
            return 0;
        }

        if ((int) $cart->id_carrier > 0) {
            return (int) $cart->id_carrier;
        }

        throw new MlabFactoryApiException('A carrier is required to finalize a non-virtual cart.', 422);
    }

    public static function resolvePaymentModule($moduleName)
    {
        $moduleName = trim((string) $moduleName);
        if ($moduleName === '') {
            throw new MlabFactoryApiException('Payment module is not configured.', 500);
        }

        $module = Module::getInstanceByName($moduleName);
        if (!Validate::isLoadedObject($module) || !$module->active || !($module instanceof PaymentModule)) {
            throw new MlabFactoryApiException('Configured payment module is not available.', 500, array('payment_module' => $moduleName));
        }

        return $module;
    }
}
