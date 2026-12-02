<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../resources/prestashop-modules/webserviceapi/classes/MlabFactoryHarnessQuote.php';

final class HarnessQuoteTest extends TestCase
{
    // Synthetic validation fixtures; these are not an approved tariff or sizing chart.
    public static function configuration(): string
    {
        return json_encode(['type' => 'made_to_measure_harness', 'colors' => ['#FFF', '#123456'],
            'guideImageUrl' => '/guide.png', 'unit' => 'cm', 'pricing' => ['pending' => true],
            'measurements' => array_fill_keys(['neck', 'torso', 'chest', 'length'], ['min' => 10, 'max' => 100, 'step' => 0.5])]);
    }

    public static function selection(): array
    {
        return ['color' => '#fff', 'measurements' => ['neck' => 25, 'torso' => 35.5, 'chest' => 20, 'length' => 30]];
    }

    private function quotes(array $settings): MlabFactoryHarnessQuote
    {
        return new MlabFactoryHarnessQuote(new class($settings) {
            public function __construct(private array $settings) {}
            public function getProductConfigurator($productId, $shopId) {
                TestCase::assertSame(3, $shopId);
                return $this->settings;
            }
        }, 3);
    }

    public function testValidatesConfiguredValuesAndFormatsAllMeasurements(): void
    {
        $selection = MlabFactoryHarnessQuote::validateSelection(self::configuration(), self::selection());
        self::assertSame('#fff', $selection['color']);
        self::assertSame('Pettorina su misura — Colore: #fff; Collo: 25 cm; Torace: 35.5 cm; Petto: 20 cm; Lunghezza: 30 cm',
            MlabFactoryHarnessQuote::notes($selection));
    }

    #[DataProvider('invalidSelections')]
    public function testRejectsInvalidInput(array $selection): void
    {
        try {
            MlabFactoryHarnessQuote::validateSelection(self::configuration(), $selection);
            self::fail('Invalid input was accepted.');
        } catch (MlabFactoryApiException $error) {
            self::assertSame(422, $error->getStatusCode());
            self::assertSame('invalid_harness_configuration', $error->getDetails()['code']);
        }
    }

    public static function invalidSelections(): array
    {
        $selection = self::selection();
        $cases = [['measurements' => $selection['measurements']], array_replace($selection, ['color' => '#000']),
            array_replace($selection, ['measurements' => []])];
        foreach (['bad', '25', true, null, INF, NAN, 9.5, 100.5, 25.25] as $value) {
            $changed = $selection;
            $changed['measurements']['neck'] = $value;
            $cases[] = $changed;
        }
        $extra = $selection;
        $extra['measurements']['unknown'] = 1;
        $cases[] = $extra;
        return array_map(static fn ($value) => [$value], $cases);
    }

    public function testValidInputAndArbitraryPricingNeverReturnAnAmount(): void
    {
        $quotes = $this->quotes(['configurator_active' => true, 'configurator_json' => self::configuration()]);
        try {
            $quotes->quote(42, self::selection() + ['amount' => 0.01]);
            self::fail('A price was invented.');
        } catch (MlabFactoryApiException $error) {
            self::assertSame(503, $error->getStatusCode());
            self::assertSame('harness_pricing_unavailable', $error->getDetails()['code']);
        }
    }

    public function testIncompleteServerConfigurationFailsClosed(): void
    {
        $this->expectException(MlabFactoryApiException::class);
        $this->expectExceptionMessage('Pricing is not configured');
        MlabFactoryHarnessQuote::validateSelection('{"type":"made_to_measure_harness"}', self::selection());
    }

    public function testInactiveOrLegacyProductDoesNotAcceptHarnessFields(): void
    {
        $this->expectException(MlabFactoryApiException::class);
        $this->quotes(['configurator_active' => false, 'configurator_json' => self::configuration()])
            ->assertCartLinesAllowed([['id_product' => 42, 'quantity' => 1, 'harness' => self::selection()]]);
    }

    public function testActiveHarnessCannotBypassQuoteByOmittingMetadata(): void
    {
        try {
            $this->quotes(['configurator_active' => true, 'configurator_json' => self::configuration()])
                ->assertCartLinesAllowed([['id_product' => 42, 'quantity' => 1, 'notes' => 'Fake selection']]);
            self::fail('Catalog-price purchase was accepted.');
        } catch (MlabFactoryApiException $error) {
            self::assertSame(409, $error->getStatusCode());
            self::assertSame('harness_quote_invalid', $error->getDetails()['code']);
        }
    }

    public function testAllowsRemovingExistingHarnessAndLeavesLegacyRowsAlone(): void
    {
        $this->quotes(['configurator_active' => true, 'configurator_json' => self::configuration()])
            ->assertCartLinesAllowed([['id_product' => 42, 'quantity' => 1, 'op' => 'down']]);
        $this->quotes(['configurator_active' => true, 'configurator_json' => self::configuration()])
            ->assertCartLinesAllowed([['id_product' => 42, 'quantity' => 0]]);
        $this->quotes(['configurator_active' => true, 'configurator_json' => '{"colors":["#fff"]}'])
            ->assertCartLinesAllowed([['id_product' => 42, 'quantity' => 1]]);
        self::assertTrue(true);
    }

    public function testNegativeRemovalCannotIncreaseQuantityWithoutQuote(): void
    {
        $this->expectException(MlabFactoryApiException::class);
        $this->quotes(['configurator_active' => true, 'configurator_json' => self::configuration()])
            ->assertCartLinesAllowed([['id_product' => 42, 'quantity' => -1, 'op' => 'down']]);
    }

    public function testExistingHarnessRowsCannotFinalizeAtCatalogPrice(): void
    {
        $this->expectException(MlabFactoryApiException::class);
        $this->expectExceptionMessage('Pricing is not configured');
        $this->quotes(['configurator_active' => true, 'configurator_json' => self::configuration()])
            ->assertOrderAllowed([['id_product' => 42]]);
    }
}
