<?php

declare(strict_types=1);

/** Server-side EUR pricing shared by quote validation and cart persistence. */
final class MlabNecklacePricing
{
    public const REGULAR_CHARM_CENTS = 200;

    /**
     * Prices come only from the product/shop catalog, never from the selection.
     * @param array<mixed> $catalog
     * @param array<mixed> $charmIds
     * @return array{currency: string, baseCents: int, charmCount: int, charms: list<array{id: string, quantity: int, unitPriceCents: int, totalCents: int}>, supplementCents: int, unitTotalCents: int, quantity: int, lineTotalCents: int}
     */
    public static function quote(array $catalog, array $charmIds, int $baseCents, int $quantity = 1): array
    {
        if ($baseCents < 0 || $quantity < 1 || $quantity > 1000000) {
            throw new InvalidArgumentException('Invalid base price or line quantity.');
        }
        if (!array_is_list($catalog) || !array_is_list($charmIds) || !in_array(count($charmIds), [0, 2, 4, 6], true)) {
            throw new InvalidArgumentException('Select 0, 2, 4 or 6 charm IDs.');
        }
        $prices = [];
        foreach ($catalog as $charm) {
            if (!is_array($charm) || !isset($charm['id']) || !is_string($charm['id']) || trim($charm['id']) === '') {
                throw new InvalidArgumentException('Every charm needs a stable string ID.');
            }
            $key = 'id:' . $charm['id'];
            if (isset($prices[$key])) {
                throw new InvalidArgumentException('Duplicate charm ID.');
            }
            $price = self::REGULAR_CHARM_CENTS;
            if (array_key_exists('promotionalPriceEur', $charm)) {
                $price = self::euroCents($charm['promotionalPriceEur']);
                if ($price > self::REGULAR_CHARM_CENTS) {
                    throw new InvalidArgumentException('A promotional charm price cannot exceed 2 EUR.');
                }
            }
            $prices[$key] = $price;
        }
        $counts = [];
        foreach ($charmIds as $id) {
            if (!is_string($id) || !isset($prices['id:' . $id])) {
                throw new InvalidArgumentException('Unknown charm ID.');
            }
            $counts['id:' . $id] = ($counts['id:' . $id] ?? 0) + 1;
        }
        ksort($counts, SORT_STRING);
        $lines = [];
        $supplement = 0;
        foreach ($counts as $key => $count) {
            $amount = $prices[$key] * $count;
            $supplement += $amount;
            $lines[] = ['id' => substr($key, 3), 'quantity' => $count, 'unitPriceCents' => $prices[$key], 'totalCents' => $amount];
        }
        if ($baseCents > intdiv(PHP_INT_MAX, $quantity) - $supplement) {
            throw new InvalidArgumentException('Line total is too large.');
        }
        return [
            'currency' => 'EUR', 'baseCents' => $baseCents, 'charmCount' => count($charmIds),
            'charms' => $lines, 'supplementCents' => $supplement,
            'unitTotalCents' => $baseCents + $supplement, 'quantity' => $quantity,
            'lineTotalCents' => ($baseCents + $supplement) * $quantity,
        ];
    }

    /** Reject sub-cent values rather than silently rounding catalog mistakes. */
    public static function euroCents(mixed $value): int
    {
        if ((!is_int($value) && !is_float($value) && !is_string($value))
            || (is_float($value) && !is_finite($value))
            || !preg_match('/^(0|[1-9][0-9]{0,6})(?:\.([0-9]{1,2}))?$/D', (string) $value, $matches)) {
            throw new InvalidArgumentException('EUR prices must be non-negative with at most two decimals.');
        }
        return (int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }
}
