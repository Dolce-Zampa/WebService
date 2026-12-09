<?php
require_once __DIR__ . '/../../classes/MlabFactoryApiBaseModuleFrontController.php';
require_once __DIR__ . '/../../classes/MlabFactoryHarnessQuote.php';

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
        if ((int) $product->hasAttributes() > 0) {
            // The quote contract has no combination identity or combination tariff.
            MlabFactoryHarnessQuote::pricingUnavailable();
        }
        $quotes = new MlabFactoryHarnessQuote($this->module, (int) $this->context->shop->id);
        return $quotes->quote($productId, $this->getJsonPayload());
    }
}
