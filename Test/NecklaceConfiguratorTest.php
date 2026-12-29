<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../resources/prestashop-modules/webserviceapi/classes/MlabFactoryConfigurator.php';

final class NecklaceConfiguratorTest extends TestCase
{
    private function configuration(): stdClass
    {
        return json_decode(file_get_contents(__DIR__ . '/../docs/examples/necklace-configurator.json'));
    }

    public function test_example_and_defaults_use_the_price_contract(): void
    {
        $config = $this->configuration();
        unset($config->nameMaxLength);
        $raw = json_encode($config);
        MlabFactoryConfigurator::validateJson($raw, true);
        $decoded = json_decode(MlabFactoryConfigurator::normalizeJson($raw), true);
        self::assertSame(20, $decoded['nameMaxLength']);
        self::assertSame(150, MlabNecklacePricing::quote($decoded['charms'], ['paw', 'heart'], 2500)['charms'][1]['unitPriceCents']);
        self::assertSame(['0', '2', '4', '6'], array_map('strval', array_keys($decoded['combinations'])));
        $config->nameMaxLength = 30;
        self::assertSame(30, json_decode(MlabFactoryConfigurator::normalizeJson(json_encode($config)))->nameMaxLength);
    }

    public function test_shop_context_is_explicit_and_positive(): void
    {
        $config = new \PS\Webservice\Domain\Object\WebserviceConfig('https://shop.test/api');
        self::assertSame(1, $config->getShopId());
        $config->addQueryParams(['id_shop' => 2]);
        self::assertSame(2, $config->getShopId());
        $config->addQueryParams(['id_shop' => 0]);
        $this->expectException(InvalidArgumentException::class);
        $config->getShopId();
    }

    public function test_type_switches_and_legacy_payloads_remain_compatible(): void
    {
        $legacy = " { \"colors\": [\"#FF00AA\", \"#AADDFF\"], \"extension\": true } ";
        self::assertSame($legacy, MlabFactoryConfigurator::withType($legacy, 'legacy'));
        self::assertSame($legacy, MlabFactoryConfigurator::normalizeJson($legacy));
        MlabFactoryConfigurator::validateJson($legacy, true);
        $necklace = MlabFactoryConfigurator::withType($legacy, 'necklace');
        self::assertSame('necklace', MlabFactoryConfigurator::typeFromJson($necklace));
        self::assertSame(json_decode($legacy, true)['colors'], json_decode($necklace, true)['colors']);
        self::assertArrayNotHasKey('type', json_decode(MlabFactoryConfigurator::withType($necklace, 'legacy'), true));
        self::assertSame('made_to_measure_harness', MlabFactoryConfigurator::typeFromJson(MlabFactoryConfigurator::withType($necklace, 'made_to_measure_harness')));
        self::assertSame('necklace', MlabFactoryConfigurator::typeFromJson(MlabFactoryConfigurator::withType('{}', 'necklace')));
    }

    public function test_harness_schema_is_still_validated(): void
    {
        $config = (object) ['type' => 'made_to_measure_harness', 'colors' => ['#ffffff'], 'guideImageUrl' => '/guide.png',
            'unit' => 'cm', 'measurements' => (object) [], 'pricing' => (object) ['biothaneWidthMm' => 16]];
        foreach (['neck', 'torso', 'chest', 'length'] as $name) {
            $config->measurements->{$name} = (object) ['min' => 1, 'max' => 20, 'step' => 0.5];
        }
        MlabFactoryConfigurator::validateJson(json_encode($config), true);
        $config->colors = ['invalid'];
        $this->expectException(InvalidArgumentException::class);
        MlabFactoryConfigurator::validateJson(json_encode($config), true);
    }

    public function test_disabled_schema_can_be_saved_as_a_draft_but_bad_json_cannot(): void
    {
        MlabFactoryConfigurator::validateJson('{"type":"necklace"}', false);
        $this->expectException(InvalidArgumentException::class);
        MlabFactoryConfigurator::validateJson('{', false);
    }

