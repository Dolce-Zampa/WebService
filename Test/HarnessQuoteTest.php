<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../resources/prestashop-modules/webserviceapi/classes/MlabFactoryHarnessQuote.php';

final class HarnessQuoteTest extends TestCase
{
    // Synthetic validation fixtures; these are not an approved tariff or sizing chart.
    public static function configuration(int $width = 16): string
    {
        return json_encode(['type' => 'made_to_measure_harness', 'colors' => ['#FFF', '#123456'],
            'guideImageUrl' => '/guide.png', 'unit' => 'cm', 'pricing' => ['biothaneWidthMm' => $width],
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
        self::assertSame('Pettorina su misura — Colore: #fff; Collo: 25 cm; Torace: 35.5 cm; Petto: 20 cm; Dorso: 30 cm',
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

    #[DataProvider('tariffExamples')]
    public function testTariffUsesInclusiveMaximumAndFixedProductWidth(array $measurements, string $band, int $cents16, int $cents25): void
    {
        if (!defined('_COOKIE_KEY_')) {
            define('_COOKIE_KEY_', 'harness-test-only-key');
        }
        foreach ([16 => $cents16, 25 => $cents25] as $width => $expected) {
            $quotes = $this->quotes(['configurator_active' => true, 'configurator_json' => self::configuration($width)]);
            $input = ['color' => '#FFF', 'measurements' => $measurements, 'amount' => 0.01, 'biothaneWidthMm' => 99];
            $quote = $quotes->quote(42, $input);
            self::assertSame($width, $quote['biothaneWidthMm']);
            self::assertSame($expected, $quote['amountEurCents']);
            self::assertSame($band, $quote['band']);
            self::assertSame($quote, $quotes->verify(42, $input + ['quoteToken' => $quote['token']]));
        }
    }

    public static function tariffExamples(): array
    {
        return [
            '120 cm' => [['neck' => 30, 'torso' => 45, 'chest' => 25, 'length' => 20], 'XS/S', 6500, 7300],
            '120.5 cm' => [['neck' => 30, 'torso' => 45, 'chest' => 25, 'length' => 20.5], 'M/L', 7400, 8200],
            '178 cm artisan example' => [['neck' => 64, 'torso' => 80, 'chest' => 19, 'length' => 15], 'M/L', 7400, 8200],
            '190 cm' => [['neck' => 50, 'torso' => 70, 'chest' => 40, 'length' => 30], 'M/L', 7400, 8200],
            '190.5 cm' => [['neck' => 50, 'torso' => 70, 'chest' => 40, 'length' => 30.5], 'XL/XXL', 8100, 9300],
            '260 cm' => [['neck' => 70, 'torso' => 90, 'chest' => 60, 'length' => 40], 'XL/XXL', 8100, 9300],
        ];
    }

    public function testRejectsTotalAbove260EvenWhenEachMeasurementIsValid(): void
    {
        try {
            MlabFactoryHarnessQuote::validateSelection(self::configuration(), [
                'color' => '#fff', 'measurements' => ['neck' => 70, 'torso' => 90, 'chest' => 60, 'length' => 40.5],
            ]);
            self::fail('An out-of-tariff total was accepted.');
        } catch (MlabFactoryApiException $error) {
            self::assertSame(422, $error->getStatusCode());
            self::assertSame('harness_outside_tariff', $error->getDetails()['code']);
        }
    }

    public function testTokenIsBoundToCurrentProductColorMeasurementsAndWidth(): void
    {
        if (!defined('_COOKIE_KEY_')) {
            define('_COOKIE_KEY_', 'harness-test-only-key');
        }
        $pricing16 = $this->quotes(['configurator_active' => true, 'configurator_json' => self::configuration()]);
        $pricing25 = $this->quotes(['configurator_active' => true, 'configurator_json' => self::configuration(25)]);
        $original = self::selection();
        $token = $pricing16->quote(42, $original)['token'];
        $selection = $original + ['quoteToken' => $token];
        foreach ([
            [$pricing16, 43, $selection],
            [$pricing16, 42, array_replace($selection, ['color' => '#123456'])],
            [$pricing16, 42, array_replace($selection, ['measurements' => array_replace($original['measurements'], ['neck' => 26])])],
            [$pricing25, 42, $selection],
            [$pricing16, 42, array_replace($selection, ['quoteToken' => '1.' . substr($token, strpos($token, '.') + 1)])],
        ] as [$quotes, $productId, $input]) {
            try {
                $quotes->verify($productId, $input);
                self::fail('A stale or mismatched quote was accepted.');
            } catch (MlabFactoryApiException $error) {
                self::assertSame('harness_quote_invalid', $error->getDetails()['code']);
            }
        }
    }

    public function testIncompleteServerConfigurationFailsClosed(): void
    {
        $this->expectException(MlabFactoryApiException::class);
        $this->expectExceptionMessage('Pricing is not configured');
        MlabFactoryHarnessQuote::validateSelection('{"type":"made_to_measure_harness"}', self::selection());
    }

}
