<?php
require_once __DIR__ . '/MlabFactoryHarnessQuote.php';
require_once __DIR__ . '/MlabFactoryCartNotes.php';

/** Immutable, server-owned prices attached to native customization identities. */
final class MlabFactoryHarnessCart
{
    const SCHEMA_READY = 'MLAB_HARNESS_SCHEMA_READY';

    public static function install()
    {
        $db = Db::getInstance();
        return $db->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'webserviceapi_harness_cart` (
            id_customization INT UNSIGNED NOT NULL PRIMARY KEY, id_cart INT UNSIGNED NOT NULL,
            id_shop INT UNSIGNED NOT NULL, id_product INT UNSIGNED NOT NULL, id_product_attribute INT UNSIGNED NOT NULL,
            snapshot_json LONGTEXT NOT NULL, snapshot_hash CHAR(64) NOT NULL,
            KEY cart_shop (id_cart, id_shop)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4')
            && $db->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'webserviceapi_harness_order` (
            id_order INT UNSIGNED NOT NULL, id_customization INT UNSIGNED NOT NULL, id_product INT UNSIGNED NOT NULL,
            snapshot_json LONGTEXT NOT NULL, snapshot_hash CHAR(64) NOT NULL,
            PRIMARY KEY (id_order, id_customization)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4');
    }

    private static function schemaReady()
    {
        return class_exists('Configuration') && defined('_PS_VERSION_') && version_compare(_PS_VERSION_, '9.0.0', '>=')
            && (int) Configuration::get(self::SCHEMA_READY) === 1;
    }

    public static function available()
    {
        return self::schemaReady() && (bool) Configuration::get('PS_CUSTOMIZATION_FEATURE_ACTIVE');
    }

    public static function assertRuntime(Cart $cart)
    {
        if (self::hasRows($cart) && !self::available()) MlabFactoryHarnessQuote::pricingUnavailable();
    }

    public static function stored(Cart $cart, $productId, $customizationId)
    {
        if ((int) $customizationId <= 0 || !self::schemaReady()) return null;
        $row = Db::getInstance()->getRow('SELECT h.* FROM `' . _DB_PREFIX_ . 'webserviceapi_harness_cart` h
            INNER JOIN `' . _DB_PREFIX_ . 'customization` c ON c.id_customization = h.id_customization
            AND c.id_cart = h.id_cart AND c.id_product = h.id_product AND c.id_product_attribute = h.id_product_attribute
            WHERE h.id_customization = ' . (int) $customizationId . ' AND h.id_cart = ' . (int) $cart->id
            . ' AND h.id_shop = ' . (int) $cart->id_shop . ' AND h.id_product = ' . (int) $productId);
        if (!$row) return null;
        $data = json_decode($row['snapshot_json'], true);
        if (!is_array($data) || !hash_equals((string) $row['snapshot_hash'], self::hash($data))) self::changed();
        $data['configurationHash'] = (string) $row['snapshot_hash'];
        return $data;
    }

    public static function snapshot(array $quote)
    {
        $result = [];
        foreach (['productId', 'color', 'measurements', 'unit', 'totalCm', 'band', 'biothaneWidthMm', 'amountEurCents', 'currency', 'notes'] as $key) {
            if (!array_key_exists($key, $quote)) self::changed();
            $result[$key] = $quote[$key];
        }
        if (!is_int($result['amountEurCents']) || $result['amountEurCents'] <= 0 || $result['currency'] !== 'EUR') self::changed();
        return $result;
    }

