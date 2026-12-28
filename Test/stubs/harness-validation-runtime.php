<?php
class ModuleFrontController
{
    public $context;
    public $module;
    public $errors = [];
    public $redirect;
    public function redirectWithNotifications($url) { $this->redirect = $url; }
}
class Cart
{
    public $id = 10;
    public $id_shop = 3;
    public function getProducts() { return [['id_product' => 42]]; }
}
class Validate { public static function isLoadedObject($object) { return true; } }
