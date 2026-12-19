<?php
require_once __DIR__ . '/cart.php';
require_once __DIR__ . '/../../classes/MlabNecklacePreview.php';

/** Only the authenticated WebService transport may call this internal bridge. */
class webserviceapinecklacepreviewModuleFrontController extends webserviceapicartModuleFrontController
{
    protected function handleRequest()
    {
        $this->assertRequestMethod(['POST']);
        $payload = $this->getJsonPayload();
        $productId = (int) Tools::getValue('id_product');
        if ($productId <= 0 || !MlabNecklaceCart::configuration($productId, $this->context->shop->id)) {
            throw new MlabFactoryApiException('Necklace preview unavailable.', 409);
        }
        $product = new Product($productId, false, (int) $this->context->language->id, (int) $this->context->shop->id);
        if (!Validate::isLoadedObject($product) || !$product->active || !$product->available_for_order) {
            throw new MlabFactoryApiException('Necklace preview product unavailable.', 409);
        }
        $customerId = (int) ($payload['customerId'] ?? 0);
        $action = $payload['action'] ?? null;
        if ($action === 'context' && empty($payload['cart'])) {
            $this->jsonPayload = ['cart' => ['products' => [], 'id_customer' => $customerId]];
            $created = parent::handleWriteRequest();
            $cart = new Cart((int) $created['cart']['id']);
            return ['productId' => $productId, 'cart' => MlabNecklacePreview::cartData($cart)
                + (isset($created['cart']['preview_access_key']) ? ['preview_access_key' => $created['cart']['preview_access_key']] : [])];
        }
        if (!is_array($payload['cart'] ?? null)) throw new MlabFactoryApiException('Preview cart is required.', 422);
        $cart = MlabNecklacePreview::ownedCart($payload['cart'], $customerId, $this->context->shop->id);
        if ($action === 'context') return ['productId' => $productId, 'cart' => MlabNecklacePreview::cartData($cart)];
        if (!is_array($payload['selection'] ?? null)) throw new MlabFactoryApiException('Preview selection is required.', 422);
        $data = MlabNecklacePreview::prepare($cart, $productId, $payload['selection'], $this->context);
        if ($action === 'prepare') return $data;
        if ($action === 'register') {
            $id = MlabNecklaceCart::registerPreview($cart, $productId, $data['selection'], $payload['storageKey'] ?? null);
            return ['id' => $id];
        }
        throw new MlabFactoryApiException('Invalid preview action.', 422);
    }
}
