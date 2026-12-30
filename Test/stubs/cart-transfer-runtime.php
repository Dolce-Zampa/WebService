<?php

const _DB_PREFIX_ = 'ps_';

class ModuleFrontController { public $context; }
class Product { public static function flushPriceCache() {} }
class Validate { public static function isLoadedObject($object) { return !empty($object->id); } }
class Configuration {
    public static array $values = [];
    public static function get($key) { return self::$values[$key] ?? false; }
}
class Address { public static function getCountryAndState($id) { return ['id_country' => 1]; } }
class Currency { public function __construct(public int $id) {} }
class Language { public function __construct(public int $id) {} }
class Country { public function __construct(public int $id) {} }
class Customer {
    public static array $rows = [];
    public string $secure_key = 'registered-customer-key';
    public int $is_guest = 0;
    public string $email = '';
    public function __construct(public int $id)
    {
        $row = self::$rows[$id] ?? null;
        if (is_array($row)) {
            $this->is_guest = (int) ($row['is_guest'] ?? 0);
            $this->email = (string) ($row['email'] ?? '');
            if (isset($row['secure_key'])) $this->secure_key = (string) $row['secure_key'];
        }
    }
}

class SpecificPrice {
    public static array $deletedByIdCart = [];
    public static int $flushCalls = 0;
    public static function deleteByIdCart($idCart, $idProduct, $idShop = 0)
    {
        self::$deletedByIdCart[] = [(int) $idCart, (int) $idProduct, (int) $idShop];
        return true;
    }
    public static function flushCache() { self::$flushCalls++; }
}

class Db
{
    private static ?self $instance = null;
    public PDO $pdo;

    public static function getInstance() { return self::$instance ??= new self(); }

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->exec('CREATE TABLE ps_cart (id_cart INT PRIMARY KEY, id_customer INT, id_guest INT,
            secure_key TEXT, id_address_delivery INT, id_address_invoice INT, id_carrier INT)');
        $this->pdo->exec('CREATE TABLE ps_cart_product (id_cart INT, id_product INT, id_product_attribute INT,
            id_customization INT, quantity INT)');
        $this->pdo->exec('CREATE TABLE ps_cart_cart_rule (id_cart INT, id_cart_rule INT)');
        $this->pdo->exec('CREATE TABLE ps_orders (id_order INT, id_cart INT)');
        $this->pdo->exec('CREATE TABLE ps_webserviceapi_necklace_guest_owner (id_cart INT, token_hash TEXT)');
    }

    public function execute($sql) { return $this->pdo->exec($sql === 'START TRANSACTION' ? 'BEGIN' : $sql) !== false; }
    public function executeS($sql) { return $this->pdo->query(str_replace(' FOR UPDATE', '', $sql))->fetchAll(PDO::FETCH_ASSOC); }
    public function getValue($sql) { return $this->pdo->query($sql)->fetchColumn(); }
    public function delete($table, $where) { return $this->execute('DELETE FROM ps_' . $table . ' WHERE ' . $where); }
}

class Cart
{
    public int $id = 0;
    public int $id_shop = 1;
    public int $id_lang = 1;
    public int $id_currency = 1;
    public int $id_customer;
    public int $id_guest;
    public int $id_address_delivery;
    public int $id_address_invoice;
    public int $id_carrier;
    public string $secure_key;

    public function __construct(int $id)
    {
        $row = Db::getInstance()->executeS('SELECT * FROM ps_cart WHERE id_cart=' . $id)[0] ?? null;
        if ($row) {
            $this->id = $id;
            unset($row['id_cart']);
            foreach ($row as $field => $value) $this->$field = $value;
        }
    }

    public function getProducts($refresh = false) { return Db::getInstance()->executeS('SELECT * FROM ps_cart_product WHERE id_cart=' . $this->id); }
    public function orderExists() { return (bool) Order::getIdByCartId($this->id); }
    public function setDeliveryOption($option) { $this->id_carrier = 0; }
    public function removeCartRule($rule) { return Db::getInstance()->delete('cart_cart_rule', 'id_cart=' . $this->id . ' AND id_cart_rule=' . $rule); }
    public function deleteProduct($idProduct, $idProductAttribute = null, $idCustomization = null, $idAddressDelivery = null)
    {
        return Db::getInstance()->delete('cart_product', 'id_cart=' . $this->id . ' AND id_product=' . (int) $idProduct);
    }

    public function update()
    {
        return Db::getInstance()->pdo->prepare('UPDATE ps_cart SET id_customer=?, id_guest=?, secure_key=?,
            id_address_delivery=?, id_address_invoice=?, id_carrier=? WHERE id_cart=?')->execute([
                $this->id_customer, $this->id_guest, $this->secure_key, $this->id_address_delivery,
                $this->id_address_invoice, $this->id_carrier, $this->id,
            ]);
    }
}

class Order
{
    public static function getIdByCartId($id) { return Db::getInstance()->getValue('SELECT id_order FROM ps_orders WHERE id_cart=' . (int) $id); }
}
