<?php
if (!defined('_PS_VERSION_')) define('_PS_VERSION_', '9.2.0');
const _DB_PREFIX_ = 'ps_';
class Shop {
    const CONTEXT_SHOP = 1;
    const CONTEXT_ALL = 4;
    public static $scope = self::CONTEXT_SHOP;
    public static function getContext() { return self::$scope; }
}
class PaymentModule { public $context; }
class ModuleFrontController { public $context; public $module; }
class PrestaShopException extends Exception {}
class Product {
    public $id_category_default = 1;
    public $id;
    public $name = 'Collana';
    public function __construct($id, ...$args) { $this->id = $id; }
    public static function getProductCategories($id) { return [1]; }
}
class Tools {
    public static $values = [];
    public static function getIsset($key) { return isset(self::$values[$key]); }
    public static function getValue($key, $default = null) { return self::$values[$key] ?? $default; }
}
class Configuration { public static function get($key) { return false; } }
function pSQL($value, $html = false) { return addslashes($value); }
class Db {
    public static $saved = [];
    private static $combinationDatabase;
    public static function getInstance() { return new self(); }
    public function executeS($sql) {
        if (self::$combinationDatabase === null) {
            $database = new PDO('sqlite::memory:');
            $database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $database->exec('CREATE TABLE ps_product_lang (id_product INTEGER, id_shop INTEGER, id_lang INTEGER, link_rewrite TEXT)');
            $database->exec("INSERT INTO ps_product_lang VALUES (10, 1, 1, 'collana'), (11, 2, 1, 'collana'), (12, 1, 2, 'collana')");
            $database->exec('CREATE TABLE ps_product_attribute (id_product_attribute INTEGER PRIMARY KEY, id_product INTEGER)');
            $database->exec('CREATE TABLE ps_product_attribute_shop (id_product_attribute INTEGER, id_shop INTEGER, price TEXT)');
            foreach ([[101, 10, [1, 2], '0.000000'], [201, 11, [1], '0.000000'], [301, 99, [1], '0.000000'],
                [401, 10, [9], '0.000000'], [501, 10, [1], '4.000000']] as [$start, $product, $shops, $price]) {
                for ($id = $start; $id < $start + 4; ++$id) {
                    $database->exec("INSERT INTO ps_product_attribute VALUES ($id, $product)");
                    foreach ($shops as $shop) $database->exec("INSERT INTO ps_product_attribute_shop VALUES ($id, $shop, '$price')");
                }
            }
            self::$combinationDatabase = $database;
        }
        return self::$combinationDatabase->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }
    public function getValue($sql) {
        $rows = $this->executeS($sql);
        return $rows[0]['id_product'] ?? false;
    }
    public function execute($sql) {
        preg_match("/VALUES \\((\\d+), (\\d+), (\\d+), '(.*)'\\)/s", $sql, $m);
        if (!$m) throw new RuntimeException('Unexpected SQL');
        self::$saved[$m[1] . ':' . $m[2]] = ['active' => (int) $m[3], 'json' => stripslashes($m[4])];
        return true;
    }
    public function getRow($sql) {
        preg_match('/id_product = (\d+) AND id_shop = (\d+)/', $sql, $m);
        return self::$saved[$m[1] . ':' . $m[2]] ?? false;
    }
}
require __DIR__ . '/../../resources/prestashop-modules/webserviceapi/webserviceapi.php';
class NecklaceConfiguratorModuleStub extends webserviceapi {
    public $invalidations = [];
    public function __construct() { $this->context = (object) ['shop' => (object) ['id' => 1], 'employee' => (object) ['id' => 1]]; }
    protected function clearCacheWebhook(Product $product, ?array $previousCategories = null) {
        $this->invalidations[] = [$product->id, $this->context->shop->id];
        return true;
    }
}
