<?php
// Isolated native persistence fixture; PDO backs the actual helper's SQL.
define('_PS_VERSION_', '9.2.0');
define('_DB_PREFIX_', 'ps_');
define('_COOKIE_KEY_', 'harness-test-only-server-key');
function pSQL($value, $html = false) { return str_replace("'", "''", (string) $value); }
class Configuration {
    public static $ready = 1;
    public static $customizationActive = 1;
    public static $defaultCurrency = 1;
    public static function get($key) { return $key === 'MLAB_HARNESS_SCHEMA_READY' ? self::$ready : ($key === 'PS_CUSTOMIZATION_FEATURE_ACTIVE' ? self::$customizationActive : ($key === 'PS_CURRENCY_DEFAULT' ? self::$defaultCurrency : 1)); }
}
class Db {
    public static $instance;
    public $pdo;
    public static function getInstance() { return self::$instance ?? (self::$instance = new self()); }
    public function __construct() {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ([
            'CREATE TABLE ps_cart (id_cart INTEGER PRIMARY KEY,id_shop INTEGER,id_currency INTEGER,id_guest INTEGER)',
            'CREATE TABLE ps_cart_product (id_cart INTEGER,id_product INTEGER,id_product_attribute INTEGER,id_customization INTEGER,quantity INTEGER,PRIMARY KEY(id_cart,id_product,id_product_attribute,id_customization))',
            'CREATE TABLE ps_customization (id_customization INTEGER PRIMARY KEY AUTOINCREMENT,id_cart INTEGER,id_product INTEGER,id_product_attribute INTEGER,id_address_delivery INTEGER)',
            'CREATE TABLE ps_customized_data (id_customization INTEGER,type INTEGER,"index" INTEGER,value TEXT)',
            'CREATE TABLE ps_customization_field (id_customization_field INTEGER PRIMARY KEY,id_product INTEGER,type INTEGER)',
            'CREATE TABLE ps_customization_field_lang (id_customization_field INTEGER,id_lang INTEGER,id_shop INTEGER,name TEXT)',
            'CREATE TABLE ps_webserviceapi_configurator (id_product INTEGER,id_shop INTEGER,active INTEGER,json TEXT,PRIMARY KEY(id_product,id_shop))',
            'CREATE TABLE ps_webserviceapi_necklace_cart (id_customization INTEGER PRIMARY KEY,id_cart INTEGER,id_shop INTEGER,id_product INTEGER,id_product_attribute INTEGER,configuration_json TEXT,configuration_hash TEXT)',
            'CREATE TABLE ps_webserviceapi_harness_cart (id_customization INTEGER PRIMARY KEY,id_cart INTEGER,id_shop INTEGER,id_product INTEGER,id_product_attribute INTEGER,snapshot_json TEXT,snapshot_hash TEXT)',
            'CREATE TABLE ps_webserviceapi_harness_order (id_order INTEGER,id_customization INTEGER,id_product INTEGER,snapshot_json TEXT,snapshot_hash TEXT,PRIMARY KEY(id_order,id_customization))',
            'CREATE TABLE ps_order_detail (id_order INTEGER,id_customization INTEGER,product_id INTEGER,product_attribute_id INTEGER)',
            'CREATE TABLE ps_orders (id_order INTEGER,id_cart INTEGER,id_shop INTEGER)',
            'INSERT INTO ps_cart VALUES(33,3,1,7),(34,3,1,8)',
            'INSERT INTO ps_customization_field VALUES(11,42,1)',
            "INSERT INTO ps_customization_field_lang VALUES(11,1,3,'Configurazione prodotto')",
        ] as $sql) $this->pdo->exec($sql);
    }
    private function sql($sql) { return str_replace(['START TRANSACTION',' FOR UPDATE','INSERT IGNORE'], ['BEGIN TRANSACTION','','INSERT OR IGNORE'], $sql); }
    public function execute($sql) { return $this->pdo->exec($this->sql($sql)) !== false; }
    public function getRow($sql) { return $this->pdo->query($this->sql($sql))->fetch(PDO::FETCH_ASSOC); }
    public function getValue($sql) {
        if (str_ends_with($sql, ' FOR UPDATE')) throw new LogicException('PrestaShop appends LIMIT 1 to getValue() queries.');
        return $this->pdo->query($this->sql($sql))->fetchColumn();
    }
    public function executeS($sql) { return $this->pdo->query($this->sql($sql))->fetchAll(PDO::FETCH_ASSOC); }
    public function insert($table, array $data) {
        $data = array_map(fn ($value) => is_string($value) ? str_replace("''", "'", $value) : $value, $data);
        $keys = implode(',', array_map(fn ($key) => '"' . $key . '"', array_keys($data)));
        return $this->pdo->prepare('INSERT INTO ps_' . $table . ' (' . $keys . ') VALUES(' . implode(',', array_fill(0,count($data),'?')) . ')')->execute(array_values($data));
    }
    public function update($table, array $data, $where) {
        $sets = implode(',', array_map(fn ($key) => '"' . $key . '"=?', array_keys($data)));
        return $this->pdo->prepare('UPDATE ps_' . $table . ' SET ' . $sets . ' WHERE ' . $where)->execute(array_values($data));
    }
}
class Product {
    const CUSTOMIZE_TEXTFIELD = 1;
    public static $attributes = 0;
    public $id; public $active = true; public $available_for_order = true; public $customizable = 1;
    public function __construct($id_product = null, $full = false, $id_lang = null, $id_shop = null) { $this->id = $id_product; }
    public function hasAttributes() { return self::$attributes; }
    public static function flushPriceCache() {}
    public static function getIdTaxRulesGroupByIdProduct($id_product, $context = null) { return 1; }
}
class Cart {
    public $id; public $id_shop = 3; public $id_currency = 1; public $id_guest = 7; public $id_customer=0; public $id_address_delivery=1; public $id_address_invoice=1; public $id_lang=1; public $id_shop_group=1; public $secure_key="test";
    public static $failUpdate = false;
    public static $stopAfterMetadataUpdate = false;
    public static $metadataCurrency;
    public static $failDelete = false;
    public function __construct($id = null) {
        $this->id = $id;
        if ($id) foreach (Db::getInstance()->getRow('SELECT * FROM ps_cart WHERE id_cart=' . (int) $id) ?: [] as $key => $value) {
            if ($key !== 'id_cart') $this->$key = (int) $value;
        }
    }
    public function update() {
        self::$metadataCurrency=$this->id_currency;
        if (self::$stopAfterMetadataUpdate) throw new RuntimeException('metadata checkpoint');
        return true;
    }
    public function deleteProduct($product, $attribute, $id, $address) {
        return !self::$failDelete && $this->updateQty(0,$product,$attribute,$id)>0;
    }
    public function addTextFieldToProduct($product, $field, $type, $notes, $replace) {
        Db::getInstance()->insert('customization', ['id_cart'=>$this->id,'id_product'=>$product,'id_product_attribute'=>0,'id_address_delivery'=>1]);
        $id = (int) Db::getInstance()->pdo->lastInsertId();
        Db::getInstance()->insert('customized_data', ['id_customization'=>$id,'type'=>$type,'index'=>$field,'value'=>$notes]);
        return $id;
    }
    public function updateQty($qty, $product, $attribute = 0, $id = null, $op = 'up', ...$rest) {
        if (self::$failUpdate) return 0;
        $where = 'id_cart='.(int)$this->id.' AND id_product='.(int)$product.' AND id_customization='.(int)$id;
        $current = (int) Db::getInstance()->getValue('SELECT quantity FROM ps_cart_product WHERE '.$where);
        $quantity = $qty === 0 ? 0 : $current + ($op === 'down' ? -$qty : $qty);
        if ($quantity <= 0) return Db::getInstance()->execute('DELETE FROM ps_cart_product WHERE '.$where) ? 1 : 0;
        Db::getInstance()->execute('DELETE FROM ps_cart_product WHERE '.$where);
        Db::getInstance()->insert('cart_product', ['id_cart'=>$this->id,'id_product'=>$product,'id_product_attribute'=>$attribute,'id_customization'=>$id,'quantity'=>$quantity]);
        return 1;
    }
    public function getProducts($refresh = false) {
        $products = Db::getInstance()->executeS('SELECT *, quantity AS cart_quantity FROM ps_cart_product WHERE id_cart='.(int)$this->id);
        foreach ($products as &$line) {
            $net = 20.0; $taxed = 24.4; $reduction = 0;
            foreach ([false,true] as $tax) {
                $params = ['id_cart'=>$this->id,'id_shop'=>$this->id_shop,'id_product'=>$line['id_product'],'id_product_attribute'=>$line['id_product_attribute'],
                    'id_customization'=>$line['id_customization'],'id_currency'=>$this->id_currency,'use_tax'=>$tax,'address'=>(object) [],'context'=>(object) [],'price'=>0];
                $currentPrice = $tax ? $taxed : $net;
                $params['price'] = &$currentPrice;
                $params['specific_price_reduction'] = &$reduction;
                MlabFactoryHarnessCart::applyPrice($params);
                if ($tax) $taxed = $params['price']; else $net = $params['price'];
            }
            $line['price']=$net; $line['price_wt']=$taxed; $line['total_wt']=$taxed*$line['quantity'];
        }
        return $products;
    }
}
class Validate { public static function isLoadedObject($object) { return !empty($object->id); } }
class Currency { public $iso_code; public function __construct($id) { $this->iso_code = $id === 1 ? 'EUR' : 'USD'; } }
class TaxManagerFactory {
    public static function getManager($address, $group) { return new self(); }
    public function getTaxCalculator() { return $this; }
    public function addTaxes($net) { return $net * 1.22; }
}
class Order { public static function getIdByCartId($id) { return false; } }
class ModuleFrontController { public $context; public $module; }
