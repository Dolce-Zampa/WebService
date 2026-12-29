<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

use PrestaShop\PrestaShop\Core\Payment\PaymentOption;
require_once __DIR__ . '/classes/MlabMarketplaceShipping.php';
require_once __DIR__ . '/classes/MlabFactoryConfigurator.php';
require_once __DIR__ . '/classes/MlabFactoryHarnessCart.php';

class webserviceapi extends PaymentModule
{
    const CONFIG_PAYMENT_MODULE = 'MLABFACTORYAPI_PAYMENT_MODULE';
    const CONFIG_WEBSERVICE_URL = 'MLABFACTORYAPI_WEBSERVICE_URL';
    const CONFIG_WEBHOOK_SECRET = 'MLABFACTORYAPI_WEBHOOK_SECRET';
    const CONFIG_PRODUCT_SAVED_WEBHOOK_ENABLED = 'MLABFACTORYAPI_PRODUCT_SAVED_WEBHOOK_ENABLED';
    const CONFIG_CHATGPT_TEXT_PROMPT = 'MLABFACTORYAPI_CHATGPT_TEXT_PROMPT';
    const CONFIG_CHATGPT_IMAGE_PROMPT = 'MLABFACTORYAPI_CHATGPT_IMAGE_PROMPT';
    private static array $productWebhookDispatched = [];
    private static array $previousProductCategories = [];
    private static bool $quotingArtisanShipping = false;
    private $configuratorFormBuilt = false;
    public function __construct()
    {
        $this->name = 'webserviceapi';
        $this->tab = 'administration';
        $this->version = '1.1.10';
        $this->author = 'MlabFactory - Marco De Felice';
        $this->need_instance = 0;
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Webserviceapi API');
        $this->description = $this->l('Expose JSON APIs for customer, cart and order flows secured by PrestaShop webservice keys.');
        $this->ps_versions_compliancy = array('min' => '1.7.0.0', 'max' => _PS_VERSION_);
    }

    public function install()
    {
        return parent::install()
            && $this->installProductConfigurators()
            && $this->registerHook('moduleRoutes')
            && $this->registerHook('paymentOptions')
            && $this->registerHook('paymentReturn')
            && $this->installMarketplaceShipping()
            && $this->registerHook('actionObjectProductAddAfter')
            && $this->registerHook('actionObjectProductUpdateAfter')
            && Configuration::updateValue(self::CONFIG_PAYMENT_MODULE, $this->getDefaultPaymentModule())
            && Configuration::updateValue(self::CONFIG_PRODUCT_SAVED_WEBHOOK_ENABLED, 1)
            && Configuration::updateValue(self::CONFIG_CHATGPT_TEXT_PROMPT, '')
            && Configuration::updateValue(self::CONFIG_CHATGPT_IMAGE_PROMPT, '')
            && $this->registerHook('actionGetExtraMailTemplateVars')
            && $this->registerHook('actionEmailSendBefore');
    }

    /** Shared, idempotent entry point for clean installs and either 1.1.9 release. */
    public function installProductConfigurators()
    {
        return $this->installConfigurator()
            && $this->installNecklacePricing()
            && $this->installNecklaceCart()
            && $this->installHarnessCart();
    }

    public function installNecklacePricing()
    {
        require_once __DIR__ . '/classes/MlabNecklacePriceImpact.php';
        return MlabNecklacePriceImpact::install() && $this->registerHook('actionProductPriceCalculation');
    }

    public function installNecklaceCart()
    {
        require_once __DIR__ . '/classes/MlabNecklaceCart.php';
        require_once __DIR__ . '/classes/MlabNecklacePreview.php';
        return MlabNecklaceCart::install() && MlabNecklacePreview::install() && $this->registerHook('actionValidateOrder');
    }

    public function installHarnessCart()
    {
        if (!MlabFactoryHarnessCart::install()
            || !$this->registerHook(['actionProductPriceCalculation', 'actionValidateOrder'])) return false;
        $active = Db::getInstance()->executeS('SELECT json FROM `' . _DB_PREFIX_ . 'webserviceapi_configurator` WHERE active=1');
        if ($active === false) return false;
        foreach ($active as $row) {
            if (MlabFactoryConfigurator::typeFromJson($row['json']) === MlabFactoryConfigurator::TYPE_MADE_TO_MEASURE_HARNESS
                && (!Configuration::updateGlobalValue('PS_CUSTOMIZATION_FEATURE_ACTIVE', 1)
                    || !(bool) Configuration::get('PS_CUSTOMIZATION_FEATURE_ACTIVE'))) return false;
        }
        return Configuration::updateValue(MlabFactoryHarnessCart::SCHEMA_READY, 1);
    }

    public function hookActionProductPriceCalculation($params)
    {
        require_once __DIR__ . '/classes/MlabNecklacePriceImpact.php';
        MlabNecklacePriceImpact::apply($params);
        MlabFactoryHarnessCart::applyPrice($params);
    }

    public function hookActionValidateOrder($params)
    {
        require_once __DIR__ . '/classes/MlabNecklaceCart.php';
        MlabNecklaceCart::captureOrder($params['order'], $params['cart']);
        MlabFactoryHarnessCart::copyOrder($params['order']);
    }

