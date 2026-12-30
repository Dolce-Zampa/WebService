<?php

require_once __DIR__ . '/MlabNecklaceConfigurator.php';

/** Helpers for the per-product configurator payload stored by the module. */
class MlabFactoryConfigurator
{
    const TYPE_LEGACY = 'legacy';
    const TYPE_NECKLACE = MlabNecklaceConfigurator::TYPE;
    const TYPE_MADE_TO_MEASURE_HARNESS = 'made_to_measure_harness';

    public static function typeFromJson($json)
    {
        if (!is_string($json) || trim($json) === '') {
            return self::TYPE_LEGACY;
        }

        $configuration = json_decode($json);
        if (is_object($configuration)
            && isset($configuration->type)
            && in_array($configuration->type, [self::TYPE_MADE_TO_MEASURE_HARNESS, self::TYPE_NECKLACE], true)) {
            return $configuration->type;
        }

        return self::TYPE_LEGACY;
    }

    /** Add or remove the configurator discriminator without rewriting legacy JSON. */
    public static function withType($json, $type)
    {
        if (!is_string($json)) {
            throw new InvalidArgumentException('Configurator JSON must be a string.');
        }

        if ($type === self::TYPE_LEGACY) {
            if (trim($json) === '') {
                return $json;
            }

            $configuration = json_decode($json);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new InvalidArgumentException('Invalid configurator JSON: ' . json_last_error_msg());
            }
            if (is_object($configuration)
                && isset($configuration->type)
                && in_array($configuration->type, [self::TYPE_MADE_TO_MEASURE_HARNESS, self::TYPE_NECKLACE], true)) {
                unset($configuration->type);
                $encoded = json_encode($configuration, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if ($encoded === false) {
                    throw new InvalidArgumentException('Unable to encode configurator JSON.');
                }
                return $encoded;
            }

            return $json;
        }

        if (!in_array($type, [self::TYPE_MADE_TO_MEASURE_HARNESS, self::TYPE_NECKLACE], true)) {
            throw new InvalidArgumentException('Unsupported configurator type.');
        }

        if (trim($json) === '') {
            $configuration = new stdClass();
        } else {
            $configuration = json_decode($json);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new InvalidArgumentException('Invalid configurator JSON: ' . json_last_error_msg());
            }
            if (!is_object($configuration)) {
                throw new InvalidArgumentException('Configurator JSON must be an object.');
            }
            if (isset($configuration->type)
                && $configuration->type === $type) {
                return $json;
            }
        }

        $configuration->type = $type;
        $encoded = json_encode($configuration, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            throw new InvalidArgumentException('Unable to encode configurator JSON.');
        }

        return $encoded;
    }

    /**
     * Validate typed schemas only when enabled. Inactive products can
     * keep a draft JSON while product owners finish colors, measures or pricing.
     */
    public static function validateJson($json, $active = false)
    {
        if (!is_string($json)) {
            throw new InvalidArgumentException('Configurator JSON must be a string.');
        }

        if (trim($json) === '') {
            return;
        }

        $configuration = json_decode($json);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new InvalidArgumentException('Invalid configurator JSON: ' . json_last_error_msg());
        }

        if (!$active) {
            return;
        }
        if (self::typeFromJson($json) === self::TYPE_NECKLACE) {
            MlabNecklaceConfigurator::validate($configuration);
            return;
        }
        if (self::typeFromJson($json) !== self::TYPE_MADE_TO_MEASURE_HARNESS) {
            return;
        }

        if (!is_object($configuration)) {
            throw new InvalidArgumentException('Configurator JSON must be an object.');
        }

        self::validateColors($configuration);
        self::validateGuideImage($configuration);
        self::validateMeasurements($configuration);
        self::validatePricing($configuration);
    }

    public static function normalizeJson($json)
    {
        if (self::typeFromJson($json) !== self::TYPE_NECKLACE) {
            return $json;
        }
        $configuration = MlabNecklaceConfigurator::withDefaults(json_decode($json));
        return json_encode($configuration, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function validateColors($configuration)
    {
        if (!isset($configuration->colors) || !is_array($configuration->colors) || count($configuration->colors) === 0) {
            throw new InvalidArgumentException('An active harness configurator needs at least one color.');
        }

        $colors = array();
        foreach ($configuration->colors as $color) {
            if (!is_string($color) || !preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $color)) {
                throw new InvalidArgumentException('Harness colors must use the existing hexadecimal color format.');
            }
            $normalized = strtolower($color);
            if (in_array($normalized, $colors, true)) {
                throw new InvalidArgumentException('Harness colors must not contain duplicates.');
            }
            $colors[] = $normalized;
        }
    }

    private static function validateGuideImage($configuration)
    {
        if (!isset($configuration->guideImageUrl) || !is_string($configuration->guideImageUrl)) {
            throw new InvalidArgumentException('An active harness configurator needs a guideImageUrl.');
        }

        $image = trim($configuration->guideImageUrl);
        if ($image === '') {
            throw new InvalidArgumentException('An active harness configurator needs a guideImageUrl.');
        }

        if (strpos($image, '/') === 0) {
            if ($image === '/' || strpos($image, '//') === 0 || preg_match('/\s|\\\\/', $image)) {
                throw new InvalidArgumentException('guideImageUrl must be a valid root-relative path.');
            }
            return;
        }

        $parts = parse_url($image);
        if (!is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), array('http', 'https'), true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || preg_match('/\s|\\\\/', $image)
            || filter_var($image, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('guideImageUrl must be an HTTP(S) URL or a root-relative path.');
        }
    }

    private static function validateMeasurements($configuration)
    {
        if (!isset($configuration->unit)
            || !is_string($configuration->unit)
            || strtolower(trim($configuration->unit)) !== 'cm') {
            throw new InvalidArgumentException('Harness measurements must be configured in cm.');
        }

        if (!isset($configuration->measurements) || !is_object($configuration->measurements)) {
            throw new InvalidArgumentException('An active harness configurator needs measurement limits.');
        }

        foreach (array('neck', 'torso', 'chest', 'length') as $measurement) {
            if (!isset($configuration->measurements->{$measurement})
                || !is_object($configuration->measurements->{$measurement})) {
                throw new InvalidArgumentException('Missing measurement limits for ' . $measurement . '.');
            }

            $range = $configuration->measurements->{$measurement};
            foreach (array('min', 'max', 'step') as $key) {
                if (!isset($range->{$key}) || (!is_int($range->{$key}) && !is_float($range->{$key}))
                    || !is_finite((float) $range->{$key})) {
                    throw new InvalidArgumentException('Measurement ' . $measurement . ' needs numeric ' . $key . '.');
                }
            }

            if ($range->min <= 0 || $range->max <= $range->min || $range->step <= 0) {
                throw new InvalidArgumentException('Measurement ' . $measurement . ' needs positive, increasing limits and step.');
            }
        }
    }

    private static function validatePricing($configuration)
    {
        if (!isset($configuration->pricing)
            || !is_object($configuration->pricing)
            || !in_array($configuration->pricing->biothaneWidthMm ?? null, array(16, 25), true)) {
            throw new InvalidArgumentException('Harness pricing.biothaneWidthMm must be 16 or 25.');
        }
    }
}
