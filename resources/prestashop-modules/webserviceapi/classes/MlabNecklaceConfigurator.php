<?php

require_once __DIR__ . '/MlabNecklacePricing.php';

/** Catalog schema only. Customer selections are validated by the quote API. */
final class MlabNecklaceConfigurator
{
    const TYPE = 'necklace';
    const DEFAULT_NAME_MAX_LENGTH = 20;

    public static function withDefaults($configuration)
    {
        if (!property_exists($configuration, 'nameMaxLength')) {
            $configuration->nameMaxLength = self::DEFAULT_NAME_MAX_LENGTH;
        }
        return $configuration;
    }

    public static function validate($configuration)
    {
        if (!isset($configuration->charms) || !is_array($configuration->charms) || !$configuration->charms) {
            throw new InvalidArgumentException('An active necklace needs a charm catalog.');
        }
        // Reuse the price contract, including duplicate IDs and invalid promotions.
        $catalog = [];
        foreach ($configuration->charms as $charm) {
            if (!is_object($charm) || !isset($charm->label) || !is_string($charm->label) || trim($charm->label) === '') {
                throw new InvalidArgumentException('Each charm needs a label.');
            }
            if (!isset($charm->image) || !self::validImage($charm->image)) {
                throw new InvalidArgumentException('Each charm needs an HTTP(S) image URL or a root-relative path.');
            }
            $catalog[] = get_object_vars($charm);
        }
        MlabNecklacePricing::quote($catalog, [], 0);
        self::validateChoices($configuration, 'tagShapes', ['bone', 'heart', 'round']);
        self::validateChoices($configuration, 'letteringTypes', ['silver', 'print', 'gold']);
        $limit = $configuration->nameMaxLength ?? self::DEFAULT_NAME_MAX_LENGTH;
        if ((property_exists($configuration, 'nameMaxLength') && $configuration->nameMaxLength === null)
            || !is_int($limit) || $limit < 1) {
            throw new InvalidArgumentException('nameMaxLength must be a positive integer.');
        }
        if (!isset($configuration->combinations) || !is_object($configuration->combinations)) {
            throw new InvalidArgumentException('A necklace needs combination IDs for 0, 2, 4 and 6 charms.');
        }
        $combinations = get_object_vars($configuration->combinations);
        $keys = array_keys($combinations);
        sort($keys);
        if ($keys !== [0, 2, 4, 6]) {
            throw new InvalidArgumentException('Combination mapping must contain exactly 0, 2, 4 and 6.');
        }
        foreach ($combinations as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new InvalidArgumentException('Combination IDs must be positive integers.');
            }
        }
        if (count(array_unique($combinations)) !== 4) {
            throw new InvalidArgumentException('Each charm count needs a distinct combination.');
        }
    }

    /** Native combination prices must be zero, since the hook applies the supplement. */
    public static function assertCombinations($configuration, $productId, $shopId)
    {
        $ids = array_values(get_object_vars($configuration->combinations));
        $rows = Db::getInstance()->executeS('SELECT pa.id_product_attribute, pas.price FROM `' . _DB_PREFIX_ . 'product_attribute` pa
            INNER JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` pas ON pas.id_product_attribute = pa.id_product_attribute
            WHERE pa.id_product = ' . (int) $productId . ' AND pas.id_shop = ' . (int) $shopId . '
            AND pa.id_product_attribute IN (' . implode(',', $ids) . ')');
        if (!is_array($rows) || count($rows) !== 4) {
            throw new InvalidArgumentException('Mapped combinations must belong to this product and shop.');
        }
        foreach ($rows as $row) {
            if (!in_array((int) $row['id_product_attribute'], $ids, true)
                || !is_numeric($row['price']) || (float) $row['price'] !== 0.0) {
                throw new InvalidArgumentException('Necklace combinations must have zero price impact.');
            }
        }
    }

    private static function validateChoices($configuration, $field, array $allowed)
    {
        if (!isset($configuration->{$field}) || !is_array($configuration->{$field}) || !$configuration->{$field}) {
            throw new InvalidArgumentException('A necklace needs ' . $field . '.');
        }
        $seen = [];
        foreach ($configuration->{$field} as $choice) {
            if (!is_object($choice) || !isset($choice->id, $choice->label)
                || !is_string($choice->id) || !in_array($choice->id, $allowed, true)
                || !is_string($choice->label) || trim($choice->label) === '' || in_array($choice->id, $seen, true)) {
                throw new InvalidArgumentException('Invalid or duplicate choice in ' . $field . '.');
            }
            $seen[] = $choice->id;
        }
    }

    private static function validImage($image)
    {
        if (!is_string($image) || $image === '' || preg_match('/[\x00-\x20\\\\]/', $image)) {
            return false;
        }
        if ($image[0] === '/') {
            return strlen($image) > 1 && strpos($image, '//') !== 0;
        }
        $parts = parse_url($image);
        return is_array($parts) && isset($parts['scheme'], $parts['host'])
            && in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            && !isset($parts['user']) && !isset($parts['pass']) && filter_var($image, FILTER_VALIDATE_URL) !== false;
    }
}