    public function installMarketplaceShipping()
    {
        return $this->registerHook(array('actionCartGetPackageShippingCost', 'actionOverrideShippingFreePrice', 'actionOverrideShippingFreeWeight'));
    }

    public function hookActionOverrideShippingFreePrice($params)
    {
        if (self::$quotingArtisanShipping) {
            $params['shippingFreePrice'] = 0;
        }
    }

    public function hookActionOverrideShippingFreeWeight($params)
    {
        if (self::$quotingArtisanShipping) {
            $params['shippingFreeWeight'] = 0;
        }
    }

    public function hookActionCartGetPackageShippingCost($params)
    {
        if (self::$quotingArtisanShipping || !empty($params['keepOrderPrices']) || $params['shippingCost'] === false) {
            return;
        }
        $cart = $params['cart'];
        $products = $params['product_list'] ?? $cart->getProducts();
        $params['shippingCost'] = MlabMarketplaceShipping::calculate(
            $products,
            MlabMarketplaceShipping::threshold(),
            function ($sellerId, $lines) use ($cart, $params) {
                self::$quotingArtisanShipping = true;
                try {
                    // PrestaShop's request cache otherwise mixes whole-cart and artisan quotes.
                    Cache::clean('getPackageShippingCost_' . (int) $cart->id . '_*');
                    return $cart->getPackageShippingCost(
                        $params['id_carrier'], $params['use_tax'], $params['default_country'],
                        $lines, $params['id_zone'], false
                    );
                } finally {
                    self::$quotingArtisanShipping = false;
                }
            }
        );
    }

