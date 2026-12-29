<?php

require_once __DIR__ . '/MlabFactoryApiException.php';
require_once __DIR__ . '/MlabFactoryConfigurator.php';

/** Read-only public catalog quote. Cart-specific repricing belongs to checkout. */
final class MlabNecklaceQuote
{
    private $module;
    private $context;

    public function __construct($module, $context)
    {
        $this->module = $module;
        $this->context = $context;
    }

    public function quote($productId, array $input)
    {
        if (version_compare(_PS_VERSION_, '9.0.0', '<')) {
            self::unavailable();
        }
        $product = new Product((int) $productId, false, (int) $this->context->language->id, (int) $this->context->shop->id);
        if (!Validate::isLoadedObject($product) || !$product->active || !$product->available_for_order) {
            throw new MlabFactoryApiException('Product unavailable.', 404, ['code' => 'necklace_product_unavailable']);
        }
        $stored = $this->module->getProductConfigurator($productId);
        if (empty($stored['configurator_active']) || MlabFactoryConfigurator::typeFromJson($stored['configurator_json']) !== 'necklace') {
            throw new MlabFactoryApiException('Necklace configurator unavailable.', 409, ['code' => 'necklace_configurator_unavailable']);
        }
        $configuration = json_decode($stored['configurator_json']);
        try {
            MlabNecklaceConfigurator::validate($configuration);
            MlabNecklaceConfigurator::assertCombinations($configuration, $productId, $this->context->shop->id);
        } catch (InvalidArgumentException $exception) {
            self::unavailable();
        }
        $selection = self::validateSelection($configuration, $input);
        $native = $this->basePrice($productId, $selection['combinationId'], $selection['quantity']);
        $base = $native['amount'];
        $baseCents = self::cents($base);
        try {
            $quote = MlabNecklacePricing::quote(array_map('get_object_vars', $configuration->charms), $selection['charms'], $baseCents, $selection['quantity']);
        } catch (InvalidArgumentException $exception) {
            self::unavailable();
        }
        // Preserve the native precision until line rounding, including fractional base prices.
        $unit = $base + $quote['supplementCents'] / 100;
        $precision = $native['precision'];
        $mode = (int) Configuration::get('PS_ROUND_TYPE');
        if ($mode === Order::ROUND_TOTAL) {
            $line = $unit * $selection['quantity'];
        } elseif ($mode === Order::ROUND_LINE) {
            $line = Tools::ps_round($unit * $selection['quantity'], $precision);
        } else {
            $line = Tools::ps_round($unit, $precision) * $selection['quantity'];
        }
        $quote['unitTotalCents'] = self::cents($unit);
        $quote['lineTotalCents'] = self::cents($line);
        $quote['roundingAdjustmentCents'] = $quote['lineTotalCents'] - $quote['unitTotalCents'] * $selection['quantity'];
        return ['productId' => (int) $productId, 'shopId' => (int) $this->context->shop->id,
            'priceContext' => 'catalog', 'selection' => $selection, 'price' => $quote];
    }

    /** Canonical, price-free selection reusable by persistence and preview. */
    public static function validateSelection($configuration, array $input)
    {
        $allowed = ['combinationId', 'charms', 'tagShape', 'letteringType', 'name', 'quantity'];
        if (array_diff(array_keys($input), $allowed)) {
            self::invalid('Only selection fields and quantity are accepted.');
        }
        $ids = $input['charms'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || !in_array(count($ids), [0, 2, 4, 6], true)) {
            self::invalid('Select 0, 2, 4 or 6 charms.');
        }
        $catalog = array_map('get_object_vars', $configuration->charms);
        try {
            MlabNecklacePricing::quote($catalog, $ids, 0);
        } catch (InvalidArgumentException $exception) {
            self::invalid('Select charms from the current catalog.');
        }
        $combination = $input['combinationId'] ?? null;
        if (!is_int($combination) || $combination <= 0 || $combination !== $configuration->combinations->{(string) count($ids)}) {
            self::invalid('The combination must match the selected charm count.');
        }
        foreach (['tagShape' => 'tagShapes', 'letteringType' => 'letteringTypes'] as $field => $choices) {
            if (!isset($input[$field]) || !is_string($input[$field]) || !in_array($input[$field], array_column($configuration->{$choices}, 'id'), true)) {
                self::invalid('Choose a configured tag shape and lettering type.');
            }
        }
        $name = $input['name'] ?? null;
        if (!is_string($name) || !preg_match('//u', $name) || preg_match('/[\x00-\x1F\x7F<>]/u', $name)) {
            self::invalid('A valid plain-text name is required.');
        }
        $name = preg_replace('/^\s+|\s+$/u', '', $name);
        if ($name === '' || mb_strlen($name, 'UTF-8') > ($configuration->nameMaxLength ?? 20)) {
            self::invalid('The name must respect the configured character limit.');
        }
        $quantity = array_key_exists('quantity', $input) ? $input['quantity'] : 1;
        if (!is_int($quantity) || $quantity < 1 || $quantity > 1000000) {
            self::invalid('Quantity must be a positive integer no greater than 1000000.');
        }
        sort($ids, SORT_STRING);
        return ['combinationId' => $combination, 'charms' => $ids, 'tagShape' => $input['tagShape'],
            'letteringType' => $input['letteringType'], 'name' => $name, 'quantity' => $quantity];
    }

    private function basePrice($productId, $combinationId, $quantity)
    {
        $euroId = (int) Currency::getIdByIsoCode('EUR');
        if ($euroId <= 0) self::unavailable();
        $context = $this->context;
        $previous = [$context->customer, $context->cart, $context->currency, $context->country];
        try {
            // No session-specific cart, customer, group or currency supplied by the browser.
            $context->customer = new Customer();
            $context->cart = new Cart();
            $context->currency = new Currency($euroId);
            $context->country = new Country((int) Configuration::get('PS_COUNTRY_DEFAULT'), (int) $context->language->id);
            if (!Validate::isLoadedObject($context->currency)) self::unavailable();
            Product::flushPriceCache();
            $specificPrice = null;
            $price = Product::getPriceStatic((int) $productId, true, (int) $combinationId, $context->getComputingPrecision(), null,
                false, true, $quantity, false, 0, 0, 0, $specificPrice, true, true, $context, false, 0);
            if ((!is_float($price) && !is_int($price)) || !is_finite($price) || $price < 0 || $price > (intdiv(PHP_INT_MAX, $quantity) / 100) - 12) {
                self::unavailable();
            }
            return ['amount' => $price, 'precision' => $context->getComputingPrecision()];
        } catch (MlabFactoryApiException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            self::unavailable();
        } finally {
            [$context->customer, $context->cart, $context->currency, $context->country] = $previous;
            Product::flushPriceCache();
        }
    }

    private static function cents($amount)
    {
        return (int) round(Tools::ps_round($amount, 2) * 100);
    }

    private static function invalid($message)
    {
        throw new MlabFactoryApiException($message, 422, ['code' => 'invalid_necklace_configuration']);
    }

    private static function unavailable()
    {
        throw new MlabFactoryApiException('Necklace pricing unavailable.', 503, ['code' => 'necklace_pricing_unavailable']);
    }
}
