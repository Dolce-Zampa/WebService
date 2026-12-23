<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class HarnessQuoteModuleControllerTest extends TestCase
{
    #[DataProvider('productCases')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRealControllerUsesSupportedProductCombinationMethod(int $attributeCount, bool $validSelection, int $status, string $code): void
    {
        require __DIR__ . '/stubs/harness-quote-runtime.php';
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/controllers/front/harnessquote.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Product::$attributeCount = $attributeCount;
        $configuration = json_encode(['type' => 'made_to_measure_harness', 'colors' => ['#fff'],
            'guideImageUrl' => '/guide.png', 'unit' => 'cm', 'pricing' => ['pending' => true],
            'measurements' => array_fill_keys(['neck', 'torso', 'chest', 'length'], ['min' => 10, 'max' => 100, 'step' => 0.5])]);
        $module = new class($configuration, $attributeCount) {
            public $lookups = 0;
            public function __construct(private string $configuration, private int $attributeCount) {}
            public function getProductConfigurator($productId, $shopId) {
                TestCase::assertSame(0, $this->attributeCount, 'Combination products must stop before quoting.');
                TestCase::assertSame(42, $productId);
                TestCase::assertSame(3, $shopId);
                ++$this->lookups;
                return ['configurator_active' => true, 'configurator_json' => $this->configuration];
            }
        };
        $controller = new class extends webserviceapiharnessquoteModuleFrontController {
            public function invoke(array $payload) {
                $this->jsonPayload = $payload;
                return $this->handleRequest();
            }
        };
        $controller->context = (object) ['language' => (object) ['id' => 2], 'shop' => (object) ['id' => 3]];
        $controller->module = $module;
        $selection = $validSelection ? ['color' => '#fff', 'measurements' => ['neck' => 25, 'torso' => 35, 'chest' => 20, 'length' => 30]] : [];

        try {
            $controller->invoke($selection);
            self::fail('An unpriced quote was returned.');
        } catch (MlabFactoryApiException $error) {
            self::assertSame($status, $error->getStatusCode());
            self::assertSame($code, $error->getDetails()['code']);
        }
        self::assertSame([42, false, 2, 3], Product::$constructorArguments);
        self::assertSame($attributeCount > 0 ? 0 : 1, $module->lookups);
        self::assertFalse(method_exists(Product::class, 'hasCombinations'));
    }

    public static function productCases(): array
    {
        return [
            'simple product reaches tariff guard' => [0, true, 503, 'harness_pricing_unavailable'],
            'simple product validates selection' => [0, false, 422, 'invalid_harness_configuration'],
            'combination product stops before tariff lookup' => [2, false, 503, 'harness_pricing_unavailable'],
        ];
    }
}
