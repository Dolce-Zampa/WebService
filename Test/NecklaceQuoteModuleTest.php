<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NecklaceQuoteModuleTest extends TestCase
{
    private $context;
    private $module;
    private function input(): array
    {
        return ['combinationId' => 102, 'charms' => ['heart', 'paw'], 'tagShape' => 'round', 'letteringType' => 'gold', 'name' => 'Fido'];
    }
    protected function setUp(): void
    {
        require __DIR__ . '/stubs/necklace-quote-runtime.php';
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/classes/MlabNecklaceQuote.php';
        $this->context = new Context();
        $this->module = new NecklaceQuoteModuleStub($this->context);
        $json = file_get_contents(__DIR__ . '/../docs/examples/necklace-configurator.json');
        Db::connection()->prepare('INSERT INTO ps_webserviceapi_configurator VALUES (10, 1, 1, ?)')->execute([$json]);
    }
    private function quote(?array $input = null): array
    {
        return (new MlabNecklaceQuote($this->module, $this->context))->quote(10, $input ?? $this->input());
    }

    public function test_native_discount_and_catalog_prices_produce_32_eur_without_writes(): void
    {
        $input = $this->input(); $input['charms'] = ['paw', 'heart', 'paw', 'heart']; $input['combinationId'] = 103;
        $quote = $this->quote($input);
        self::assertSame(2500, $quote['price']['baseCents']);
        self::assertSame(700, $quote['price']['supplementCents']);
        self::assertSame(3200, $quote['price']['lineTotalCents']);
        self::assertSame(['heart', 'heart', 'paw', 'paw'], $quote['selection']['charms']);
        self::assertSame([10, true, 103, 1, 0, 0, 1, 1, true, 0, 0, false, 0], Product::$calls[0]);
        self::assertSame(99, $this->context->customer->id);
        self::assertSame(99, $this->context->cart->id);
        self::assertSame(2, $this->context->currency->id);
        self::assertSame(2, $this->context->country->id);
        self::assertSame(1, (int) Db::connection()->query('SELECT COUNT(*) FROM ps_webserviceapi_configurator')->fetchColumn());
    }

    public function test_different_selections_same_count_and_quantity_promotions(): void
    {
        $input = $this->input(); $input['charms'] = ['heart', 'heart'];
        self::assertSame(2900, $this->quote($input)['price']['lineTotalCents']);
        $input['charms'] = ['paw', 'paw'];
        self::assertSame(2800, $this->quote($input)['price']['lineTotalCents']);
        $input['quantity'] = 3; // native core double has a 20 EUR quantity promotion
        self::assertSame(6900, $this->quote($input)['price']['lineTotalCents']);
        self::assertSame(3, Product::$calls[2][3]);
        $input['quantity'] = 1; $input['charms'] = []; $input['combinationId'] = 101;
        self::assertSame(2500, $this->quote($input)['price']['lineTotalCents']);
    }

    public function test_catalog_is_reloaded_and_cannot_be_substituted_by_the_client(): void
    {
        self::assertSame(350, $this->quote()['price']['supplementCents']);
        $config = json_decode(file_get_contents(__DIR__ . '/../docs/examples/necklace-configurator.json'), true);
        $config['charms'][1]['promotionalPriceEur'] = 0;
        Db::connection()->prepare('UPDATE ps_webserviceapi_configurator SET json = ? WHERE id_shop = 1')->execute([json_encode($config)]);
        self::assertSame(200, $this->quote()['price']['supplementCents']);
        $input = $this->input(); $input['price'] = 0;
        $this->expectException(MlabFactoryApiException::class);
        $this->quote($input);
    }

    public function test_disabled_other_shop_and_other_product_are_unavailable(): void
    {
        foreach (['UPDATE ps_webserviceapi_configurator SET active = 0',
            'UPDATE ps_webserviceapi_configurator SET active = 1, id_shop = 2',
            'UPDATE ps_webserviceapi_configurator SET id_shop = 1, id_product = 11'] as $sql) {
            Db::connection()->exec($sql);
            try { $this->quote(); self::fail('Unavailable catalog accepted.'); }
            catch (MlabFactoryApiException $error) { self::assertSame(409, $error->getStatusCode()); }
        }
        self::assertSame([], Product::$calls);
    }

    public function test_foreign_or_repriced_combination_is_rejected_after_catalog_activation(): void
    {
        foreach (['UPDATE ps_product_attribute SET id_product = 11 WHERE id_product_attribute = 102',
            'UPDATE ps_product_attribute SET id_product = 10; UPDATE ps_product_attribute_shop SET id_shop = 2 WHERE id_product_attribute = 102',
            "UPDATE ps_product_attribute_shop SET id_shop = 1, price = '4.000000' WHERE id_product_attribute = 102"] as $sql) {
            Db::connection()->exec($sql);
            try { $this->quote(); self::fail('Invalid combination accepted.'); }
            catch (MlabFactoryApiException $error) { self::assertSame(503, $error->getStatusCode()); }
        }
        self::assertSame([], Product::$calls);
    }

    public function test_context_is_restored_on_native_price_failure(): void
    {
        Product::$throw = true;
        try { $this->quote(); self::fail('Expected failure.'); }
        catch (MlabFactoryApiException $error) { self::assertSame(503, $error->getStatusCode()); }
        self::assertSame(99, $this->context->customer->id);
        self::assertSame(99, $this->context->cart->id);
        self::assertSame(2, $this->context->currency->id);
    }

    public function test_native_fractional_base_prices_are_not_rounded_before_multiplication(): void
    {
        Product::$base = 25.005;
        foreach ([Order::ROUND_ITEM, Order::ROUND_LINE, Order::ROUND_TOTAL] as $mode) {
            Configuration::$roundType = $mode;
            $input = $this->input(); $input['quantity'] = 2;
            $quote = $this->quote($input);
            self::assertSame(2851, $quote['price']['unitTotalCents']);
            self::assertSame(5701, $quote['price']['lineTotalCents']);
            self::assertSame(-1, $quote['price']['roundingAdjustmentCents']);
        }
    }

    public function test_module_controller_requires_post_and_valid_product(): void
    {
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/controllers/front/necklacequote.php';
        $controller = new webserviceapinecklacequoteModuleFrontController();
        $controller->module = $this->module; $controller->context = $this->context;
        $payload = new ReflectionProperty($controller, 'jsonPayload'); $payload->setValue($controller, $this->input());
        $handle = new ReflectionMethod($controller, 'handleRequest');
        $_SERVER['REQUEST_METHOD'] = 'POST'; Tools::$values = ['id_product' => '10'];
        self::assertSame(2850, $handle->invoke($controller)['price']['unitTotalCents']);
        Tools::$values = ['id_product' => '999'];
        try { $handle->invoke($controller); self::fail(); }
        catch (MlabFactoryApiException $error) { self::assertSame(404, $error->getStatusCode()); }
        $_SERVER['REQUEST_METHOD'] = 'GET';
        try { $handle->invoke($controller); self::fail(); }
        catch (MlabFactoryApiException $error) { self::assertSame(405, $error->getStatusCode()); }
    }
}
