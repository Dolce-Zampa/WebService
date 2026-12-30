<?php
require_once __DIR__ . '/MlabNecklaceCart.php';

final class MlabNecklacePreview
{
    public static function install()
    {
        return Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'webserviceapi_necklace_guest_owner` (
            id_cart INT UNSIGNED NOT NULL PRIMARY KEY, token_hash CHAR(64) NOT NULL
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4');
    }

    /** Called only when the native cart was just created, never by a lookup. */
    public static function issueOwnerKey(Cart $cart)
    {
        if ((int) $cart->id_customer > 0) return null;
        $key = bin2hex(random_bytes(32));
        if (!Db::getInstance()->insert('webserviceapi_necklace_guest_owner', ['id_cart' => (int) $cart->id, 'token_hash' => hash('sha256', $key)])) {
            throw new MlabFactoryApiException('Unable to prepare private preview ownership.', 503);
        }
        return $key;
    }

    public static function ownedCart(array $input, $customerId, $shopId)
    {
        $id = $input['id'] ?? null;
        if (!is_int($id) || $id <= 0) throw new MlabFactoryApiException('Invalid preview cart.', 422);
        $cart = new Cart($id);
        if (!Validate::isLoadedObject($cart) || (int) $cart->id_shop !== (int) $shopId || Order::getIdByCartId($id)) {
            throw new MlabFactoryApiException('Preview cart unavailable.', 409);
        }
        if ((int) $cart->id_customer > 0) {
            if ((int) $customerId !== (int) $cart->id_customer) throw new MlabFactoryApiException('Preview cart owner required.', 403);
        } else {
            $key = $input['previewAccessKey'] ?? null;
            $hash = Db::getInstance()->getValue('SELECT token_hash FROM `' . _DB_PREFIX_ . 'webserviceapi_necklace_guest_owner` WHERE id_cart = ' . $id);
            if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key) || !is_string($hash) || !hash_equals($hash, hash('sha256', $key))) {
                throw new MlabFactoryApiException('Private preview ownership is unavailable for this guest cart.', 403);
            }
        }
        if (isset($input['secureKey']) && (!is_string($input['secureKey']) || !hash_equals((string) $cart->secure_key, $input['secureKey']))) {
            throw new MlabFactoryApiException('Invalid preview cart credentials.', 403);
        }
        return $cart;
    }

    public static function cartData(Cart $cart)
    {
        return ['id' => (int) $cart->id, 'id_guest' => (int) $cart->id_guest, 'id_customer' => (int) $cart->id_customer, 'secure_key' => (string) $cart->secure_key];
    }

    public static function prepare(Cart $cart, $productId, array $input, $context)
    {
        $config = MlabNecklaceCart::configuration($productId, $cart->id_shop);
        $product = new Product((int) $productId, false, (int) $context->language->id, (int) $cart->id_shop);
        if (!$config || !Validate::isLoadedObject($product) || !$product->active || !$product->available_for_order) {
            throw new MlabFactoryApiException('Necklace preview product unavailable.', 409);
        }
        $selection = MlabNecklaceQuote::validateSelection($config, $input);
        unset($selection['quantity']);
        $cover = Product::getCover((int) $productId);
        if (empty($cover['id_image'])) throw new MlabFactoryApiException('Necklace base image unavailable.', 503);
        $baseImage = $context->link->getImageLink($product->link_rewrite, $productId . '-' . (int) $cover['id_image'], 'large_default');
        if (strpos($baseImage, '//') === 0) $baseImage = 'https:' . $baseImage;
        $counts = array_count_values($selection['charms']); $charms = [];
        foreach ($config->charms as $charm) if (isset($counts[$charm->id])) {
            $image = $charm->image;
            if (strpos($image, '/') === 0) $image = rtrim($context->shop->getBaseURL(true), '/') . $image;
            $charms[] = ['id' => $charm->id, 'label' => $charm->label, 'image' => $image, 'quantity' => $counts[$charm->id]];
        }
        return ['cart' => self::cartData($cart), 'selection' => $selection, 'materials' => ['baseImage' => $baseImage, 'charms' => $charms,
            'version' => hash('sha256', json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '|' . $baseImage)]];
    }
}
