<?php
require_once __DIR__ . '/MlabFactoryApiException.php';
require_once __DIR__ . '/MlabFactoryConfigurator.php';

/** Validates harness selections and resolves the artisan's tariff band. */
class MlabFactoryHarnessQuote
{
    private const QUOTE_TTL_SECONDS = 900;

    // DZ-238: the amount depends on both the sum and the Biothane width.
    private const H_HARNESS_TARIFF = array(
        120 => array('band' => 'XS/S', 'amountEurCentsByWidthMm' => array(16 => 6500, 25 => 7300)),
        190 => array('band' => 'M/L', 'amountEurCentsByWidthMm' => array(16 => 7400, 25 => 8200)),
        260 => array('band' => 'XL/XXL', 'amountEurCentsByWidthMm' => array(16 => 8100, 25 => 9300)),
    );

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
        return $this->buildQuote($productId, $selection, time() + self::QUOTE_TTL_SECONDS);
    }

    public function verify($productId, array $selection)
    {
        $token = $selection['quoteToken'] ?? null;
        if (!is_string($token) || !preg_match('/\A([0-9]{1,12})\.[a-f0-9]{64}\z/', $token, $parts)
            || (int) $parts[1] <= time()) {
            self::invalidQuote();
        }

        $quote = $this->buildQuote($productId, $selection, (int) $parts[1]);
        if (!hash_equals($quote['token'], $token)) {
            self::invalidQuote();
        }

        return $quote;
    }

    private function buildQuote($productId, array $selection, $expiresAt)
    {
        $settings = $this->settings($productId);
        if (!self::isHarness($settings)) {
            self::invalid('The harness configurator is not active for this product.');
        }
        if (!defined('_COOKIE_KEY_') || !is_string(_COOKIE_KEY_) || _COOKIE_KEY_ === '') {
            self::pricingUnavailable();
        }
        $validated = self::validateSelection($settings['configurator_json'], $selection);
        $quote = array(
            'productId' => (int) $productId,
            'color' => $validated['color'],
            'measurements' => $validated['measurements'],
            'unit' => $validated['unit'],
            'totalCm' => $validated['tariff']['totalCm'],
            'band' => $validated['tariff']['band'],
            'biothaneWidthMm' => $validated['biothaneWidthMm'],
            'amountEurCents' => $validated['tariff']['amountEurCentsByWidthMm'][$validated['biothaneWidthMm']],
            'currency' => 'EUR',
        );
        $quote['amount'] = $quote['amountEurCents'] / 100;
        $quote['notes'] = self::notes($quote);
        $quote['expiresAt'] = gmdate('Y-m-d\TH:i:s\Z', $expiresAt);

        $signed = json_encode(array(
            'webserviceapi:h-harness-quote:v1',
            $this->shopId,
            hash('sha256', $settings['configurator_json']),
            $expiresAt,
            $quote,
        ), JSON_THROW_ON_ERROR);
        $quote['token'] = $expiresAt . '.' . hash_hmac('sha256', $signed, _COOKIE_KEY_);

        return $quote;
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
        return array(
            'color' => strtolower($color),
            'measurements' => $normalized,
            'unit' => 'cm',
            'biothaneWidthMm' => $configuration['pricing']['biothaneWidthMm'],
            'tariff' => self::resolveTariff($normalized),
        );
    }

    private static function resolveTariff(array $measurements)
    {
        $totalCm = array_sum($measurements);
        foreach (self::H_HARNESS_TARIFF as $maximumCm => $tariff) {
            // Four additions can leave a decimal sum just above an inclusive integer boundary.
            $tolerance = 4 * PHP_FLOAT_EPSILON * $maximumCm;
            if ($totalCm <= $maximumCm + $tolerance) {
                return array('totalCm' => $totalCm) + $tariff;
            }
        }

        throw new MlabFactoryApiException('The total exceeds the 260 cm harness tariff limit.', 422, array(
            'code' => 'harness_outside_tariff',
        ));
    }

    /** Canonical text for native cart and order customization. */
    public static function notes(array $selection)
    {
        $labels = array('neck' => 'Collo', 'torso' => 'Torace', 'chest' => 'Petto', 'length' => 'Dorso');
        $parts = array('Colore: ' . $selection['color']);
        foreach ($labels as $key => $label) {
            $parts[] = $label . ': ' . $selection['measurements'][$key] . ' ' . $selection['unit'];
        }
        if (isset($selection['band'], $selection['biothaneWidthMm'])) {
            $parts[] = 'Biothane: ' . $selection['biothaneWidthMm'] . ' mm';
            $parts[] = 'Fascia: ' . $selection['band'];
        }
        return 'Pettorina su misura — ' . implode('; ', $parts);
    }

    private static function invalid($message, $field = null)
    {
        throw new MlabFactoryApiException($message, 422, array('code' => 'invalid_harness_configuration', 'field' => $field));
    }

    private static function invalidQuote()
    {
        throw new MlabFactoryApiException('A valid harness quote is required.', 409, array('code' => 'harness_quote_invalid'));
    }

    public static function pricingUnavailable()
    {
        throw new MlabFactoryApiException('Pricing is not configured for this harness.', 503, array('code' => 'harness_pricing_unavailable'));
    }
}
