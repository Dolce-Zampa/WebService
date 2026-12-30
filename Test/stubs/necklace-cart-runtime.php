<?php
const _PS_VERSION_ = '9.2.0'; const _DB_PREFIX_ = 'ps_';
class PaymentModule { public $context; }
class ModuleFrontController { public $context; public $module; }
function pSQL($value, $html = false) { return addslashes($value); }
class Db {
    const REPLACE = 2; const INSERT_IGNORE = 3;
    private static $instance; public $pdo; public $failTable;
    public static function getInstance($slave = false) { return self::$instance ??= new self(); }
    public function __construct() {
        $this->pdo = new PDO('sqlite::memory:'); $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ([
            'cart (id_cart INTEGER PRIMARY KEY)', 'orders (id_order INTEGER PRIMARY KEY, id_cart INTEGER)',
            'cart_product (id_cart INTEGER, id_product INTEGER, id_product_attribute INTEGER, id_customization INTEGER, quantity INTEGER, PRIMARY KEY(id_cart,id_customization))',
            'customization (id_customization INTEGER PRIMARY KEY AUTOINCREMENT, id_cart INTEGER, id_product INTEGER, id_product_attribute INTEGER, id_address_delivery INTEGER)',
            'customized_data (id_customization INTEGER, `index` INTEGER, type INTEGER, value TEXT)',
            'customization_field (id_customization_field INTEGER, id_product INTEGER, type INTEGER)',
            'customization_field_lang (id_customization_field INTEGER, name TEXT)',
            'webserviceapi_configurator (id_product INTEGER, id_shop INTEGER, active INTEGER, json TEXT)',
            'product_attribute (id_product_attribute INTEGER, id_product INTEGER)',
            'product_attribute_shop (id_product_attribute INTEGER, id_shop INTEGER, price TEXT)',
            'webserviceapi_necklace_cart (id_customization INTEGER PRIMARY KEY, id_cart INTEGER, id_shop INTEGER, id_product INTEGER, id_product_attribute INTEGER, configuration_json TEXT, configuration_hash TEXT)',
            'webserviceapi_necklace_price (id_customization INTEGER PRIMARY KEY, id_cart INTEGER, id_shop INTEGER, id_product INTEGER, id_product_attribute INTEGER, supplement_cents INTEGER)',
            'webserviceapi_necklace_preview (id TEXT PRIMARY KEY, id_cart INTEGER, id_shop INTEGER, id_product INTEGER, selection_hash TEXT, storage_key TEXT)',
            'webserviceapi_necklace_order (id_order INTEGER, id_customization INTEGER, id_product INTEGER, configuration_json TEXT, configuration_hash TEXT, PRIMARY KEY(id_order,id_customization))',
            'order_detail (id_order INTEGER, id_customization INTEGER, product_id INTEGER, product_attribute_id INTEGER, product_quantity INTEGER, unit_price_tax_incl REAL, total_price_tax_incl REAL)',
            'stripe_checkout_snapshots (id TEXT PRIMARY KEY, verification_payload TEXT)'
        ] as $table) $this->pdo->exec('CREATE TABLE ps_' . $table);
        $this->pdo->exec('INSERT INTO ps_cart VALUES (20),(21)');
        $this->pdo->exec('INSERT INTO ps_customization_field VALUES (1,10,1)');
        $this->pdo->exec("INSERT INTO ps_customization_field_lang VALUES (1,'Configurazione prodotto')");
        for ($id = 101; $id <= 104; $id++) {
            $this->pdo->exec("INSERT INTO ps_product_attribute VALUES ($id,10)");
            $this->pdo->exec("INSERT INTO ps_product_attribute_shop VALUES ($id,1,'0.000000')");
        }
        $json = file_get_contents(__DIR__ . '/../../docs/examples/necklace-configurator.json');
        $this->pdo->prepare('INSERT INTO ps_webserviceapi_configurator VALUES (10,1,1,?)')->execute([$json]);
    }
    public function execute($sql) {
        if ($sql === 'START TRANSACTION') return $this->pdo->beginTransaction();
        if ($sql === 'COMMIT') return $this->pdo->commit();
        if ($sql === 'ROLLBACK') return !$this->pdo->inTransaction() || $this->pdo->rollBack();
        return $this->pdo->exec($sql) !== false;
    }
    public function executeS($sql) { return $this->pdo->query(str_replace(' FOR UPDATE', '', $sql))->fetchAll(PDO::FETCH_ASSOC); }
    public function getRow($sql) { return $this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC); }
    public function getValue($sql) {
        if (str_ends_with($sql, ' FOR UPDATE')) throw new LogicException('PrestaShop appends LIMIT 1 to getValue() queries.');
        return $this->pdo->query($sql)->fetchColumn();
    }
    public function insert($table, $values, $nulls = false, $cache = true, $type = null) {
        if ($table === $this->failTable) return false;
        $sql = ($type === self::REPLACE ? 'INSERT OR REPLACE' : ($type === self::INSERT_IGNORE ? 'INSERT OR IGNORE' : 'INSERT'))
            . ' INTO ps_' . $table . ' (`' . implode('`,`', array_keys($values)) . '`) VALUES (' . implode(',', array_fill(0, count($values), '?')) . ')';
        return $this->pdo->prepare($sql)->execute(array_map(fn ($v) => is_string($v) ? stripslashes($v) : $v, array_values($values)));
    }
    public function update($table, $values, $where) {
        return $this->pdo->prepare('UPDATE ps_' . $table . ' SET ' . implode(',', array_map(fn ($k) => '`' . $k . '`=?', array_keys($values))) . ' WHERE ' . $where)->execute(array_values($values));
    }
    public function delete($table, $where) { return $this->pdo->exec('DELETE FROM ps_' . $table . ' WHERE ' . $where) !== false; }
    public function Insert_ID() { return $this->pdo->lastInsertId(); }
}
class Product {
    const CUSTOMIZE_TEXTFIELD = 1;
    public $id; public $customizable = 1; public static $base = 25.0;
    public function __construct($id, ...$args) { $this->id = $id; }
    public static function flushPriceCache() {}
}
class SpecificPrice { public static function flushCache() {} }
class Validate { public static function isLoadedObject($object) { return !empty($object->id); } }
class Currency {
    public $iso_code = 'EUR'; public function __construct(public $id) {}
    public static function getIdByIsoCode($code) { return 1; }
}
class Tools { public static function convertPriceFull($amount, $from, $to) { return $amount; } }
class Cart {
    const BOTH = 3;
    public $id; public $id_shop = 1; public $id_customer = 9; public $id_guest = 0; public $id_address_delivery = 1; public $id_currency = 1;
    public static $owners = []; public $secure_key = 'native-secure-key'; public $failUpdate = false;
    public function __construct($id = 20) { $this->id = $id; if (isset(self::$owners[$id])) $this->id_customer = self::$owners[$id]; }
    public function addTextFieldToProduct($product, $field, $type, $notes, $return) {
        $db = Db::getInstance(); $db->insert('customization', ['id_cart' => $this->id, 'id_product' => $product, 'id_product_attribute' => 0, 'id_address_delivery' => 1]);
        $id = (int) $db->Insert_ID();
        $db->insert('customized_data', ['id_customization' => $id, 'index' => $field, 'type' => $type, 'value' => $notes]); return $id;
    }
    public function getProducts($refresh = false) {
        $rows = Db::getInstance()->executeS('SELECT * FROM ps_cart_product WHERE id_cart = ' . $this->id);
        foreach ($rows as &$row) {
            $price = Product::$base;
            $params = $row + ['id_shop' => $this->id_shop, 'id_currency' => 1, 'use_tax' => true, 'only_reduc' => false];
            $params['price'] = &$price;
            MlabNecklacePriceImpact::apply($params);
            $row['cart_quantity'] = $row['quantity']; $row['price_wt'] = $price; $row['total_wt'] = $price * $row['quantity'];
        }
        return $rows;
    }
    public function updateQty($quantity, $product, $combination, $customization, $op, ...$args) {
        if ($this->failUpdate) return 0;
        $db = Db::getInstance(); $old = (int) $db->getValue('SELECT quantity FROM ps_cart_product WHERE id_cart=' . $this->id . ' AND id_customization=' . $customization);
        $db->insert('cart_product', ['id_cart' => $this->id, 'id_product' => $product, 'id_product_attribute' => $combination,
            'id_customization' => $customization, 'quantity' => $op === 'down' ? $old - $quantity : $old + $quantity], false, true, Db::REPLACE);
        return 1;
    }
    public function getOrderTotal(...$args) { return array_sum(array_column($this->getProducts(), 'total_wt')); }
    public function deleteProduct($product, $combination, $customization) {
        $db = Db::getInstance(); $db->delete('cart_product', 'id_cart=' . $this->id . ' AND id_customization=' . $customization);
        $db->delete('customization', 'id_cart=' . $this->id . ' AND id_customization=' . $customization); return true;
    }
}
class Order {
    public function __construct(public $id = 501, public $id_cart = 20) {}
    public static function getIdByCartId($id) { return Db::getInstance()->getValue('SELECT id_order FROM ps_orders WHERE id_cart=' . (int) $id); }
    public function getProducts() { return Db::getInstance()->executeS('SELECT * FROM ps_order_detail WHERE id_order=' . $this->id); }
}
require __DIR__ . '/../../resources/prestashop-modules/webserviceapi/classes/MlabNecklaceCart.php';
