<?php
require_once __DIR__ . '/MlabNecklaceQuote.php';
require_once __DIR__ . '/MlabNecklacePriceImpact.php';
require_once __DIR__ . '/MlabFactoryCartNotes.php';
require_once __DIR__ . '/MlabFactoryHarnessCart.php';

/** Server-owned selection and preview references, scoped to native customization rows. */
final class MlabNecklaceCart
{
    public static function install()
    {
        $db = Db::getInstance();
        return $db->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'webserviceapi_necklace_cart` (
            id_customization INT UNSIGNED NOT NULL PRIMARY KEY, id_cart INT UNSIGNED NOT NULL,
            id_shop INT UNSIGNED NOT NULL, id_product INT UNSIGNED NOT NULL, id_product_attribute INT UNSIGNED NOT NULL,
            configuration_json LONGTEXT NOT NULL, configuration_hash CHAR(64) NOT NULL,
            KEY cart_shop (id_cart, id_shop)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4')
            && $db->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'webserviceapi_necklace_preview` (
            id CHAR(32) NOT NULL PRIMARY KEY, id_cart INT UNSIGNED NOT NULL, id_shop INT UNSIGNED NOT NULL,
            id_product INT UNSIGNED NOT NULL, selection_hash CHAR(64) NOT NULL, storage_key VARCHAR(1024) NOT NULL,
            KEY cart_shop (id_cart, id_shop)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4')
            && $db->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'webserviceapi_necklace_order` (
            id_order INT UNSIGNED NOT NULL, id_customization INT UNSIGNED NOT NULL, id_product INT UNSIGNED NOT NULL,
            configuration_json LONGTEXT NOT NULL, configuration_hash CHAR(64) NOT NULL,
            PRIMARY KEY (id_order, id_customization)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4');
    }

