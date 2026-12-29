<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../resources/prestashop-modules/webserviceapi/classes/MlabNecklacePricing.php';

final class NecklacePricingTest extends TestCase
{
    private function catalog(): array
    {
        return [['id' => 'heart'], ['id' => 'paw', 'promotionalPriceEur' => 1.50]];
    }

    public function test_promoted_base_repetitions_and_quantity(): void
    {
        $quote = MlabNecklacePricing::quote($this->catalog(), ['heart', 'paw', 'heart', 'paw'], 2500, 3);
        self::assertSame(700, $quote['supplementCents']);
        self::assertSame(3200, $quote['unitTotalCents']);
        self::assertSame(9600, $quote['lineTotalCents']);
        self::assertSame([['id' => 'heart', 'quantity' => 2, 'unitPriceCents' => 200, 'totalCents' => 400],
            ['id' => 'paw', 'quantity' => 2, 'unitPriceCents' => 150, 'totalCents' => 300]], $quote['charms']);
    }

    public function test_same_count_has_different_prices_and_permutations_are_equivalent(): void
    {
        $regular = MlabNecklacePricing::quote($this->catalog(), ['heart', 'heart'], 2500);
        $promoted = MlabNecklacePricing::quote($this->catalog(), ['paw', 'paw'], 2500);
        self::assertSame(2900, $regular['lineTotalCents']);
        self::assertSame(2800, $promoted['lineTotalCents']);
        self::assertSame(MlabNecklacePricing::quote($this->catalog(), ['paw', 'heart'], 2500),
            MlabNecklacePricing::quote($this->catalog(), ['heart', 'paw'], 2500));
    }

    public function test_base_only_and_regular_pairs(): void
    {
        foreach ([0, 2, 4, 6] as $count) {
            $quote = MlabNecklacePricing::quote($this->catalog(), array_fill(0, $count, 'heart'), 2500);
            self::assertSame(2500 + 200 * $count, $quote['unitTotalCents']);
        }
        $free = MlabNecklacePricing::quote([['id' => 'free', 'promotionalPriceEur' => 0]], ['free', 'free'], 2500);
        self::assertSame(2500, $free['unitTotalCents']);
    }

    public static function invalidSelections(): array
    {
        return [[['heart']], [array_fill(0, 3, 'heart')], [array_fill(0, 5, 'heart')],
            [array_fill(0, 8, 'heart')], [['heart', 'missing']], [[['id' => 'heart', 'price' => 0], 'heart']],
            [['x' => 'heart', 'y' => 'heart']]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSelections')]
    public function test_invalid_selections_are_rejected(array $ids): void
    {
        $this->expectException(InvalidArgumentException::class);
        MlabNecklacePricing::quote($this->catalog(), $ids, 2500);
    }

    public static function invalidPrices(): array
    {
        return [[null], [true], [-1], ['1,50'], ['1.001'], [2.01], [INF], [NAN], ['1e0'], [[]]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPrices')]
    public function test_invalid_catalog_promotions_are_rejected($price): void
    {
        $this->expectException(InvalidArgumentException::class);
        MlabNecklacePricing::quote([['id' => 'paw', 'promotionalPriceEur' => $price]], [], 2500);
    }

    public function test_duplicate_catalog_ids_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MlabNecklacePricing::quote([['id' => 'paw'], ['id' => 'paw']], [], 2500);
    }

    public function test_cents_are_exact(): void
    {
        self::assertSame(150, MlabNecklacePricing::euroCents('1.50'));
        self::assertSame(1, MlabNecklacePricing::euroCents(0.01));
        $quote = MlabNecklacePricing::quote([['id' => 'paw', 'promotionalPriceEur' => 0.01]], array_fill(0, 6, 'paw'), 2500, 3);
        self::assertSame(7518, $quote['lineTotalCents']);
    }

    public static function invalidLineAmounts(): array
    {
        return [[-1, 1], [2500, 0], [2500, -1], [2500, 1000001], [PHP_INT_MAX, 2]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidLineAmounts')]
    public function test_invalid_line_amounts_are_rejected(int $base, int $quantity): void
    {
        $this->expectException(InvalidArgumentException::class);
        MlabNecklacePricing::quote($this->catalog(), ['heart', 'heart'], $base, $quantity);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_hook_isolates_native_rows_and_preserves_base_discount(): void
    {
        require __DIR__ . '/stubs/necklace-pricing-runtime.php';
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/webserviceapi.php';
        $module = (new ReflectionClass('webserviceapi'))->newInstanceWithoutConstructor();
        $cart = new Cart();
        MlabNecklacePriceImpact::save($cart, 10, 4, 101, $this->catalog(), ['heart', 'heart']);
        MlabNecklacePriceImpact::save($cart, 10, 4, 102, $this->catalog(), ['paw', 'paw']);
        self::assertSame(2, Product::$flushes);
        $price = 25.0; // 50% reduction of a 50 EUR base, already calculated by core.
        $params = ['id_shop' => 1, 'id_cart' => 20, 'id_product' => 10, 'id_product_attribute' => 4,
            'id_customization' => 101, 'use_tax' => true, 'only_reduc' => false, 'id_currency' => 1,
            'price' => &$price, 'address' => new stdClass(), 'context' => new stdClass(), 'quantity' => 3];
        $module->hookActionProductPriceCalculation($params);
        self::assertSame(29.0, $price); // supplement does not become 2 EUR under the 50% promotion.
        $price = 25.0;
        $params['id_customization'] = 102;
        $module->hookActionProductPriceCalculation($params);
        self::assertSame(28.0, $price);
        // Checkout and order callers receive the same unit price, then multiply quantities.
        self::assertSame(84.0, $price * $params['quantity']);
        foreach (['id_cart', 'id_shop', 'id_product', 'id_product_attribute', 'id_customization'] as $field) {
            $original = $params[$field]; $params[$field] = 999; $price = 25.0;
            $module->hookActionProductPriceCalculation($params);
            self::assertSame(25.0, $price, $field);
            $params[$field] = $original;
        }
        $price = 25.0; $params['only_reduc'] = true;
        $module->hookActionProductPriceCalculation($params);
        self::assertSame(25.0, $price);
        $params['only_reduc'] = false; $params['use_tax'] = false; $price = 20.0;
        $module->hookActionProductPriceCalculation($params);
        self::assertEqualsWithDelta(22.5, $price, 0.00001); // core tax double removes 20%.
        $params['use_tax'] = true; $params['id_currency'] = 2; $price = 25.0;
        $module->hookActionProductPriceCalculation($params);
        self::assertSame(31.0, $price); // core currency double converts EUR to currency #2 at 2x.
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_price_persistence_rejects_foreign_customization(): void
    {
        require __DIR__ . '/stubs/necklace-pricing-runtime.php';
        $this->expectException(MlabFactoryApiException::class);
        MlabNecklacePriceImpact::save(new Cart(), 10, 4, 999, $this->catalog(), ['heart', 'heart']);
    }
}