    public function installConfigurator()
    {
        return Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'webserviceapi_configurator` (
            `id_product` INT UNSIGNED NOT NULL,
            `id_shop` INT UNSIGNED NOT NULL,
            `active` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `json` LONGTEXT NOT NULL,
            PRIMARY KEY (`id_product`, `id_shop`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4')
            && $this->registerHook(array(
                'displayAdminProductsExtra', 'actionProductFormBuilderModifier', 'actionBeforeUpdateProductFormHandler',
                'actionAfterCreateProductFormHandler', 'actionAfterUpdateProductFormHandler',
                'actionObjectProductDeleteBefore', 'actionObjectProductDeleteAfter', 'actionObjectProductAddBefore', 'actionObjectProductUpdateBefore',
            ));
    }

    public function getProductConfigurator($productId, $shopId = null)
    {
        $row = Db::getInstance()->getRow('SELECT `active`, `json` FROM `' . _DB_PREFIX_ . 'webserviceapi_configurator`
            WHERE id_product = ' . (int) $productId . ' AND id_shop = ' . (int) ($shopId ?? $this->context->shop->id));
        $json = $row ? MlabFactoryConfigurator::normalizeJson((string) $row['json']) : '';
        return array('configurator_active' => $row ? (bool) $row['active'] : false,
            'configurator_json' => $json);
    }

    public function getProductConfiguratorFormData($productId)
    {
        $values = $this->getProductConfigurator($productId);
        $values['configurator_type'] = MlabFactoryConfigurator::typeFromJson($values['configurator_json']);
        return $values;
    }

    public function validateConfiguratorJson($json, $active = false)
    {
        MlabFactoryConfigurator::validateJson($json, (bool) $active);
    }

    public function saveProductConfigurator($productId, $active, $json)
    {
        $this->validateConfiguratorJson($json, $active);
        if ((int) $productId <= 0 || (int) $this->context->shop->id <= 0) {
            throw new InvalidArgumentException('A saved product and a shop context are required.');
        }
        $json = MlabFactoryConfigurator::normalizeJson($json);
        $type = MlabFactoryConfigurator::typeFromJson($json);
        if ($active && $type === MlabFactoryConfigurator::TYPE_NECKLACE) {
            if (version_compare(_PS_VERSION_, '9.0.0', '<')) {
                throw new InvalidArgumentException('Necklace pricing requires PrestaShop 9 or later.');
            }
            if (Shop::getContext() !== Shop::CONTEXT_SHOP) {
                throw new InvalidArgumentException('Select a single shop before enabling the necklace configurator.');
            }
            MlabNecklaceConfigurator::assertCombinations(json_decode($json), $productId, $this->context->shop->id);
        }
        if ($active && $type === MlabFactoryConfigurator::TYPE_MADE_TO_MEASURE_HARNESS) {
            if (version_compare(_PS_VERSION_, '9.0.0', '<')) {
                throw new InvalidArgumentException('Harness pricing requires PrestaShop 9 or later.');
            }
            if (Shop::getContext() !== Shop::CONTEXT_SHOP) {
                throw new InvalidArgumentException('Select a single shop before enabling the harness configurator.');
            }
            if (!Configuration::updateGlobalValue('PS_CUSTOMIZATION_FEATURE_ACTIVE', 1)
                || !(bool) Configuration::get('PS_CUSTOMIZATION_FEATURE_ACTIVE')) {
                throw new PrestaShopException('Unable to enable native product customization.');
            }
        }
        if (!Db::getInstance()->execute('INSERT INTO `' . _DB_PREFIX_ . 'webserviceapi_configurator`
            (`id_product`, `id_shop`, `active`, `json`) VALUES (' . (int) $productId . ', '
            . (int) $this->context->shop->id . ', ' . (int) (bool) $active . ", '" . pSQL($json, true) . "')
            ON DUPLICATE KEY UPDATE `active` = VALUES(`active`), `json` = VALUES(`json`)")) {
            throw new PrestaShopException('Unable to save product configurator.');
        }
        $this->clearProductConfiguratorCache(new Product((int) $productId, false, null, (int) $this->context->shop->id));
    }

    public function hookDisplayAdminProductsExtra($params)
    {
        // Suppress the compatibility panel only when our modern tab was actually built.
        if ($this->configuratorFormBuilt) {
            return '';
        }
        $this->context->smarty->assign($this->getProductConfiguratorFormData((int) $params['id_product']));
        return $this->display(__FILE__, 'views/templates/hook/configurator.tpl');
    }

    public function hookActionProductFormBuilderModifier($params)
    {
        $builder = $params['form_builder'];
        require_once __DIR__ . '/classes/MlabFactoryConfiguratorType.php';
        $values = $this->getProductConfiguratorFormData((int) ($params['id'] ?? 0));
        $builder->add('webserviceapi_configurator', MlabFactoryConfiguratorType::class, array(
            'label' => 'Configuratore',
            'data' => $values,
            'form_theme' => '@PrestaShop/Admin/TwigTemplateForm/prestashop_ui_kit_base.html.twig',
        ));
        $this->configuratorFormBuilt = true;
    }

    public function hookActionAfterCreateProductFormHandler($params)
    {
        $this->saveConfiguratorForm($params);
        if ((int) ($params['id'] ?? 0) > 0) {
            $this->clearCacheWebhook(new Product((int) $params['id']), []);
        }
    }

    public function hookActionBeforeUpdateProductFormHandler($params)
    {
        $id = (int) ($params['id'] ?? 0);
        if ($id > 0 && !array_key_exists($id, self::$previousProductCategories)) {
            $this->captureProductCategories($id);
        }
    }

    public function hookActionAfterUpdateProductFormHandler($params)
    {
        $this->saveConfiguratorForm($params);
        $id = (int) ($params['id'] ?? 0);
        if ($id > 0) {
            $this->clearCacheWebhook(new Product($id), self::$previousProductCategories[$id] ?? null);
            unset(self::$previousProductCategories[$id]);
        }
    }

    private function saveConfiguratorForm($params)
    {
        $data = $params['form_data']['webserviceapi_configurator'] ?? ($params['form_data']['options'] ?? $params['form_data']);
        if (array_key_exists('configurator_json', $data)) {
            $active = !empty($data['configurator_active']);
            $type = $data['configurator_type'] ?? MlabFactoryConfigurator::TYPE_LEGACY;
            $json = MlabFactoryConfigurator::withType((string) $data['configurator_json'], $type);
            $this->saveProductConfigurator((int) $params['id'], $active, $json);
        }
    }

    public function clearProductConfiguratorCache(Product $product)
    {
        $this->clearCacheWebhook($product);
    }

    public function hookActionObjectProductAddBefore($params)
    {
        $this->validateLegacyConfigurator();
    }

    public function hookActionObjectProductUpdateBefore($params)
    {
        $this->validateLegacyConfigurator();
        $this->rememberProductCategories($params);
    }

    public function hookActionObjectProductDeleteBefore($params)
    {
        $this->rememberProductCategories($params);
    }

    private function rememberProductCategories(array $params): void
    {
        if (isset($params['object']) && $params['object'] instanceof Product && (int) $params['object']->id > 0) {
            $id = (int) $params['object']->id;
            if (!array_key_exists($id, self::$previousProductCategories)) {
                $this->captureProductCategories($id);
            }
        }
    }

    private function captureProductCategories(int $id): void
    {
        $categories = Product::getProductCategories($id);
        $oldProduct = new Product($id);
        if ((int) ($oldProduct->id_category_default ?? 0) > 0) {
            $categories[] = (int) $oldProduct->id_category_default;
        }
        self::$previousProductCategories[$id] = array_values(array_unique($categories));
    }

    private function validateLegacyConfigurator()
    {
        if (isset($this->context->employee) && (int) $this->context->employee->id > 0
            && Tools::getIsset('webserviceapi_configurator_json')) {
            try {
                $json = MlabFactoryConfigurator::withType(
                    (string) Tools::getValue('webserviceapi_configurator_json'),
                    Tools::getValue('webserviceapi_configurator_type', MlabFactoryConfigurator::TYPE_LEGACY)
                );
                $active = (bool) Tools::getValue('webserviceapi_configurator_active', 0);
                $this->validateConfiguratorJson($json, $active);
            } catch (InvalidArgumentException $exception) {
                throw new PrestaShopException($exception->getMessage());
            }
        }
    }

    private function saveLegacyConfigurator(Product $product)
    {
        if (isset($this->context->employee) && (int) $this->context->employee->id > 0
            && Tools::getIsset('webserviceapi_configurator_json')) {
            $json = MlabFactoryConfigurator::withType(
                (string) Tools::getValue('webserviceapi_configurator_json', ''),
                Tools::getValue('webserviceapi_configurator_type', MlabFactoryConfigurator::TYPE_LEGACY)
            );
            $this->saveProductConfigurator((int) $product->id,
                Tools::getValue('webserviceapi_configurator_active', 0),
                $json);
        }
    }

    public function hookActionObjectProductDeleteAfter($params)
    {
        if (isset($params['object']) && $params['object'] instanceof Product) {
            Db::getInstance()->delete('webserviceapi_configurator', 'id_product = ' . (int) $params['object']->id);
            $id = (int) $params['object']->id;
            $previous = self::$previousProductCategories[$id] ?? null;
            unset(self::$previousProductCategories[$id]);
            $this->clearCacheWebhook($params['object'], $previous);
        }
    }

    public function uninstall()
    {
        return Configuration::deleteByName(self::CONFIG_PAYMENT_MODULE)
            && Configuration::deleteByName(self::CONFIG_WEBSERVICE_URL)
            && Configuration::deleteByName(self::CONFIG_WEBHOOK_SECRET)
            && Configuration::deleteByName(self::CONFIG_PRODUCT_SAVED_WEBHOOK_ENABLED)
            && Configuration::deleteByName(self::CONFIG_CHATGPT_TEXT_PROMPT)
            && Configuration::deleteByName(self::CONFIG_CHATGPT_IMAGE_PROMPT)
            && parent::uninstall();
    }

    public function getContent()
    {
        $output = '';

        // Copying updated module files does not register hooks on existing installations.
        // Opening the module configuration provides an idempotent repair path.
        if (!$this->installConfigurator()) {
            return $this->displayError($this->l('Unable to initialize the product configurator table or hooks.'));
        }

        if (Tools::isSubmit('submitMlabFactoryApi')) {
            $paymentModule = trim((string) Tools::getValue(self::CONFIG_PAYMENT_MODULE));
            $webserviceUrl = trim((string) Tools::getValue(self::CONFIG_WEBSERVICE_URL));
            $webhookSecret = trim((string) Tools::getValue(self::CONFIG_WEBHOOK_SECRET));
            $webhookEnabled = (int) Tools::getValue(self::CONFIG_PRODUCT_SAVED_WEBHOOK_ENABLED, 0);
            $textPrompt = trim((string) Tools::getValue(self::CONFIG_CHATGPT_TEXT_PROMPT));
            $imagePrompt = trim((string) Tools::getValue(self::CONFIG_CHATGPT_IMAGE_PROMPT));

            if ($paymentModule === '') {
                $output .= $this->displayError($this->l('Payment module technical name is required.'));
            } else {
                Configuration::updateValue(self::CONFIG_PAYMENT_MODULE, $paymentModule);
                Configuration::updateValue(self::CONFIG_WEBSERVICE_URL, $webserviceUrl);
                Configuration::updateValue(self::CONFIG_WEBHOOK_SECRET, $webhookSecret);
                Configuration::updateValue(self::CONFIG_PRODUCT_SAVED_WEBHOOK_ENABLED, $webhookEnabled);
                Configuration::updateValue(self::CONFIG_CHATGPT_TEXT_PROMPT, $textPrompt);
                Configuration::updateValue(self::CONFIG_CHATGPT_IMAGE_PROMPT, $imagePrompt);
                $output .= $this->displayConfirmation($this->l('Settings updated.'));
            }
        }

        return $output . $this->renderConfiguration() . $this->renderUsageHelp();
    }

    /**
     * Fired after a product is created in the back office.
     * Notifies the webservice so it can enrich the product via ChatGPT when the
     * product name contains the placeholder string "n.d.".
     */
    public function hookActionObjectProductAddAfter(array $params)
    {
        if (!isset($params['object']) || !($params['object'] instanceof Product)) {
            return;
        }
        $this->saveLegacyConfigurator($params['object']);
        $this->notifyProductSavedWebhook($params['object']);
        $this->clearCacheWebhook($params['object'], []);
    }

    /**
     * Fired after a product is updated in the back office.
     */
    public function hookActionObjectProductUpdateAfter(array $params)
    {
        if (!isset($params['object']) || !($params['object'] instanceof Product)) {
            return;
        }
        $this->saveLegacyConfigurator($params['object']);
        $this->notifyProductSavedWebhook($params['object']);
        $id = (int) $params['object']->id;
        $previous = self::$previousProductCategories[$id] ?? null;
        $this->clearCacheWebhook($params['object'], $previous);
    }

    /**
     * Sends a webhook notification to the webservice when a product name contains "n.d.".
     *
     * The call is fire-and-forget: we do not block on the response so that the admin
     * save action is not noticeably delayed.
     */
    private function notifyProductSavedWebhook(Product $product)
    {
        $webhookEnabled = (bool) Configuration::get(self::CONFIG_PRODUCT_SAVED_WEBHOOK_ENABLED);
        if (!$webhookEnabled) {
            return;
        }

        $webhookBaseUrl = rtrim((string) Configuration::get(self::CONFIG_WEBSERVICE_URL), '/');
        $webhookSecret = (string) Configuration::get(self::CONFIG_WEBHOOK_SECRET);

        if (empty($webhookBaseUrl) || empty($webhookSecret)) {
            PrestaShopLogger::addLog(
                '[webserviceapi] Webhook not sent: WEBSERVICE_URL or WEBHOOK_SECRET is not configured.',
                2,
                null,
                'Product',
                (int) $product->id
            );
            return;
        }

        $langId = (int) Configuration::get('PS_LANG_DEFAULT');
        $productName = (string) ($product->name[$langId] ?? '');

        // Only process products whose name contains the "n.d." placeholder
        if (stripos($productName, 'n.d.') === false) {
            return;
        }

        $productId = (int) $product->id;
        if (isset(self::$productWebhookDispatched[$productId])) {
            return;
        }
        self::$productWebhookDispatched[$productId] = true;

        $url = $webhookBaseUrl . '/api/webhooks/prestashop/product-saved';
        $payload = json_encode([
            'product_id' => $productId,
            'product_name' => $productName,
            'product_short_description' => $this->getProductShortDescription($product, $langId),
            'text_prompt' => (string) Configuration::get(self::CONFIG_CHATGPT_TEXT_PROMPT),
            'image_prompt' => (string) Configuration::get(self::CONFIG_CHATGPT_IMAGE_PROMPT),
            'source_image_urls' => $this->getProductImageUrls($product),
        ]);

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'Content-Length: ' . strlen($payload),
            'X-Webhook-Secret: ' . $webhookSecret,
        ));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_NOSIGNAL, 1);

        $result = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($result === false || $httpCode >= 400) {
            PrestaShopLogger::addLog(
                "[webserviceapi] Webhook failed for product #{$product->id}: HTTP {$httpCode} – {$curlErr}",
                3,
                null,
                'Product',
                (int) $product->id
            );
        }

    }

    protected function clearCacheWebhook(Product $product, ?array $previousCategories = null)
    {
        $webhookEnabled = (bool) Configuration::get(self::CONFIG_PRODUCT_SAVED_WEBHOOK_ENABLED);
        if (!$webhookEnabled) {
            return false;
        }

        $webhookBaseUrl = rtrim((string) Configuration::get(self::CONFIG_WEBSERVICE_URL), '/');
        $webhookSecret = (string) Configuration::get(self::CONFIG_WEBHOOK_SECRET);

        if (empty($webhookBaseUrl) || empty($webhookSecret)) {
            PrestaShopLogger::addLog(
                '[webserviceapi] Webhook clear cache not sent: WEBSERVICE_URL or WEBHOOK_SECRET is not configured.',
                2,
                null,
                'Product',
                (int) $product->id
            );
            return false;
        }

        $link = str_replace("http://aidyis-prod-backoffice.dolcezampa.com", "", $this->context->link->getProductLink($product));
        $productUrl = "api_cache:/api" . $link . "?";
        $categories = Product::getProductCategories((int) $product->id);
        if ((int) ($product->id_category_default ?? 0) > 0) {
            $categories[] = (int) $product->id_category_default;
        }
        if ($previousCategories !== null) {
            $categories = array_unique(array_merge($categories, $previousCategories));
        }
        $brandName = $this->getBrandNameFromProduct($product, (int) Configuration::get('PS_LANG_DEFAULT'));

        $tags = [];
        $tags[] = [
            "tags" => ['api'],
            "key" => $productUrl,
        ];
        $tags[] = [
            "tags" => [$brandName],
        ];
        $tags[] = [
            "tags" => ["product:" . (int) $product->id],
        ];
        // Product names are multilingual arrays when loaded without a language ID.
        foreach ((array) $product->name as $productName) {
            if (is_string($productName) && $productName !== '') {
                $tags[] = ["tags" => [sha1($productName)]];
            }
        }
        foreach ($categories as $categoryId) {
            $tags[] = [
                "category" => [$categoryId],
            ];
        }

        $url = $webhookBaseUrl . '/api/webhooks/clear-cache';
        $payload = json_encode(
            ["cache" => $tags, "category_context_complete" => $previousCategories !== null]
        );

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'Content-Length: ' . strlen($payload),
            'X-Webhook-Secret: ' . $webhookSecret,
        ));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_NOSIGNAL, 1);

        $result = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($result === false || $httpCode < 200 || $httpCode >= 300) {
            PrestaShopLogger::addLog(
                "[webserviceapi] Cache webhook failed for product #" . (int) $product->id . " (HTTP {$httpCode}).",
            );
            return false;
        }
        return true;
    }

    /** Called by the CLI scheduler; failures must be retried before advancing its checkpoint. */
    public function clearScheduledPromotionCache($productId)
    {
        $product = new Product((int) $productId);
        if (!Validate::isLoadedObject($product)) {
            // A deleted product cannot be refreshed and must not block subsequent runs.
            return true;
        }
        return $this->clearCacheWebhook($product);
    }

    /**
     * @return string[]
     */
    private function getProductImageUrls(Product $product): array
    {
        $langId = (int) Configuration::get('PS_LANG_DEFAULT');

        if (!isset($this->context->link)) {
            return [];
        }

        $linkRewrite = '';
        if (isset($product->link_rewrite) && is_array($product->link_rewrite)) {
            $linkRewrite = (string) ($product->link_rewrite[$langId] ?? '');
        }

        if ($linkRewrite === '') {
            return [];
        }

        $images = Image::getImages($langId, (int) $product->id);
        if (empty($images)) {
            return [];
        }

        $urls = [];
        foreach ($images as $image) {
            $idImage = (int) ($image['id_image'] ?? 0);
            if ($idImage <= 0) {
                continue;
            }

            $urls[] = (string) $this->context->link->getImageLink(
                $linkRewrite,
                $product->id . '-' . $idImage,
                'large_default'
            );
        }

        return $urls;
    }

    private function getProductShortDescription(Product $product, int $langId): string
    {
        if (!isset($product->description_short) || !is_array($product->description_short)) {
            return '';
        }

        return trim(strip_tags((string) ($product->description_short[$langId] ?? '')));
    }

    public function hookModuleRoutes()
    {
        $params = array(
            'fc' => 'module',
            'module' => $this->name,
        );

        return array(
            'module-webserviceapi-register' => array(
                'rule' => 'api/register',
                'keywords' => array(),
                'controller' => 'register',
                'params' => $params,
            ),
            'module-webserviceapi-login' => array(
                'rule' => 'api/login',
                'keywords' => array(),
                'controller' => 'login',
                'params' => $params,
            ),
            'module-webserviceapi-passwordreset' => array(
                'rule' => 'api/password-reset',
                'keywords' => array(),
                'controller' => 'passwordreset',
                'params' => $params,
            ),
            'module-webserviceapi-customer' => array(
                'rule' => 'api/customers',
                'keywords' => array(),
                'controller' => 'customer',
                'params' => $params,
            ),
            'module-webserviceapi-account' => array(
                'rule' => 'api/account',
                'keywords' => array(),
                'controller' => 'account',
                'params' => $params,
            ),
            'module-webserviceapi-addresses' => array(
                'rule' => 'api/addresses',
                'keywords' => array(),
                'controller' => 'addresses',
                'params' => $params,
            ),
            'module-webserviceapi-logout' => array(
                'rule' => 'api/logout',
                'keywords' => array(),
                'controller' => 'logout',
                'params' => $params,
            ),
            'module-webserviceapi-cart' => array(
                'rule' => 'api/carts',
                'keywords' => array(),
                'controller' => 'cart',
                'params' => $params,
            ),
            'module-webserviceapi-harnessquote' => array(
                'rule' => 'api/harness_quote',
                'keywords' => array(),
                'controller' => 'harnessquote',
                'params' => $params,
            ),
            'module-webserviceapi-order' => array(
                'rule' => 'api/orders',
                'keywords' => array(),
                'controller' => 'order',
                'params' => $params,
            ),
            'module-webserviceapi-coupon' => array(
                'rule' => 'api/cart_rules',
                'keywords' => array(),
                'controller' => 'coupon',
                'params' => $params,
            ),
            'module-webserviceapi-purchaseprotection' => array(
                'rule' => 'api/purchase_protection',
                'keywords' => array(),
                'controller' => 'purchaseprotection',
                'params' => $params,
            ),
            'module-webserviceapi-shippingpolicy' => array(
                'rule' => 'api/shipping_policy',
                'keywords' => array(),
                'controller' => 'shippingpolicy',
                'params' => $params,
            ),
            'module-webserviceapi-carrierrates' => array(
                'rule' => 'api/carrier_rates',
                'keywords' => array(),
                'controller' => 'carrierrates',
                'params' => $params,
            ),
            'module-webserviceapi-promotions' => array(
                'rule' => 'api/promotions',
                'keywords' => array(),
                'controller' => 'promotions',
                'params' => $params,
            ),
            'module-webserviceapi-product' => array(
                'rule' => 'api/catalog',
                'keywords' => array(),
                'controller' => 'product',
                'params' => $params,
            ),
            'module-webserviceapi-contact' => array(
                'rule' => 'api/contact',
                'keywords' => array(),
                'controller' => 'contact',
                'params' => $params,
            ),
            'module-webserviceapi-wishlist' => array(
                'rule' => 'api/wishlists',
                'keywords' => array(),
                'controller' => 'wishlist',
                'params' => $params,
            ),
            'module-webserviceapi-productupdate' => array(
                'rule' => 'api/products/update',
                'keywords' => array(),
                'controller' => 'productupdate',
                'params' => $params,
            ),
            'module-webserviceapi-mailer' => array(
                'rule' => 'api/mailer',
                'keywords' => array(),
                'controller' => 'mailer',
                'params' => $params,
            ),
        );
    }

    public function hookPaymentOptions($params)
    {
        if (!$this->active) {
            return array();
        }

        $cart = isset($params['cart']) && Validate::isLoadedObject($params['cart']) ? $params['cart'] : null;
        if (!$cart || !(int) $cart->id) {
            return array();
        }

        $paymentOption = new PaymentOption();
        $paymentOption->setModuleName($this->name);
        $paymentOption->setCallToActionText($this->l('Pagamento personalizzato API'));
        $paymentOption->setAction($this->context->link->getModuleLink($this->name, 'validation', array(), true));
        $paymentOption->setAdditionalInformation('');

        return array($paymentOption);
    }

    public function hookPaymentReturn($params)
    {
        return '';
    }

    public function getDefaultOrderStateId()
    {
        $candidates = array(
            (int) Configuration::get('PS_OS_PREPARATION'),
            (int) Configuration::get('PS_OS_BANKWIRE'),
            (int) Configuration::get('PS_OS_CHEQUE'),
            (int) Configuration::get('PS_OS_PAYMENT'),
        );

        foreach ($candidates as $candidate) {
            if ($candidate > 0) {
                return $candidate;
            }
        }

        return 0;
    }

    protected function renderConfiguration()
    {
        $fieldsForm = array(
            'form' => array(
                'legend' => array(
                    'title' => $this->l('Settings'),
                    'icon' => 'icon-cogs',
                ),
                'input' => array(
                    array(
                        'type' => 'text',
                        'label' => $this->l('Payment module technical name'),
                        'name' => self::CONFIG_PAYMENT_MODULE,
                        'required' => true,
                        'desc' => $this->l('Used when the API finalizes an order, for example ps_wirepayment.'),
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('Webservice base URL'),
                        'name' => self::CONFIG_WEBSERVICE_URL,
                        'required' => false,
                        'desc' => $this->l('Base URL of the external webservice that handles ChatGPT enrichment (e.g. https://api.myservice.com). Leave empty to disable the product-saved webhook.'),
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('Webhook secret'),
                        'name' => self::CONFIG_WEBHOOK_SECRET,
                        'required' => false,
                        'desc' => $this->l('Shared secret sent in the X-Webhook-Secret header to authenticate the product-saved webhook.'),
                    ),
                    array(
                        'type' => 'switch',
                        'label' => $this->l('Enable product-saved webhook'),
                        'name' => self::CONFIG_PRODUCT_SAVED_WEBHOOK_ENABLED,
                        'is_bool' => true,
                        'required' => false,
                        'values' => array(
                            array(
                                'id' => 'active_on',
                                'value' => 1,
                                'label' => $this->l('Enabled'),
                            ),
                            array(
                                'id' => 'active_off',
                                'value' => 0,
                                'label' => $this->l('Disabled'),
                            ),
                        ),
                        'desc' => $this->l('If disabled, the product-saved webhook evolutive flow will not run.'),
                    ),
                    array(
                        'type' => 'textarea',
                        'label' => $this->l('ChatGPT text generation prompt'),
                        'name' => self::CONFIG_CHATGPT_TEXT_PROMPT,
                        'required' => false,
                        'rows' => 8,
                        'cols' => 60,
                        'desc' => $this->l('Custom prompt sent to ChatGPT for SEO text generation. Use {product_name} and {product_short_description} as placeholders. Leave empty to use the built-in default prompt.'),
                    ),
                    array(
                        'type' => 'textarea',
                        'label' => $this->l('ChatGPT image generation prompt'),
                        'name' => self::CONFIG_CHATGPT_IMAGE_PROMPT,
                        'required' => false,
                        'rows' => 4,
                        'cols' => 60,
                        'desc' => $this->l('Custom prompt sent to DALL-E for product image generation. Use {product_name} as placeholder for the product name. Leave empty to use the built-in default prompt.'),
                    ),
                ),
                'submit' => array(
                    'title' => $this->l('Save'),
                    'name' => 'submitMlabFactoryApi',
                ),
            ),
        );

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->default_form_language = (int) $this->context->language->id;
        $helper->allow_employee_form_lang = (int) $this->context->language->id;
        $helper->submit_action = 'submitMlabFactoryApi';
        $helper->fields_value = array(
            self::CONFIG_PAYMENT_MODULE => (string) Configuration::get(self::CONFIG_PAYMENT_MODULE),
            self::CONFIG_WEBSERVICE_URL => (string) Configuration::get(self::CONFIG_WEBSERVICE_URL),
            self::CONFIG_WEBHOOK_SECRET => (string) Configuration::get(self::CONFIG_WEBHOOK_SECRET),
            self::CONFIG_PRODUCT_SAVED_WEBHOOK_ENABLED => (int) Configuration::get(self::CONFIG_PRODUCT_SAVED_WEBHOOK_ENABLED, 1),
            self::CONFIG_CHATGPT_TEXT_PROMPT => (string) Configuration::get(self::CONFIG_CHATGPT_TEXT_PROMPT),
            self::CONFIG_CHATGPT_IMAGE_PROMPT => (string) Configuration::get(self::CONFIG_CHATGPT_IMAGE_PROMPT),
        );

        return $helper->generateForm(array($fieldsForm));
    }

    protected function renderUsageHelp()
    {
        $baseUrl = $this->context->link->getModuleLink($this->name, 'login', array(), true);

        $html = '<div class="panel">';
        $html .= '<h3>' . $this->l('API usage') . '</h3>';
        $html .= '<p>' . $this->l('All endpoints return JSON and require a PrestaShop webservice key sent as Bearer token, X-WS-Key header, or ws_key query parameter.') . '</p>';
        $html .= '<p><strong>' . $this->l('Base fallback URL') . ':</strong> <code>' . Tools::safeOutput($baseUrl) . '</code></p>';
        $html .= '<p>' . $this->l('Pretty routes are also registered under /api/*.') . '</p>';
        $html .= '</div>';

        return $html;
    }

    protected function getDefaultPaymentModule()
    {
        $candidates = array($this->name, 'ps_wirepayment', 'bankwire', 'ps_checkpayment', 'checkpayment', 'ps_cashondelivery', 'cashondelivery');

        foreach ($candidates as $candidate) {
            if (Module::isInstalled($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    private function getCategoryNameFromProduct(Product $product, int $langId = 1): string
    {
        $categories = $product->getCategories();
        if (empty($categories)) {
            return '';
        }

        $categoryId = (int) $categories[0];
        $category = new Category($categoryId, $langId);
        if (!Validate::isLoadedObject($category)) {
            return '';
        }

        return (string) $category->name;
    }

    private function getBrandNameFromProduct(Product $product, int $langId = 1): string
    {
        if (!isset($product->id_manufacturer) || (int) $product->id_manufacturer <= 0) {
            return '';
        }

        $manufacturer = new Manufacturer((int) $product->id_manufacturer, $langId);
        if (!Validate::isLoadedObject($manufacturer)) {
            return '';
        }

        return (string) $manufacturer->name;
    }

    public function hookActionEmailSendBefore($params)
    {
        if (($params['template'] ?? '') === 'order_conf') {
            // PrestaShop attaches its shop invoice directly to order confirmations.
            $params['fileAttachment'] = null;
        } elseif (!empty($params['templateVars']['{id_order}']) && isset($params['fileAttachment']['invoice'])) {
            // Status emails can also contain a separate delivery slip.
            unset($params['fileAttachment']['invoice']);
            if (!$params['fileAttachment']) {
                $params['fileAttachment'] = null;
            }
        }
    }

    public function hookActionGetExtraMailTemplateVars($params)
    {
        if (($params['template'] ?? '') === 'order_conf') {
            $this->addOrderProductionTimes($params);
        } elseif (($params['template'] ?? '') === 'shipped') {
            $this->addOrderTracking($params);
        }
    }

    private function addOrderTracking(array $params)
    {
        $id = (int) ($params['template_vars']['{id_order}'] ?? 0);
        $tracking = array('number' => null, 'url' => null);
        try {
            $order = $id > 0 ? new Order($id) : null;
            if ($order && Validate::isLoadedObject($order)) {
                require_once __DIR__ . '/classes/MlabOrderTracking.php';
                $tracking = MlabOrderTracking::forOrder($order);
            }
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('Unable to retrieve order tracking.', 3);
        }

        $html = '';
        $text = '';
        if ($tracking['number'] !== null) {
            $html .= '<p><span class="label">Numero di tracciamento:</span> <span class="value">'
                . htmlspecialchars($tracking['number'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span></p>';
            $text .= "Numero di tracciamento: " . $tracking['number'] . "\n";
        }
        if ($tracking['url'] !== null) {
            $html .= '<p><a href="' . htmlspecialchars($tracking['url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '" class="cta-button">Traccia la tua spedizione</a></p>';
            $text .= "Traccia la tua spedizione: " . $tracking['url'] . "\n";
        }
        if ($html === '') {
            $html = '<p>Il tracciamento non è ancora disponibile.</p>';
            $text = "Il tracciamento non è ancora disponibile.\n";
        }
        $params['extra_template_vars']['{tracking_block_html}'] = $html;
        $params['extra_template_vars']['{tracking_block_text}'] = $text;
    }

    private function addOrderProductionTimes(array $params)
    {
        $orderId = (int) ($params['template_vars']['{id_order}'] ?? 0);
        if (!$orderId) {
            return;
        }

        try {
            $order = new Order($orderId);
            if (!Validate::isLoadedObject($order)) {
                return;
            }
            $items = array();
            foreach ($order->getProducts() as $line) {
                $product = new Product((int) $line['product_id'], false, (int) $order->id_lang, (int) $order->id_shop);
                $seller = (int) $product->id_manufacturer > 0 ? new Manufacturer((int) $product->id_manufacturer) : null;
                $items[] = array(
                    'name' => (string) $line['product_name'],
                    'seller' => $seller && Validate::isLoadedObject($seller) ? (string) $seller->name : '',
                    'available_now' => $product->available_now ?? '',
                );
            }
            if (!$items) {
                return;
            }
            require_once __DIR__ . '/classes/MlabOrderProductionTimes.php';
            list($html, $text) = MlabOrderProductionTimes::format($items);
            $params['extra_template_vars']['{products}'] = ($params['template_vars']['{products}'] ?? '') . $html;
            $params['extra_template_vars']['{products_txt}'] = ($params['template_vars']['{products_txt}'] ?? '') . $text;
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('Unable to add order production times: ' . $e->getMessage(), 3);
        }
    }

}
