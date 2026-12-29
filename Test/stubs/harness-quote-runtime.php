<?php
define('_PS_VERSION_', '9.2.0');
define('_COOKIE_KEY_', 'harness-controller-test-key');

class Configuration
{
    public static $ready = true;
    public static function get($key) {
        return $key === 'PS_CUSTOMIZATION_FEATURE_ACTIVE' || ($key === 'MLAB_HARNESS_SCHEMA_READY' && self::$ready);
    }
}

// Minimal verified Product API: hasAttributes() is present in PS 1.7.0.0 and 8.2.x.
// https://github.com/PrestaShop/PrestaShop/blob/1.7.0.0/classes/Product.php#L2093
// Deliberately no __call() or hasCombinations(): unsupported methods must fail.
class ModuleFrontController { public $context; public $module; }
class Product
{
    public static $attributeCount = 0;
    public static $constructorArguments;
    public $active = true;
    public $available_for_order = true;
    public function __construct($id_product = null, $full = false, $id_lang = null, $id_shop = null)
    {
        self::$constructorArguments = func_get_args();
    }
    public function hasAttributes() { return self::$attributeCount; }
}
class Tools { public static function getValue($key, $default = false) { return $key === 'id_product' ? '42' : $default; } }
class Validate { public static function isLoadedObject($object) { return true; } }
