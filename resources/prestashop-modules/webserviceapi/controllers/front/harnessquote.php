<?php
require_once __DIR__ . '/../../classes/MlabFactoryApiBaseModuleFrontController.php';
require_once __DIR__ . '/../../classes/MlabFactoryHarnessQuote.php';
require_once __DIR__ . '/../../classes/MlabFactoryHarnessCart.php';

class webserviceapiharnessquoteModuleFrontController extends MlabFactoryApiBaseModuleFrontController
{
    protected function handleRequest()
    {
        $this->assertRequestMethod(array('POST'));
        $productId = filter_var(Tools::getValue('id_product'), FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        if ($productId === false) {
            throw new MlabFactoryApiException('A valid product ID is required.', 422, array('code' => 'invalid_harness_configuration'));
        }
        $product = new Product($productId, false, (int) $this->context->language->id, (int) $this->context->shop->id);
        if (!Validate::isLoadedObject($product) || !$product->active || !$product->available_for_order) {
            throw new MlabFactoryApiException('Product not found.', 404, array('code' => 'harness_product_unavailable'));
        }
        $quotes = new MlabFactoryHarnessQuote($this->module, (int) $this->context->shop->id);
        if ((int) $product->hasAttributes() > 0 || !MlabFactoryHarnessCart::available()) {
            MlabFactoryHarnessQuote::pricingUnavailable();
        }

        return array('quote' => $quotes->quote($productId, $this->getJsonPayload()));
    }
}
