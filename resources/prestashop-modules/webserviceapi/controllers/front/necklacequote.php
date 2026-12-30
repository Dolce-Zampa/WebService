<?php
require_once __DIR__ . '/../../classes/MlabFactoryApiBaseModuleFrontController.php';
require_once __DIR__ . '/../../classes/MlabNecklaceQuote.php';

class webserviceapinecklacequoteModuleFrontController extends MlabFactoryApiBaseModuleFrontController
{
    protected function handleRequest()
    {
        $this->assertRequestMethod(['POST']);
        $id = filter_var(Tools::getValue('id_product'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new MlabFactoryApiException('A valid product ID is required.', 422, ['code' => 'invalid_necklace_configuration']);
        }
        return (new MlabNecklaceQuote($this->module, $this->context))->quote($id, $this->getJsonPayload());
    }

    protected function renderJson(array $payload, $statusCode)
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('Pragma: no-cache');
        parent::renderJson($payload, $statusCode);
    }
}
