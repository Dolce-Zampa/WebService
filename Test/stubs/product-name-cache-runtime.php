<?php
const _PS_VERSION_ = '9.2.0';
class PaymentModule { public $context; }
class Product {
    public static $names;
    public $id; public $name; public $id_category_default = 1;
    public function __construct($id) { $this->id = $id; $this->name = self::$names; }
    public static function getProductCategories($id) { return [1]; }
}
class Configuration {
    public static function get($key) {
        return ['MLABFACTORYAPI_PRODUCT_SAVED_WEBHOOK_ENABLED' => true,
            'MLABFACTORYAPI_WEBSERVICE_URL' => 'unsupported-scheme://no-network',
            'MLABFACTORYAPI_WEBHOOK_SECRET' => 'test-only', 'PS_LANG_DEFAULT' => 1][$key] ?? false;
    }
}
class PrestaShopLogger {
    public static $messages = [];
    public static function addLog($message, ...$args) { self::$messages[] = $message; }
}
require __DIR__ . '/../../resources/prestashop-modules/webserviceapi/webserviceapi.php';
class ProductNameCacheModule extends webserviceapi {
    public function __construct() {
        $this->context = (object) ['link' => new class {
            public function getProductLink($product) { return '/collana.html'; }
        }];
    }
}
