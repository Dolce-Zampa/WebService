<?php
const _PS_VERSION_ = '9.2.0';
const _DB_PREFIX_ = 'ps_';
class PaymentModule { public $context; }
class ModuleFrontController { public $context; public $module; }
class Customer { public $id = 0; }
class Cart { public $id = 0; }
class Country { public function __construct(public $id, $lang = null) {} }
class Currency {
    public function __construct(public $id) {}
    public static function getIdByIsoCode($iso) { return 1; }
}
class Context {
    public $shop; public $language; public $customer; public $currency; public $cart; public $country;
    public function __construct() {
        $this->shop = (object) ['id' => 1]; $this->language = (object) ['id' => 1];
        $this->customer = (object) ['id' => 99]; $this->cart = (object) ['id' => 99];
        $this->currency = new Currency(2); $this->country = new Country(2);
    }
    public function getComputingPrecision() { return 6; }
}
class Validate { public static function isLoadedObject($value) { return $value && $value->id > 0; } }
class Configuration {
    public static $roundType = 2;
    public static function get($key) { return $key === 'PS_ROUND_TYPE' ? self::$roundType : 1; }
}
class Order { const ROUND_ITEM = 1; const ROUND_LINE = 2; const ROUND_TOTAL = 3; }
class Tools {
    public static $values = [];
    public static function getValue($key, $default = null) { return self::$values[$key] ?? $default; }
    public static function ps_round($value, $precision) { return round($value, $precision, PHP_ROUND_HALF_UP); }
}
class Product {
    public $id; public $active; public $available_for_order;
    public static $enabled = true;
    public static $base = 25.0;
    public static $calls = [];
    public static $throw = false;
    public function __construct($id, $full = false, $lang = null, $shop = null) {
        $this->id = $id === 10 ? $id : 0;
        $this->active = self::$enabled; $this->available_for_order = true;
    }
    public static function flushPriceCache() {}
    public static function getPriceStatic($productId, $tax, $combinationId, $precision, $divisor, $onlyReduction, $useReduction,
        $quantity, $forceTax, $customerId, $cartId, $addressId, &$specificPrice, $ecotax, $groupReduction, $context, $customerPrice, $customizationId) {
        self::$calls[] = [$productId, $tax, $combinationId, $quantity, $context->customer->id, $context->cart->id,
            $context->currency->id, $context->country->id, $useReduction, $customerId, $cartId, $customerPrice, $customizationId];
        if (self::$throw) throw new RuntimeException('Upstream error');
        return $quantity >= 3 && self::$base === 25.0 ? 20.0 : self::$base;
    }
}
class Db {
    private static $database;
    public static function getInstance() { return new self(); }
    public static function connection() {
        if (!self::$database) {
            self::$database = new PDO('sqlite::memory:');
            self::$database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            self::$database->exec('CREATE TABLE ps_webserviceapi_configurator (id_product INTEGER, id_shop INTEGER, active INTEGER, json TEXT)');
            self::$database->exec('CREATE TABLE ps_product_attribute (id_product_attribute INTEGER, id_product INTEGER)');
            self::$database->exec('CREATE TABLE ps_product_attribute_shop (id_product_attribute INTEGER, id_shop INTEGER, price TEXT)');
            for ($id = 101; $id <= 104; $id++) {
                self::$database->exec("INSERT INTO ps_product_attribute VALUES ($id, 10)");
                self::$database->exec("INSERT INTO ps_product_attribute_shop VALUES ($id, 1, '0.000000')");
            }
        }
        return self::$database;
    }
    public function getRow($sql) { return self::connection()->query($sql)->fetch(PDO::FETCH_ASSOC); }
    public function executeS($sql) { return self::connection()->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
}
require __DIR__ . '/../../resources/prestashop-modules/webserviceapi/webserviceapi.php';
class NecklaceQuoteModuleStub extends webserviceapi {
    public function __construct($context) { $this->context = $context; }
}
