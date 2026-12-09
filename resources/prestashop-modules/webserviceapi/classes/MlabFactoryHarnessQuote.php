<?php
require_once __DIR__ . '/MlabFactoryApiException.php';
require_once __DIR__ . '/MlabFactoryConfigurator.php';

/** Validates the server-owned harness configuration. No tariff is approved yet. */
class MlabFactoryHarnessQuote
{
    private $module;
    private $shopId;

    public function __construct($module, $shopId)
    {
        $this->module = $module;
        $this->shopId = (int) $shopId;
    }

    public static function isHarness($settings)
    {
        return !empty($settings['configurator_active'])
            && MlabFactoryConfigurator::typeFromJson($settings['configurator_json'] ?? '')
                === MlabFactoryConfigurator::TYPE_MADE_TO_MEASURE_HARNESS;
    }

    public function settings($productId)
    {
        return $this->module->getProductConfigurator((int) $productId, $this->shopId);
    }

    public function quote($productId, array $selection)
    {
        $settings = $this->settings($productId);
        if (!self::isHarness($settings)) {
            self::invalid('The harness configurator is not active for this product.');
        }
        self::validateSelection($settings['configurator_json'], $selection);
        // DZ-239 / DZ-243 must supply the tariff and its expected examples.
        // An arbitrary pricing object or a browser amount must never price a cart.
        self::pricingUnavailable();
    }

    public static function validateSelection($json, array $selection)
    {
        try {
            MlabFactoryConfigurator::validateJson($json, true);
        } catch (InvalidArgumentException $exception) {
            self::pricingUnavailable();
        }
        $configuration = json_decode($json, true);
        if (!is_array($configuration)
            || ($configuration['type'] ?? null) !== MlabFactoryConfigurator::TYPE_MADE_TO_MEASURE_HARNESS) {
            self::invalid('The harness configurator is not active for this product.');
        }
        $color = $selection['color'] ?? null;
        if (!is_string($color) || !in_array(strtolower($color), array_map('strtolower', $configuration['colors']), true)) {
            self::invalid('Select an available harness color.');
        }
        $measurements = $selection['measurements'] ?? null;
        if (!is_array($measurements) || count($measurements) !== 4) {
            self::invalid('All four harness measurements are required.');
        }
        $normalized = array();
        foreach (array('neck', 'torso', 'chest', 'length') as $key) {
            $value = $measurements[$key] ?? null;
            if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
                self::invalid('Harness measurements must be finite JSON numbers.', $key);
            }
            $range = $configuration['measurements'][$key];
            if ($value < $range['min'] || $value > $range['max']) {
                self::invalid('Harness measurement is outside its configured range.', $key);
            }
            $steps = ($value - $range['min']) / $range['step'];
            if (!is_finite($steps) || abs($steps - round($steps)) > 0.0000001) {
                self::invalid('Harness measurement does not match its configured step.', $key);
            }
            $normalized[$key] = $value;
        }
        return array('color' => strtolower($color), 'measurements' => $normalized, 'unit' => $configuration['unit']);
    }

    /** Canonical text to persist through MlabFactoryCartNotes once pricing is approved. */
    public static function notes(array $selection)
    {
        $labels = array('neck' => 'Collo', 'torso' => 'Torace', 'chest' => 'Petto', 'length' => 'Lunghezza');
        $parts = array('Colore: ' . $selection['color']);
        foreach ($labels as $key => $label) {
            $parts[] = $label . ': ' . $selection['measurements'][$key] . ' ' . $selection['unit'];
        }
        return 'Pettorina su misura — ' . implode('; ', $parts);
    }

    /** Run before cart/guest/address creation or replace_products deletes anything. */
    public function assertCartLinesAllowed(array $lines)
    {
        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue; // The cart controller retains its normal validation.
            }
            $settings = $this->settings((int) ($line['id_product'] ?? 0));
            $isHarness = self::isHarness($settings);
            if (!$isHarness) {
                if (array_key_exists('harness', $line)) {
                    self::invalid('This product does not have an active harness configurator.');
                }
                continue;
            }
            $quantity = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 0)));
            if ($quantity === false) {
                self::invalid('Harness quantity must be a non-negative integer.');
            }
            // Removing old rows must remain possible while the tariff is missing.
            if ($quantity === 0 || ($line['op'] ?? 'up') === 'down') {
                continue;
            }
            if (!isset($line['harness']) || !is_array($line['harness'])) {
                throw new MlabFactoryApiException('A valid harness quote is required.', 409, array('code' => 'harness_quote_invalid'));
            }
            self::validateSelection($settings['configurator_json'], $line['harness']);
            self::pricingUnavailable();
        }
    }

    public function assertOrderAllowed(array $products)
    {
        foreach ($products as $product) {
            if (self::isHarness($this->settings((int) $product['id_product']))) {
                self::pricingUnavailable();
            }
        }
    }

    private static function invalid($message, $field = null)
    {
        throw new MlabFactoryApiException($message, 422, array('code' => 'invalid_harness_configuration', 'field' => $field));
    }

    public static function pricingUnavailable()
    {
        throw new MlabFactoryApiException('Pricing is not configured for this harness.', 503, array('code' => 'harness_pricing_unavailable'));
    }
}