    public static function hash(array $snapshot)
    {
        return hash('sha256', json_encode(self::snapshot($snapshot), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function isHarness($module, $shopId, $productId)
    {
        return MlabFactoryHarnessQuote::isHarness($module->getProductConfigurator((int) $productId, (int) $shopId));
    }

    public static function hasRows(Cart $cart)
    {
        if (!self::schemaReady()) return false;
        return (bool) Db::getInstance()->getValue('SELECT h.id_customization FROM `' . _DB_PREFIX_ . 'webserviceapi_harness_cart` h
            INNER JOIN `' . _DB_PREFIX_ . 'cart_product` cp ON cp.id_cart=h.id_cart AND cp.id_product=h.id_product
            AND cp.id_product_attribute=h.id_product_attribute AND cp.id_customization=h.id_customization
            WHERE h.id_cart=' . (int) $cart->id . ' AND h.id_shop=' . (int) $cart->id_shop);
    }

    /** Validate every addition before any cart/address/guest or replace operation. */
    public static function preflight($module, $shopId, array $payload)
    {
        $cart = !empty($payload['id_cart']) ? new Cart((int) $payload['id_cart']) : null;
        $involved = $cart && self::hasRows($cart);
        $increase = false;
        foreach ($payload['products'] as $line) {
            if (!is_array($line)) continue;
            $stored = $cart ? self::stored($cart, (int) ($line['id_product'] ?? 0), (int) ($line['id_customization'] ?? 0)) : null;
            $active = self::isHarness($module, $shopId, (int) ($line['id_product'] ?? 0));
            if (!$stored && !$active && !array_key_exists('harness', $line)) continue;
            $involved = true;
            $quantity = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            $op = $line['op'] ?? 'up';
            if ($quantity === false || !in_array($op, ['up', 'down'], true)) self::changed();
            if ($quantity === 0 || $op === 'down') continue;
            $increase = true;
            if (!$stored && ((int) ($line['id_customization'] ?? 0) > 0 || !isset($line['harness']) || !is_array($line['harness']))) self::changed();
            if (!self::available()) MlabFactoryHarnessQuote::pricingUnavailable();
            if ((int) ($line['id_product_attribute'] ?? 0) !== 0 || !empty($line['customizations'])) self::changed();
            self::assertProduct((int) $line['id_product'], $shopId);
            if ($stored) {
                if (array_key_exists('harness', $line)) {
                    if (!is_array($line['harness'])) self::changed();
                    $verified = (new MlabFactoryHarnessQuote($module, $shopId))->verify((int) $line['id_product'], $line['harness']);
                    if (!hash_equals(self::hash($stored), self::hash($verified))) self::changed();
                }
            } else {
                if ((int) ($line['id_customization'] ?? 0) > 0 || !isset($line['harness']) || !is_array($line['harness'])) self::changed();
                (new MlabFactoryHarnessQuote($module, $shopId))->verify((int) $line['id_product'], $line['harness']);
            }
        }
        if ($involved && $cart && (int) $cart->id > 0) {
            if ((int) $cart->id_shop !== (int) $shopId
                || ((int) ($payload['id_customer'] ?? 0) <= 0 && (int) ($payload['id_guest'] ?? 0) <= 0)) self::changed();
        }
        if ($involved && ($increase || !empty($payload['id_currency']))) {
            $currencyId = (int) ($payload['id_currency'] ?? ($cart ? $cart->id_currency : Configuration::get('PS_CURRENCY_DEFAULT')));
            self::assertCurrency($currencyId);
        }
        return $involved;
    }

    public static function applies($module, Cart $cart, array $line)
    {
        return array_key_exists('harness', $line) || self::stored($cart, (int) $line['id_product'], (int) ($line['id_customization'] ?? 0)) !== null
            || self::isHarness($module, $cart->id_shop, $line['id_product']);
    }

    /** Caller holds a database transaction and cart row lock. */
    public static function mutate($module, Cart $cart, array $line)
    {
        $productId = (int) $line['id_product'];
        $combinationId = (int) ($line['id_product_attribute'] ?? 0);
        $id = (int) ($line['id_customization'] ?? 0);
        $quantity = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $op = $line['op'] ?? 'up';
        if ($quantity === false || !in_array($op, ['up', 'down'], true)) self::changed();
        if ($id > 0) MlabFactoryCartNotes::assertOwned($cart, $productId, $combinationId, $id);
        if ($quantity === 0 || $op === 'down') {
            if ($cart->updateQty($quantity, $productId, $combinationId, $id ?: null, $op, (int) $cart->id_address_delivery) <= 0) self::changed();
            Product::flushPriceCache();
            return;
        }
        self::assertCurrency($cart->id_currency);
        if (!self::available() || $combinationId !== 0 || !empty($line['customizations'])) self::changed();
        self::assertProduct($productId, $cart->id_shop);
        $stored = self::stored($cart, $productId, $id);
        if ($id > 0 && !$stored) self::changed();
        if ($stored) {
            if (array_key_exists('harness', $line)) {
                if (!is_array($line['harness'])) self::changed();
                $quote = (new MlabFactoryHarnessQuote($module, $cart->id_shop))->verify($productId, $line['harness']);
                if (!hash_equals(self::hash($stored), self::hash($quote))) self::changed();
            }
        } else {
            if (!isset($line['harness']) || !is_array($line['harness'])) self::changed();
            $stored = self::snapshot((new MlabFactoryHarnessQuote($module, $cart->id_shop))->verify($productId, $line['harness']));
            $id = MlabFactoryCartNotes::save($cart, $productId, 0, $stored['notes']);
            $json = json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!Db::getInstance()->insert('webserviceapi_harness_cart', [
                'id_customization' => $id, 'id_cart' => (int) $cart->id, 'id_shop' => (int) $cart->id_shop,
                'id_product' => $productId, 'id_product_attribute' => 0,
                'snapshot_json' => pSQL($json, true), 'snapshot_hash' => self::hash($stored),
            ])) self::changed();
        }
        Product::flushPriceCache();
        if ($cart->updateQty($quantity, $productId, 0, $id, $op, (int) $cart->id_address_delivery, null, true, true) <= 0) self::changed();
        Product::flushPriceCache();
        self::validateCart($module, $cart);
    }

    public static function applyPrice(array $params)
    {
        if (empty($params['id_cart']) || empty($params['id_customization']) || !self::available()) return;
        $cart = new Cart((int) $params['id_cart']);
        if ((int) $cart->id_shop !== (int) $params['id_shop'] || (int) ($params['id_product_attribute'] ?? 0) !== 0) return;
        $stored = self::stored($cart, (int) $params['id_product'], (int) $params['id_customization']);
        if (!$stored) return;
        self::assertCurrency($params['id_currency']);
        $price = $stored['amountEurCents'] / 100;
        if (!empty($params['use_tax'])) {
            $taxManager = TaxManagerFactory::getManager($params['address'], Product::getIdTaxRulesGroupByIdProduct((int) $params['id_product'], $params['context']));
            $price = $taxManager->getTaxCalculator()->addTaxes($price);
        }
        // PrestaShop invokes this after product/group reductions and before rounding.
        $params['specific_price_reduction'] = 0;
        $params['price'] = $price;
    }

    /** Validate immutable snapshot and actual native net price, never reprice. */
    public static function validateCart($module, Cart $cart)
    {
        self::assertRuntime($cart);
        $found = false;
        foreach ($cart->getProducts(true) as $line) {
            $snapshot = self::stored($cart, (int) $line['id_product'], (int) ($line['id_customization'] ?? 0));
            if (!$snapshot) {
                if (self::isHarness($module, $cart->id_shop, $line['id_product'])) self::changed();
                continue;
            }
            $found = true;
            self::assertProduct((int) $line['id_product'], $cart->id_shop);
            self::assertCurrency($cart->id_currency);
            if ((int) ($line['id_product_attribute'] ?? 0) !== 0
                || !is_numeric($line['price'] ?? null)
                || abs((float) $line['price'] - $snapshot['amountEurCents'] / 100) > 0.000001
                || MlabFactoryCartNotes::get($cart, $line['id_product'], $line['id_customization']) !== $snapshot['notes']) self::changed();
        }
        return $found;
    }

    public static function copyOrder($order)
    {
        if (!self::schemaReady()) return;
        $sql = 'INSERT IGNORE INTO `' . _DB_PREFIX_ . 'webserviceapi_harness_order` (id_order,id_customization,id_product,snapshot_json,snapshot_hash)
            SELECT od.id_order,h.id_customization,h.id_product,h.snapshot_json,h.snapshot_hash
            FROM `' . _DB_PREFIX_ . 'order_detail` od
            INNER JOIN `' . _DB_PREFIX_ . 'webserviceapi_harness_cart` h ON h.id_customization=od.id_customization
            AND h.id_product=od.product_id AND h.id_product_attribute=od.product_attribute_id
            INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.id_order=od.id_order AND o.id_cart=h.id_cart AND o.id_shop=h.id_shop
            WHERE od.id_order=' . (int) $order->id;
        if (!Db::getInstance()->execute($sql)) self::changed();
    }

    private static function assertProduct($productId, $shopId)
    {
        $product = new Product((int) $productId, false, null, (int) $shopId);
        if (!Validate::isLoadedObject($product) || !$product->active || !$product->available_for_order
            || (int) $product->hasAttributes() > 0) self::changed();
    }

    private static function assertCurrency($currencyId)
    {
        if (strtoupper((string) (new Currency((int) $currencyId))->iso_code) !== 'EUR') {
            throw new MlabFactoryApiException('Harness prices require an EUR cart.', 409, ['code' => 'harness_currency_unavailable']);
        }
    }

    public static function changed()
    {
        throw new MlabFactoryApiException('The harness configuration or price is no longer valid.', 409, ['code' => 'harness_quote_invalid']);
    }
}
