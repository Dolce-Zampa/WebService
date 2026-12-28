<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

/** Picks a localized string from Admin API multilang maps (e.g. names[it-IT]). */
final class LocalizedValue
{
    /**
     * Exact locale first, then fallback locale, then the first non-empty string value.
     *
     * @param array<mixed> $values
     */
    public static function pick(array $values, string $locale, ?string $fallbackLocale = null): ?string
    {
        foreach ([$locale, $fallbackLocale] as $candidate) {
            if ($candidate !== null && isset($values[$candidate]) && is_string($values[$candidate])) {
                $value = trim($values[$candidate]);
                if ($value !== '') {
                    return $value;
                }
            }
        }
        foreach ($values as $value) {
            if (is_string($value)) {
                $value = trim($value);
                if ($value !== '') {
                    return $value;
                }
            }
        }
        return null;
    }

    /**
     * Supports ['names' => ['it-IT' => ...]] (map keyed by field) and flattened
     * locale maps such as names[it-IT] passed directly as $map.
     *
     * @param array<mixed> $map
     */
    public static function pickFrom(array $map, string $key, string $locale, ?string $fallbackLocale = null): ?string
    {
        $values = $map[$key] ?? null;
        if (is_array($values)) {
            return self::pick($values, $locale, $fallbackLocale);
        }
        if (is_string($values)) {
            $value = trim($values);
            return $value !== '' ? $value : null;
        }
        foreach ([$key . '[' . $locale . ']', $fallbackLocale !== null ? $key . '[' . $fallbackLocale . ']' : null] as $flatKey) {
            if ($flatKey !== null && isset($map[$flatKey]) && is_string($map[$flatKey])) {
                $value = trim($map[$flatKey]);
                if ($value !== '') {
                    return $value;
                }
            }
        }
        $prefix = $key . '[';
        foreach ($map as $mapKey => $mapValue) {
            if (is_string($mapKey) && str_starts_with($mapKey, $prefix) && is_string($mapValue)) {
                $value = trim($mapValue);
                if ($value !== '') {
                    return $value;
                }
            }
        }
        if (array_key_exists($locale, $map) || ($fallbackLocale !== null && array_key_exists($fallbackLocale, $map))) {
            return self::pick($map, $locale, $fallbackLocale);
        }
        return null;
    }
}