    public static function invalidCatalogs(): array
    {
        return [
            ['charms', []], ['charms', (object) ['a' => (object) ['id' => 'paw']]],
            ['charms.0.id', ''], ['charms.0.id', 1], ['charms.1.id', 'heart'],
            ['charms.0.label', ' '], ['charms.0.image', '//example.com/a.png'],
            ['charms.0.image', 'javascript:alert(1)'], ['charms.0.image', 'data:image/png;base64,abc'],
            ['charms.0.image', '/img/../bad image.png'], ['charms.0.image', 'https://user:pass@example.com/a.png'],
            ['charms.0.image', '/'], ['charms.0.image', "https://example.com\\a.png"],
            ['charms.1.promotionalPriceEur', null], ['charms.1.promotionalPriceEur', -1],
            ['charms.1.promotionalPriceEur', 2.01], ['charms.1.promotionalPriceEur', 1.001],
            ['tagShapes', []], ['tagShapes.0.id', 'unknown'], ['tagShapes.1.id', 'bone'],
            ['letteringTypes', []], ['letteringTypes.0.label', ' '], ['letteringTypes.0.id', 'engraved'],
            ['nameMaxLength', 0], ['nameMaxLength', -1], ['nameMaxLength', 1.5], ['nameMaxLength', '20'], ['nameMaxLength', null],
            ['combinations', []], ['combinations.2', 101], ['combinations.4', -1], ['combinations.6', '104'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidCatalogs')]
    public function test_invalid_active_catalogs_are_rejected(string $path, mixed $value): void
    {
        $config = $this->configuration();
        $target = &$config;
        foreach (explode('.', $path) as $key) {
            if (is_array($target)) $target = &$target[(int) $key];
            else $target = &$target->{$key};
        }
        $target = $value;
        $this->expectException(InvalidArgumentException::class);
        MlabFactoryConfigurator::validateJson(json_encode($config), true);
    }

    public function test_missing_and_additional_count_mappings_are_rejected(): void
    {
        foreach ([['0' => 101, '2' => 102], ['0' => 101, '2' => 102, '4' => 103, '6' => 104, '8' => 105]] as $mapping) {
            $config = $this->configuration(); $config->combinations = (object) $mapping;
            try {
                MlabFactoryConfigurator::validateJson(json_encode($config), true);
                self::fail('Invalid mapping accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('exactly', $exception->getMessage());
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_save_read_isolation_combination_ownership_and_cache_invalidation(): void
    {
        require __DIR__ . '/stubs/necklace-configurator-runtime.php';
        $module = new NecklaceConfiguratorModuleStub();
        $config = $this->configuration(); unset($config->nameMaxLength);
        $module->saveProductConfigurator(10, true, json_encode($config));
        self::assertCount(1, $module->invalidations);
        self::assertSame(20, json_decode($module->getProductConfigurator(10)['configurator_json'])->nameMaxLength);
        self::assertSame('necklace', $module->getProductConfiguratorFormData(10)['configurator_type']);
        $module->context->shop->id = 2;
        self::assertFalse($module->getProductConfigurator(10)['configurator_active']);
        self::assertSame('', $module->getProductConfigurator(10)['configurator_json']);
        $config->charms[1]->promotionalPriceEur = 1;
        $module->saveProductConfigurator(10, true, json_encode($config));
        self::assertSame(1, json_decode($module->getProductConfigurator(10)['configurator_json'])->charms[1]->promotionalPriceEur);
        $module->context->shop->id = 1;
        self::assertSame(1.5, json_decode($module->getProductConfigurator(10)['configurator_json'])->charms[1]->promotionalPriceEur);
        foreach ([301, 401, 501] as $start) {
            $invalid = clone $config;
            $invalid->combinations = (object) array_combine([0, 2, 4, 6], range($start, $start + 3));
            try {
                $module->saveProductConfigurator(10, true, json_encode($invalid));
                self::fail('Invalid combinations accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertCount(2, $module->invalidations);
                self::assertCount(2, Db::$saved);
            }
        }
        $module->saveProductConfigurator(10, false, '{"type":"necklace"}');
        self::assertFalse($module->getProductConfigurator(10)['configurator_active']);
        self::assertSame('necklace', $module->getProductConfiguratorFormData(10)['configurator_type']);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_activation_requires_a_single_shop(): void
    {
        require __DIR__ . '/stubs/necklace-configurator-runtime.php';
        Shop::$scope = Shop::CONTEXT_ALL;
        $module = new NecklaceConfiguratorModuleStub();
        $this->expectException(InvalidArgumentException::class);
        $module->saveProductConfigurator(10, true, json_encode($this->configuration()));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_activation_requires_the_native_price_hook_supported_by_the_contract(): void
    {
        define('_PS_VERSION_', '8.1.0');
        require __DIR__ . '/stubs/necklace-configurator-runtime.php';
        $module = new NecklaceConfiguratorModuleStub();
        $this->expectException(InvalidArgumentException::class);
        $module->saveProductConfigurator(10, true, json_encode($this->configuration()));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_module_slug_lookup_uses_the_current_shop_and_language(): void
    {
        require __DIR__ . '/stubs/necklace-configurator-runtime.php';
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/controllers/front/product.php';
        $module = new NecklaceConfiguratorModuleStub();
        $module->context->language = (object) ['id' => 1];
        $controller = new webserviceapiproductModuleFrontController();
        $controller->module = $module;
        $controller->context = $module->context;
        Tools::$values = ['by_slug' => 'collana'];
        Db::$saved['10:1'] = ['active' => 1, 'json' => json_encode($this->configuration())];
        Db::$saved['11:2'] = ['active' => 0, 'json' => '{"type":"necklace"}'];
        $read = new ReflectionMethod($controller, 'handleGetRequest');
        self::assertSame(10, $read->invoke($controller)['id_product']);
        self::assertTrue($read->invoke($controller)['configurator_active']);
        $module->context->shop->id = 2;
        self::assertSame(11, $read->invoke($controller)['id_product']);
        self::assertFalse($read->invoke($controller)['configurator_active']);
        $module->context->shop->id = 1;
        $module->context->language->id = 2;
        self::assertSame(12, $read->invoke($controller)['id_product']);
        $module->context->language->id = 3;
        $this->expectException(MlabFactoryApiException::class);
        $read->invoke($controller);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_both_product_form_save_paths_preserve_the_necklace_type(): void
    {
        require __DIR__ . '/stubs/necklace-configurator-runtime.php';
        $module = new NecklaceConfiguratorModuleStub();
        $data = ['configurator_type' => 'necklace', 'configurator_active' => true, 'configurator_json' => json_encode($this->configuration())];
        $module->hookActionAfterUpdateProductFormHandler(['id' => 10, 'form_data' => ['webserviceapi_configurator' => $data]]);
        self::assertSame('necklace', $module->getProductConfiguratorFormData(10)['configurator_type']);
        $legacyConfig = $this->configuration();
        $legacyConfig->combinations = (object) ['0' => 201, '2' => 202, '4' => 203, '6' => 204];
        Tools::$values = ['webserviceapi_configurator_type' => 'necklace', 'webserviceapi_configurator_active' => 1,
            'webserviceapi_configurator_json' => json_encode($legacyConfig)];
        $module->hookActionObjectProductAddBefore(['object' => new Product(11)]);
        $module->hookActionObjectProductAddAfter(['object' => new Product(11)]);
        self::assertSame('necklace', $module->getProductConfiguratorFormData(11)['configurator_type']);
        self::assertNotEmpty($module->invalidations);
    }
}
