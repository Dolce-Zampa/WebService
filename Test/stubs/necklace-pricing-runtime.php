<?php
// Isolated doubles for the native module boundary, not a full PrestaShop checkout.
define('_PS_VERSION_', '9.2.0');
define('_DB_PREFIX_', 'ps_');
class PaymentModule {}
class Cart { public $id = 20; public $id_shop = 1; }
class Product {
    public static $flushes = 0;
    public static function flushPriceCache() { ++self::$flushes; }
    public static function getIdTaxRulesGroupByIdProduct($id, $context) { return 1; }
}
class Currency {
    public function __construct(public $id) {}
    public static function getIdByIsoCode($code) { return 1; }
}
class Tools {
    public static function convertPriceFull($price, $from, $to) { return $price * ($to->id === 2 ? 2 : 1); }
}
class TaxManagerFactory {
    public static function getManager($address, $group) {
        return new class {
            public function getTaxCalculator() { return new class { public function removeTaxes($price) { return $price / 1.2; } }; }
        };
    }
}
class Db {
    const REPLACE = 2;
    private static $instance;
    public $rows = [];
    public static function getInstance() { return self::$instance ??= new self(); }
    public function getValue($sql) { return preg_match('/id_customization = (101|102) AND id_cart = 20\s+AND id_product = 10 AND id_product_attribute = 4/', $sql) ? 1 : false; }
    public function insert($table, $row, ...$args) { $this->rows[$row['id_customization']] = $row; return true; }
    public function getRow($sql) {
        preg_match('/n.id_customization = (\d+)/', $sql, $m);
        $row = $this->rows[(int) ($m[1] ?? 0)] ?? null;
        if (!$row) return false;
        foreach (['id_customization', 'id_shop', 'id_cart', 'id_product', 'id_product_attribute'] as $field) {
            preg_match('/n\.' . $field . ' = (\d+)/', $sql, $m);
            if ((int) ($m[1] ?? 0) !== $row[$field]) return false;
        }
        return $row;
    }
}
require_once __DIR__ . '/../../resources/prestashop-modules/webserviceapi/classes/MlabFactoryApiException.php';
require_once __DIR__ . '/../../resources/prestashop-modules/webserviceapi/classes/MlabNecklacePriceImpact.php';
