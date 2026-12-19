<?php
declare(strict_types=1);
const _PS_VERSION_ = '9.0';
class ModuleFrontController {}
class DbQuery {
    public function select($value) {}
    public function from($table, $alias) {}
    public function leftJoin($table, $alias, $condition) {}
    public function where($value) {}
    public function orderBy($value) {}
}
class Db {
    public static function getInstance() { return new self(); }
    public function executeS($query) { return [['id_order' => 42]]; }
    public function getValue($query) { return 'In lavorazione'; }
}
class Order {
    public $id = 42;
    public $id_carrier = 0;
    public $reference = 'ORD42';
    public $id_cart = 4, $id_lang = 1, $id_customer = 5, $id_currency = 1, $current_state = 1, $payment = '', $module = '', $date_add = '', $total_paid_tax_incl = 0, $total_paid_tax_excl = 0, $total_products_wt = 0, $total_products = 0, $total_shipping_tax_incl = 0, $total_shipping_tax_excl = 0, $total_discounts_tax_incl = 0, $total_discounts_tax_excl = 0, $id_address_delivery = 0, $id_address_invoice = 0;
    public function getProducts() { return []; }
    public function isVirtual() { return false; }
    public function __construct($id) { $this->id = $id; }
    public function getShippingNumber() { return 'SHIP42'; }
}
class Validate { public static function isLoadedObject($object) { return $object instanceof Order; } }
class Address { public function __construct($id) {} }
class Customer { public function __construct($id) {} }
class Currency { public $id = 1, $iso_code = 'EUR', $sign = '€'; public function __construct($id) {} }
class Module { public static function isEnabled($name) { return false; } }
const _DB_PREFIX_ = 'ps_';
require __DIR__ . '/../../resources/prestashop-modules/webserviceapi/controllers/front/order.php';
class HistoryOrderController extends webserviceapiorderModuleFrontController {
    public function history($customerId) { return $this->getOrderHistory($customerId, 0); }
}