    public static function configuration($productId, $shopId)
    {
        $row = Db::getInstance()->getRow('SELECT active, json FROM `' . _DB_PREFIX_ . 'webserviceapi_configurator`
            WHERE id_product = ' . (int) $productId . ' AND id_shop = ' . (int) $shopId);
        if (!$row || empty($row['active']) || MlabFactoryConfigurator::typeFromJson($row['json']) !== 'necklace') return null;
        $config = json_decode($row['json']);
        try {
            MlabNecklaceConfigurator::validate($config);
            MlabNecklaceConfigurator::assertCombinations($config, $productId, $shopId);
        } catch (InvalidArgumentException $error) {
            self::changed();
        }
        return $config;
    }

    public static function cartRows(Cart $cart)
    {
        $customized = array_filter($cart->getProducts(), function ($line) { return !empty($line['id_customization']); });
        if (!$customized) return [];
        $rows = Db::getInstance()->executeS('SELECT n.* FROM `' . _DB_PREFIX_ . 'webserviceapi_necklace_cart` n
            INNER JOIN `' . _DB_PREFIX_ . 'customization` c ON c.id_customization = n.id_customization
            AND c.id_cart = n.id_cart AND c.id_product = n.id_product AND c.id_product_attribute = n.id_product_attribute
            INNER JOIN `' . _DB_PREFIX_ . 'cart_product` cp ON cp.id_cart = c.id_cart AND cp.id_product = c.id_product
            AND cp.id_product_attribute = c.id_product_attribute AND cp.id_customization = c.id_customization
            WHERE n.id_cart = ' . (int) $cart->id . ' AND n.id_shop = ' . (int) $cart->id_shop);
        $result = [];
        foreach ($rows ?: [] as $row) {
            if (isset($row['configuration_json'], $row['id_customization'])) $result[(int) $row['id_customization']] = $row;
        }
        return $result;
    }

    public static function metadata(array $row)
    {
        $data = json_decode($row['configuration_json'], true);
        if (!is_array($data) || !hash_equals((string) $row['configuration_hash'], self::hash($data))) self::changed();
        $data['configurationHash'] = $row['configuration_hash'];
        return $data;
    }

    public static function applies(Cart $cart, array $line)
    {
        if (array_key_exists('necklace', $line)) return true;
        $rows = self::cartRows($cart);
        return isset($rows[(int) ($line['id_customization'] ?? 0)])
            || self::isNecklaceProduct((int) $line['id_product'], (int) $cart->id_shop);
    }

    private static function isNecklaceProduct($productId, $shopId)
    {
        $json = Db::getInstance()->getValue('SELECT json FROM `' . _DB_PREFIX_ . 'webserviceapi_configurator`
            WHERE id_product = ' . (int) $productId . ' AND id_shop = ' . (int) $shopId);
        return is_string($json) && MlabFactoryConfigurator::typeFromJson($json) === 'necklace';
    }

    /** The caller already holds the cart lock when sharing its write transaction. */
    public static function mutate(Cart $cart, array $line, $transactionAlreadyOpen = false)
    {
        $db = Db::getInstance();
        if (!$transactionAlreadyOpen && !$db->execute('START TRANSACTION')) self::failed();
        try {
            if (!$transactionAlreadyOpen) {
                // PrestaShop's getValue() appends LIMIT 1 after the locking clause.
                $db->executeS('SELECT id_cart FROM `' . _DB_PREFIX_ . 'cart` WHERE id_cart = ' . (int) $cart->id . ' FOR UPDATE', true, false);
            }
            if (Order::getIdByCartId((int) $cart->id)) self::changed();
            $productId = (int) $line['id_product']; $combinationId = (int) ($line['id_product_attribute'] ?? 0);
            $id = (int) ($line['id_customization'] ?? 0);
            $quantity = $line['quantity'] ?? null; $op = $line['op'] ?? 'up';
            if (!is_int($quantity) || $quantity < 1 || !in_array($op, ['up', 'down'], true)) self::invalid();
            if (!empty($line['notes']) || !empty($line['customizations'])) self::invalid();
            $rows = self::cartRows($cart); $stored = $rows[$id] ?? null;
            if ($id > 0) {
                MlabFactoryCartNotes::assertOwned($cart, $productId, $combinationId, $id);
                if (!$stored) self::invalid();
            }
            // Removal remains available when the catalog has been disabled or changed.
            if ($op === 'down') {
                if (!$stored || array_key_exists('necklace', $line)) self::invalid();
                $current = 0;
                foreach ($cart->getProducts() as $product) if ((int) $product['id_customization'] === $id) $current = (int) $product['cart_quantity'];
                if ($quantity >= $current) {
                    if (!$cart->deleteProduct($productId, $combinationId, $id)) self::failed();
                    if (!$db->delete('webserviceapi_necklace_cart', 'id_customization = ' . $id . ' AND id_cart = ' . (int) $cart->id)
                        || !$db->delete('webserviceapi_necklace_price', 'id_customization = ' . $id . ' AND id_cart = ' . (int) $cart->id)) self::failed();
                    if (!$transactionAlreadyOpen && !$db->execute('COMMIT')) self::failed();
                    Product::flushPriceCache(); $cart->getProducts(true); return;
                }
            }
            $config = self::configuration($productId, $cart->id_shop);
            if (!$config) self::changed();
            $old = $stored ? self::metadata($stored) : null;
            $input = $line['necklace'] ?? ($old['selection'] ?? null);
            if (!is_array($input)) self::invalid();
            $previewId = $input['previewId'] ?? (array_key_exists('necklace', $line) ? null : ($old['preview']['id'] ?? null));
            unset($input['previewId']);
            if (isset($input['quantity']) && $input['quantity'] !== $quantity) self::invalid();
            $input['quantity'] = $quantity;
            $selection = MlabNecklaceQuote::validateSelection($config, $input);
            if ($selection['combinationId'] !== $combinationId) self::invalid();
            unset($selection['quantity']);
            $data = self::data($config, $selection, self::preview($cart, $productId, $selection, $previewId));
            $notes = self::notes($data);
            if ($id <= 0) {
                $id = MlabFactoryCartNotes::save($cart, $productId, $combinationId, $notes);
            } else {
                MlabFactoryCartNotes::updateOwned($cart, $productId, $combinationId, $id, $notes);
            }
            $json = self::json($data); $hash = self::hash($data);
            if (!$db->insert('webserviceapi_necklace_cart', ['id_customization' => $id, 'id_cart' => (int) $cart->id,
                'id_shop' => (int) $cart->id_shop, 'id_product' => $productId, 'id_product_attribute' => $combinationId,
                'configuration_json' => pSQL($json, true), 'configuration_hash' => $hash], false, true, Db::REPLACE)) self::failed();
            MlabNecklacePriceImpact::save($cart, $productId, $combinationId, $id, array_map('get_object_vars', $config->charms), $selection['charms']);
            if ($cart->updateQty($quantity, $productId, $combinationId, $id, $op, (int) $cart->id_address_delivery, null, true, true) <= 0) self::failed();
            if (!$transactionAlreadyOpen && !$db->execute('COMMIT')) self::failed();
        } catch (Throwable $error) {
            if (!$transactionAlreadyOpen) {
                $db->execute('ROLLBACK');
                Product::flushPriceCache();
            }
            throw $error;
        }
        Product::flushPriceCache();
        $cart->getProducts(true);
    }

    /** Refresh before payment. At confirmation compare only, never reprice a paid checkout. */
    public static function validateCart(Cart $cart, $refresh)
    {
        $rows = self::cartRows($cart);
        foreach ($cart->getProducts() as $line) {
            $id = (int) ($line['id_customization'] ?? 0); $productId = (int) $line['id_product'];
            if (!isset($rows[$id])) {
                if (self::isNecklaceProduct($productId, $cart->id_shop)
                    && MlabFactoryHarnessCart::stored($cart, $productId, $id) === null) {
                    self::changed();
                }
                continue;
            }
            $config = self::configuration($productId, $cart->id_shop);
            if (!$config) self::changed();
            $data = self::metadata($rows[$id]);
            $selection = MlabNecklaceQuote::validateSelection($config, $data['selection'] + ['quantity' => (int) $line['cart_quantity']]);
            if ($selection['combinationId'] !== (int) $line['id_product_attribute']) self::changed();
            self::preview($cart, $productId, $data['selection'], $data['preview']['id'] ?? null);
            $catalog = array_map('get_object_vars', $config->charms);
            $price = MlabNecklacePricing::quote($catalog, $selection['charms'], 0);
            $storedPrice = Db::getInstance()->getValue('SELECT supplement_cents FROM `' . _DB_PREFIX_ . 'webserviceapi_necklace_price`
                WHERE id_customization = ' . $id . ' AND id_cart = ' . (int) $cart->id . ' AND id_shop = ' . (int) $cart->id_shop
                . ' AND id_product = ' . $productId . ' AND id_product_attribute = ' . (int) $line['id_product_attribute']);
            if ($storedPrice === false || (int) $storedPrice !== $price['supplementCents']) {
                if (!$refresh) self::changed();
                MlabNecklacePriceImpact::save($cart, $productId, $line['id_product_attribute'], $id, $catalog, $selection['charms']);
            }
        }
        if ($rows) {
            SpecificPrice::flushCache();
            Product::flushPriceCache();
            $cart->getProducts(true);
        }
        return !empty($rows);
    }

    /** DZ-258 calls this only after storing a private image generated for this owned cart. */
    public static function registerPreview(Cart $cart, $productId, array $input, $storageKey)
    {
        $config = self::configuration($productId, $cart->id_shop);
        if (!$config || !is_string($storageKey) || (strpos($storageKey, 'private/necklace-previews/') !== 0 && !preg_match('/^generated-images\/necklace_[a-f0-9]{48}\.png$/D', $storageKey)) || strpos($storageKey, '..') !== false) self::invalid();
        $selection = MlabNecklaceQuote::validateSelection($config, $input);
        unset($selection['quantity']);
        $id = bin2hex(random_bytes(16));
        if (!Db::getInstance()->insert('webserviceapi_necklace_preview', ['id' => $id, 'id_cart' => (int) $cart->id,
            'id_shop' => (int) $cart->id_shop, 'id_product' => (int) $productId,
            'selection_hash' => self::hash($selection), 'storage_key' => pSQL($storageKey)])) self::failed();
        return $id;
    }

    private static function preview(Cart $cart, $productId, array $selection, $id)
    {
        if ($id === null) return null;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) self::invalid();
        $row = Db::getInstance()->getRow('SELECT id, storage_key FROM `' . _DB_PREFIX_ . 'webserviceapi_necklace_preview`
            WHERE id = \'' . pSQL($id) . '\' AND id_cart = ' . (int) $cart->id . ' AND id_shop = ' . (int) $cart->id_shop
            . ' AND id_product = ' . (int) $productId . ' AND selection_hash = \'' . self::hash($selection) . '\'');
        if (!$row) self::invalid();
        return ['id' => $row['id'], 'storageKey' => $row['storage_key']];
    }

    private static function data($config, array $selection, $preview)
    {
        $counts = array_count_values($selection['charms']); $charms = [];
        foreach ($config->charms as $charm) if (isset($counts[$charm->id])) $charms[] = ['id' => $charm->id, 'label' => $charm->label, 'quantity' => $counts[$charm->id]];
        $shape = ''; $lettering = '';
        foreach ($config->tagShapes as $choice) if ($choice->id === $selection['tagShape']) $shape = $choice->label;
        foreach ($config->letteringTypes as $choice) if ($choice->id === $selection['letteringType']) $lettering = $choice->label;
        return ['selection' => $selection, 'details' => ['tagShape' => $shape, 'letteringType' => $lettering, 'charms' => $charms], 'preview' => $preview];
    }

    private static function notes(array $data)
    {
        $charms = array_map(function ($charm) { return $charm['label'] . ' × ' . $charm['quantity']; }, $data['details']['charms']);
        return 'Nome: ' . $data['selection']['name'] . "\nForma: " . $data['details']['tagShape']
            . "\nScritta: " . $data['details']['letteringType'] . "\nCiondoli: " . ($charms ? implode(', ', $charms) : 'nessuno');
    }

    public static function captureOrder(Order $order, Cart $cart)
    {
        $rows = self::cartRows($cart);
        if ($rows && (int) $order->id_cart !== (int) $cart->id) self::changed();
        foreach ($order->getProducts() as $line) {
            $id = (int) ($line['id_customization'] ?? 0);
            if (!isset($rows[$id])) continue;
            $row = $rows[$id];
            if ((int) $row['id_product'] !== (int) $line['product_id']) self::changed();
            if (isset($line['product_attribute_id']) && (int) $row['id_product_attribute'] !== (int) $line['product_attribute_id']) self::changed();
            // INSERT IGNORE preserves the first order snapshot on retries.
            if (!Db::getInstance()->insert('webserviceapi_necklace_order', ['id_order' => (int) $order->id,
                'id_customization' => $id, 'id_product' => (int) $line['product_id'],
                'configuration_json' => pSQL($row['configuration_json'], true), 'configuration_hash' => $row['configuration_hash']], false, true, Db::INSERT_IGNORE)) self::failed();
        }
    }

    public static function orderRows(Order $order)
    {
        $ids = array_filter(array_column($order->getProducts(), 'id_customization'));
        if (!$ids) return [];
        $rows = Db::getInstance()->executeS('SELECT n.* FROM `' . _DB_PREFIX_ . 'webserviceapi_necklace_order` n
            INNER JOIN `' . _DB_PREFIX_ . 'order_detail` d ON d.id_order = n.id_order AND d.id_customization = n.id_customization AND d.product_id = n.id_product
            WHERE n.id_order = ' . (int) $order->id);
        $result = [];
        foreach ($rows ?: [] as $row) if (isset($row['configuration_json'])) $result[(int) $row['id_customization']] = self::metadata($row);
        return $result;
    }

    public static function hash(array $data) { return hash('sha256', self::json($data)); }
    private static function json(array $data) { return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); }
    private static function changed() { throw new MlabFactoryApiException('Necklace configuration or price changed. Refresh checkout.', 409); }
    private static function invalid() { throw new MlabFactoryApiException('Invalid necklace cart configuration or preview.', 422); }
    private static function failed() { throw new MlabFactoryApiException('Unable to persist necklace configuration.', 500); }
}
