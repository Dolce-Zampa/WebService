<?php
declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Entities\ProductEntity;
use PS\Webservice\Domain\Object\WebserviceConfig;
use PS\Webservice\Commands\ClearProductCacheCommand;
use PS\Webservice\Http\Controller\ConfigController;
use PS\Webservice\Http\Middleware\CachingMiddleware;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\Product;
use PS\Webservice\Service\RedisQueue;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Symfony\Component\Console\Command\Command;

final class ProductCacheTest extends TestCase
{
    protected function setUp(): void
    {
        $app = new Container();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        if ($socket = getenv('PRODUCT_CACHE_TEST_REDIS_SOCKET')) {
            $redis = new Predis\Client(['scheme' => 'unix', 'path' => $socket]);
            $redis->flushdb(); // This socket must belong to an isolated test Redis.
            $factory = new class($redis) implements Illuminate\Contracts\Redis\Factory {
                public function __construct(private Predis\Client $redis) {}
                public function connection($name = null) { return $this->redis; }
            };
            $store = new Illuminate\Cache\RedisStore($factory);
        } else {
            $store = new ArrayStore();
        }
        $app->instance('cache', new Repository($store));
        $database = new Illuminate\Database\Capsule\Manager();
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $database->setAsGlobal();
        $database->bootEloquent();
        $database->getConnection()->statement('CREATE TABLE webserviceapi_configurator (id_product INTEGER, id_shop INTEGER, active INTEGER, json TEXT)');
        $app->instance('log', new Psr\Log\NullLogger());
    }

    protected function tearDown(): void
    {
        Carbon\Carbon::setTestNow();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    private function http(?array $payload, int $calls = 1): HttpServiceInterface
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->method('getConfig')->willReturn(new WebserviceConfig('https://shop.test/api'));
        $http->expects($this->exactly($calls))->method('invoke')->willReturnSelf();
        if ($payload !== null) {
            $http->method('toArray')->willReturn($payload);
        }
        return $http;
    }

    public function test_configurator_reads_are_shop_scoped_and_refresh_after_invalidation(): void
    {
        $data = json_decode(file_get_contents(__DIR__ . '/stubs/product-entity.json'), true);
        $id = (int) $data['id'];
        $data['active'] = 1;
        $configuration = json_decode(file_get_contents(__DIR__ . '/../docs/examples/necklace-configurator.json'), true);
        unset($configuration['nameMaxLength']);
        $database = Illuminate\Database\Capsule\Manager::connection();
        $database->table('webserviceapi_configurator')->insert([
            ['id_product' => $id, 'id_shop' => 1, 'active' => 1, 'json' => '{"colors":["#FF0000"]}'],
            ['id_product' => $id, 'id_shop' => 2, 'active' => 1, 'json' => json_encode($configuration)],
        ]);
        $first = new Product($this->http(['products' => [$data]], 1));
        $http = $this->createMock(HttpServiceInterface::class);
        $config = new WebserviceConfig('https://shop.test/api');
        $config->addQueryParams(['id_shop' => 2]);
        $http->method('getConfig')->willReturn($config);
        $http->method('toArray')->willReturn(['products' => [$data]]);
        $http->expects($this->exactly(2))->method('invoke')->willReturnSelf();
        $second = new Product($http);
        self::assertSame(['colors' => ['#FF0000']], $first->getProductById($id)->toArray()['associations']['configurator']);
        $necklace = $second->getProductById($id)->toArray()['associations']['configurator'];
        self::assertSame('necklace', $necklace['type']);
        self::assertSame(20, $necklace['nameMaxLength']);
        self::assertSame(1.5, $necklace['charms'][1]['promotionalPriceEur']);
        self::assertSame($necklace, $second->getProductById($id)->toArray()['associations']['configurator']);
        // Refresh the same tag delivered by the module's clear-cache webhook.
        $database->table('webserviceapi_configurator')->where('id_product', $id)->where('id_shop', 2)->update(['active' => 0]);
        Product::invalidateCacheTags(['product:' . $id]);
        self::assertArrayNotHasKey('configurator', $second->getProductById($id)->toArray()['associations']);
        self::assertSame(['colors' => ['#FF0000']], \PS\Webservice\Domain\Models\PS\Products\ProductConfigurator::activeForShop($id, 1));
        self::assertNull(\PS\Webservice\Domain\Models\PS\Products\ProductConfigurator::activeForShop($id, 3));
    }

    public function test_catalog_response_cache_is_isolated_between_configured_shops(): void
    {
        $previousEnv = $_ENV['PS_SHOP_ID'] ?? null;
        $previousServer = $_SERVER['PS_SHOP_ID'] ?? null;
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/products');
        $handler = new class implements RequestHandlerInterface {
            public int $calls = 0;
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                ++$this->calls;
                $response = new Response();
                $response->getBody()->write(json_encode(['shop' => (int) env('PS_SHOP_ID', 1)]));
                return $response;
            }
        };
        try {
            // Dotenv populates both sources. env() reads $_SERVER first.
            $_ENV['PS_SHOP_ID'] = $_SERVER['PS_SHOP_ID'] = '1';
            $middleware = new CachingMiddleware('products');
            self::assertSame('{"shop":1}', (string) $middleware->process($request, $handler)->getBody());
            $_ENV['PS_SHOP_ID'] = $_SERVER['PS_SHOP_ID'] = '2';
            self::assertSame('{"shop":2}', (string) $middleware->process($request, $handler)->getBody());
            $_ENV['PS_SHOP_ID'] = $_SERVER['PS_SHOP_ID'] = '1';
            self::assertSame('HIT', $middleware->process($request, $handler)->getHeaderLine('X-Cache'));
            self::assertSame(2, $handler->calls);
        } finally {
            if ($previousEnv === null) unset($_ENV['PS_SHOP_ID']);
            else $_ENV['PS_SHOP_ID'] = $previousEnv;
            if ($previousServer === null) unset($_SERVER['PS_SHOP_ID']);
            else $_SERVER['PS_SHOP_ID'] = $previousServer;
        }
    }

    public function test_missing_slug_returns_null_without_caching_the_404(): void
    {
        $http = $this->http(null, 2);
        $http->method('failed')->willReturn(true);
        $http->method('getHttpCode')->willReturn(404);
        $service = new Product($http);
        self::assertNull($service->findProductIdBySlug('missing-product'));
        self::assertNull($service->findProductIdBySlug('missing-product'));
    }

    public function test_slug_lookup_does_not_hide_upstream_server_errors(): void
    {
        $http = $this->http(null);
        $http->method('failed')->willReturn(true);
        $http->method('getHttpCode')->willReturn(500);
        $this->expectException(\PS\Webservice\Service\PS\PrestashopConnectorException::class);
        (new Product($http))->findProductIdBySlug('some-product');
    }

    public function test_invalid_placeholder_slug_returns_404_without_a_catalog_lookup(): void
    {
        $products = $this->createMock(Product::class);
        $products->expects(self::never())->method('getProductDetail');
        $controller = new \PS\Webservice\Http\Controller\ProductController(
            $products,
            $this->createMock(\PS\Webservice\Service\Promotions\PromotionService::class),
            $this->createMock(\PS\Webservice\Service\ElkService::class),
            $this->createMock(\PS\Webservice\Service\OpenAIService::class)
        );
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/product/undefined');
        foreach (['undefined', 'null'] as $slug) {
            self::assertSame(404, $controller->productDetail($request, new Response(), ['slug' => $slug])->getStatusCode());
        }
    }

    public function test_listing_uses_cached_combination_without_more_prestashop_requests(): void
    {
        $data = json_decode(file_get_contents(__DIR__ . '/stubs/product-entity.json'), true);
        $data['id'] = 261;
        $data['associations']['categories'][] = ['id' => 17];
        $data['price'] = 50;
        $data['regular_price'] = '50.000000';
        $data['original_price'] = '50.000000';
        $data['id_default_combination'] = 2884;
        $data['associations']['combinations'] = [['id' => 2884, 'price' => '0', 'regular_price' => '25.000000', 'original_price' => '25.000000']];
        $http = $this->http(['products' => [$data]], 2);
        $service = $this->getMockBuilder(Product::class)->setConstructorArgs([$http])->onlyMethods(['getProductById'])->getMock();
        $service->expects($this->once())->method('getProductById')->willReturn(ProductEntity::fromSnapshot($data, $service, true));

        // The first category is cached before the detail exists.
        $this->assertArrayNotHasKey('listing_promotion', $service->getProductByCategory('17')->first()->toArray());
        $service->getCompleteProductById(261);
        $listing = $service->getProductByCategory('17')->first()->toArray();
        $this->assertSame(2884, $listing['listing_promotion']['combination_id']);
        $this->assertSame(50.0, $listing['listing_promotion']['regular_price']);
        $this->assertSame(25.0, $listing['listing_promotion']['sale_price']);
        $this->assertFalse($listing['listing_promotion']['multiple_combinations']);
    }

    public function test_listing_selects_lowest_discounted_combination_using_its_own_regular_price(): void
    {
        $promotion = \PS\Webservice\Service\PS\ListingPromotion::fromSnapshot([
            'price' => 50, 'id_default_combination' => 1,
            'associations' => ['combinations' => [
                ['id' => 1, 'original_price' => 50],
                ['id' => 2, 'price' => 10, 'regular_price' => 62, 'original_price' => 30],
                ['id' => 3, 'price' => -10, 'regular_price' => 40, 'original_price' => 20],
                ['id' => 4, 'price' => 5, 'original_price' => 10], // no trustworthy regular price
            ]],
        ]);
        $this->assertSame(3, $promotion['combination_id']);
        $this->assertSame(40.0, $promotion['regular_price']);
        $this->assertSame(20.0, $promotion['sale_price']);
        $this->assertTrue($promotion['multiple_combinations']);
        $this->assertNull(\PS\Webservice\Service\PS\ListingPromotion::fromSnapshot(['associations' => ['combinations' => [['id' => 2, 'price' => 5, 'original_price' => 10]]]]));
    }

    public function test_legacy_thurdra_uses_an_undiscounted_variant_with_the_same_impact(): void
    {
        $fixture = json_decode(file_get_contents(__DIR__ . '/product-245-legacy-pricing.json'), true);
        $promotions = array_fill_keys($fixture['promoted_ids'], ['start' => null, 'end' => null]);
        $this->assertTrue(\PS\Webservice\Service\PS\ListingPromotion::needsPromotionLookup($fixture));
        $this->assertNull(\PS\Webservice\Service\PS\ListingPromotion::fromSnapshot($fixture));
        $result = \PS\Webservice\Service\PS\ListingPromotion::fromSnapshot($fixture, $promotions);
        $this->assertSame(2357, $result['combination_id']);
        $this->assertSame(38.0, $result['regular_price']);
        $this->assertSame(25.0, $result['sale_price']);
        $this->assertTrue($result['multiple_combinations']);
    }

    public function test_legacy_comparison_does_not_use_another_promoted_variant_as_reference(): void
    {
        $fixture = ['id_default_combination' => 1, 'price' => 34, 'associations' => ['combinations' => [
            ['id' => 2, 'price' => '4', 'ecotax' => '0', 'original_price' => '25'],
            ['id' => 3, 'price' => '4', 'ecotax' => '0', 'original_price' => '28'],
        ]]];
        $promotions = [2 => ['start' => null, 'end' => null], 3 => ['start' => null, 'end' => null]];
        $this->assertNull(\PS\Webservice\Service\PS\ListingPromotion::fromSnapshot($fixture, $promotions));
    }

    public function test_category_reads_legacy_variant_promotion_with_one_batch_query(): void
    {
        $connection = Illuminate\Database\Capsule\Manager::connection();
        $connection->getSchemaBuilder()->create('specific_price', function ($table): void {
            $table->increments('id_specific_price');
            $table->integer('id_product');
            $table->integer('id_product_attribute')->default(0);
            $table->integer('id_cart')->default(0);
            $table->integer('id_customer')->default(0);
            $table->integer('from_quantity')->default(1);
            $table->decimal('reduction', 10, 2)->default(0);
            $table->decimal('price', 10, 2)->default(-1);
            $table->dateTime('from');
            $table->dateTime('to');
        });
        $fixture = json_decode(file_get_contents(__DIR__ . '/product-245-legacy-pricing.json'), true);
        foreach ($fixture['promoted_ids'] as $id) {
            $connection->table('specific_price')->insert([
                'id_product' => 245, 'id_product_attribute' => $id, 'reduction' => 0.5,
                'from' => '0000-00-00 00:00:00', 'to' => '0000-00-00 00:00:00',
            ]);
        }
        $data = json_decode(file_get_contents(__DIR__ . '/stubs/product-entity.json'), true);
        $data['id'] = 245;
        $service = $this->getMockBuilder(Product::class)->setConstructorArgs([$this->http(['products' => [$data]], 1)])->onlyMethods(['getProductById'])->getMock();
        $service->expects($this->once())->method('getProductById')->willReturn(ProductEntity::fromSnapshot($fixture, $service, true));
        $service->getCompleteProductById(245);
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $listing = $service->getProductByCategory('17')->first()->toArray();
        $queries = array_filter($connection->getQueryLog(), fn (array $entry) => str_contains($entry['query'], 'specific_price'));
        $this->assertCount(1, $queries);
        $this->assertSame(2357, $listing['listing_promotion']['combination_id']);
        $this->assertSame(38.0, $listing['listing_promotion']['regular_price']);
        $this->assertSame(25.0, $listing['listing_promotion']['sale_price']);
        $service->getProductByCategory('17');
        $this->assertCount(1, array_filter($connection->getQueryLog(), fn (array $entry) => str_contains($entry['query'], 'specific_price')));
    }

    public function test_filters_without_a_valid_category_do_not_call_prestashop(): void
    {
        $http = $this->http([], 0);
        $http->expects($this->never())->method('setUrl');
        $service = new Product($http);
        $this->assertNull($service->buildFiltersProducts(0));
        $this->assertNull($service->buildFiltersProducts(-1));
    }

    public function test_filters_with_a_category_still_call_prestashop(): void
    {
        $http = $this->http(['data' => ['filters' => []]]);
        $http->expects($this->once())->method('setUrl')->with('/filters?id_category=19');
        $this->assertNull((new Product($http))->buildFiltersProducts(19));
    }

    public function test_category_pages_are_cached_and_pagination_is_isolated(): void
    {
        $service = new Product($this->http(['products' => []], 2));
        $service->getProductByCategory('12', ['page' => 1]);
        $service->getProductByCategory('12', ['page' => 1]);
        $service->getProductByCategory('12', ['page' => 2]);
    }

    public function test_product_change_invalidates_only_affected_category_pages_and_their_data(): void
    {
        $db = Illuminate\Database\Capsule\Manager::connection();
        $db->statement('CREATE TABLE product_bundles (bundled_product_id INTEGER)');
        $db->statement('CREATE TABLE accessory (id_product_2 INTEGER)');
        $db->statement('CREATE TABLE pack (id_product_item INTEGER)');
        $service = new Product($this->http(['products' => []], 7));
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->exactly(7))->method('handle')->willReturnCallback(function ($request) use ($service) {
            $params = $request->getQueryParams();
            $service->getProductByCategory($params['category'], ['page' => $params['page'], 'limit' => 12]);
            return response(['page' => $params['page']]);
        });
        $queue = $this->createMock(RedisQueue::class);
        $queue->expects($this->exactly(2))->method('push');
        Facade::getFacadeApplication()->instance('queue-service', $queue);
        $factory = new ServerRequestFactory();
        $middleware = new CachingMiddleware('products');
        $requests = [];
        foreach ([['13|17', 1], ['13|17', 3], ['11', 1], ['32', 1]] as [$category, $page]) {
            $requests[] = $factory->createServerRequest('GET', '/api/products')->withQueryParams([
                'category' => $category, 'page' => $page, 'per_page' => 12, 'active' => 1,
            ]);
        }
        foreach ($requests as $request) {
            $this->assertSame('MISS', $middleware->process($request, $handler)->getHeaderLine('X-Cache'));
            $this->assertSame('HIT', $middleware->process($request, $handler)->getHeaderLine('X-Cache'));
        }
        $controller = (new ReflectionClass(ConfigController::class))->newInstanceWithoutConstructor();
        $webhook = $factory->createServerRequest('POST', '/api/webhooks/clear-cache')->withParsedBody([
            'category_context_complete' => true,
            'cache' => [['tags' => ['product:7']], ['category' => [17, 32]]],
        ]);
        $this->assertSame(200, $controller->clearCache($webhook, new Response(), [])->getStatusCode());
        $this->assertSame('MISS', $middleware->process($requests[0], $handler)->getHeaderLine('X-Cache'));
        $this->assertSame('MISS', $middleware->process($requests[1], $handler)->getHeaderLine('X-Cache'));
        $this->assertSame('HIT', $middleware->process($requests[2], $handler)->getHeaderLine('X-Cache'));
        $this->assertSame('MISS', $middleware->process($requests[3], $handler)->getHeaderLine('X-Cache'));
    }

    public function test_incomplete_category_context_invalidates_the_entire_catalog(): void
    {
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->exactly(2))->method('handle')->willReturn(response(['products' => []]));
        $queue = $this->createMock(RedisQueue::class);
        Facade::getFacadeApplication()->instance('queue-service', $queue);
        $factory = new ServerRequestFactory();
        $request = $factory->createServerRequest('GET', '/api/products')->withQueryParams(['category' => '11']);
        $middleware = new CachingMiddleware('products');
        $middleware->process($request, $handler);
        $this->assertSame('HIT', $middleware->process($request, $handler)->getHeaderLine('X-Cache'));
        $controller = (new ReflectionClass(ConfigController::class))->newInstanceWithoutConstructor();
        $clear = $factory->createServerRequest('POST', '/api/webhooks/clear-cache')->withParsedBody([
            'cache' => [['tags' => ['product:7']], ['category' => [17]]],
        ]);
        $controller->clearCache($clear, new Response(), []);
        $this->assertSame('MISS', $middleware->process($request, $handler)->getHeaderLine('X-Cache'));
    }

    public function test_dependent_bundle_keeps_the_conservative_catalog_invalidation(): void
    {
        $db = Illuminate\Database\Capsule\Manager::connection();
        $db->statement('CREATE TABLE product_bundles (bundled_product_id INTEGER)');
        $db->statement('CREATE TABLE accessory (id_product_2 INTEGER)');
        $db->statement('CREATE TABLE pack (id_product_item INTEGER)');
        $db->table('product_bundles')->insert(['bundled_product_id' => 7]);
        $factory = new ServerRequestFactory();
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->exactly(2))->method('handle')->willReturn(response(['products' => []]));
        Facade::getFacadeApplication()->instance('queue-service', $this->createMock(RedisQueue::class));
        $middleware = new CachingMiddleware('products');
        $request = $factory->createServerRequest('GET', '/api/products')->withQueryParams(['category' => '11']);
        $middleware->process($request, $handler);
        $this->assertSame('HIT', $middleware->process($request, $handler)->getHeaderLine('X-Cache'));
        $clear = $factory->createServerRequest('POST', '/api/webhooks/clear-cache')->withParsedBody([
            'category_context_complete' => true,
            'cache' => [['tags' => ['product:7']], ['category' => [17]]],
        ]);
        $controller = (new ReflectionClass(ConfigController::class))->newInstanceWithoutConstructor();
        $controller->clearCache($clear, new Response(), []);
        $this->assertSame('MISS', $middleware->process($request, $handler)->getHeaderLine('X-Cache'));
    }

    public function test_counts_are_cached_and_invalidated_by_catalog_tag(): void
    {
        $service = new Product($this->http(['products' => [['id' => 1]]], 2));
        $this->assertSame(1, $service->countProducts());
        $this->assertSame(1, $service->countProducts());
        Cache::tags(['product-catalog'])->flush();
        $this->assertSame(1, $service->countProducts());
    }

    public function test_upstream_result_is_not_cached_when_invalidated_during_load(): void
    {
        $http = $this->http(['products' => []], 2);
        $http->method('toArray')->willReturnCallback(function () {
            Cache::forever(Product::CACHE_REVISION, bin2hex(random_bytes(16)));
            Cache::tags(['product-catalog'])->flush();
            return ['products' => []];
        });
        $service = new Product($http);
        $service->countProducts();
        $service->countProducts();
    }

    public function test_slug_lookup_is_cached(): void
    {
        $service = new Product($this->http(['data' => ['id_product' => 7]]));
        $this->assertSame(7, $service->findProductIdBySlug('a-product'));
        $this->assertSame(7, $service->findProductIdBySlug('a-product'));
    }

    public function test_complete_snapshot_avoids_http_and_repeated_normalization(): void
    {
        $http = $this->http([], 0);
        $service = $this->getMockBuilder(Product::class)->setConstructorArgs([$http])->onlyMethods(['getProductById'])->getMock();
        $snapshot = ProductEntity::fromSnapshot(['id' => 7, 'price' => 122.0, 'associations' => ['combinations' => [['id' => 9]]]], $service, true);
        $service->expects($this->once())->method('getProductById')->with(7)->willReturn($snapshot);
        $first = $service->getCompleteProductById(7);
        $second = $service->getCompleteProductById(7);
        $this->assertSame(122.0, $second->withFeatures()->getPrice());
        $this->assertSame($first->toArray(), $second->toArray());
        $this->assertNotSame($first, $second);
    }

    public function test_complete_product_exposes_the_lowest_price_from_the_last_thirty_days(): void
    {
        $connection = Illuminate\Database\Capsule\Manager::connection();
        $connection->getSchemaBuilder()->create('fy8ie_product_price_history', function ($table) {
            $table->integer('id_product');
            $table->decimal('price', 10, 2);
            $table->date('date');
        });
        $connection->table('fy8ie_product_price_history')->insert([
            ['id_product' => 7, 'price' => 29.90, 'date' => Carbon\Carbon::today()->subDays(5)->toDateString()],
            ['id_product' => 7, 'price' => 24.90, 'date' => Carbon\Carbon::today()->subDays(20)->toDateString()],
            ['id_product' => 7, 'price' => 19.90, 'date' => Carbon\Carbon::today()->subDays(31)->toDateString()],
        ]);
        $http = $this->http([], 0);
        $service = $this->getMockBuilder(Product::class)->setConstructorArgs([$http])->onlyMethods(['getProductById'])->getMock();
        $service->method('getProductById')->willReturn(ProductEntity::fromSnapshot(['id' => 7, 'price' => 29.90, 'associations' => []], $service, true));

        $product = $service->getCompleteProductById(7);

        $this->assertSame(24.9, $product->toArray()['lowest_price_last_30_days']);
    }

    public function test_http_hit_preserves_response_body_and_webhook_invalidates_category(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/products');
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->exactly(2))->method('handle')->willReturn(response(['products' => [], 'pagination' => ['total' => 0]]));
        $middleware = new CachingMiddleware('products');
        $first = $middleware->process($request, $handler);
        $hit = $middleware->process($request, $handler);
        $this->assertSame('HIT', $hit->getHeaderLine('X-Cache'));
        $this->assertSame((string) $first->getBody(), (string) $hit->getBody());

        $queue = $this->createMock(RedisQueue::class);
        $queue->expects($this->exactly(2))->method('push');
        Facade::getFacadeApplication()->instance('queue-service', $queue);
        $controller = (new ReflectionClass(ConfigController::class))->newInstanceWithoutConstructor();
        $webhook = (new ServerRequestFactory())->createServerRequest('POST', '/api/webhooks/clear-cache')->withParsedBody(['cache' => [['tags' => ['product:7']]]]);
        $this->assertSame(200, $controller->clearCache($webhook, new Response(), [])->getStatusCode());
        $this->assertSame('MISS', $middleware->process($request, $handler)->getHeaderLine('X-Cache'));
    }

    public function test_clear_key_uses_received_tags(): void
    {
        Cache::tags(['custom'])->put(sha1('test-key'), 'value', 300);
        $controller = (new ReflectionClass(ConfigController::class))->newInstanceWithoutConstructor();
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/clear-cache')->withParsedBody(['cache' => [['tags' => ['custom'], 'key' => 'test-key']]]);
        $controller->clearCache($request, new Response(), []);
        $this->assertNull(Cache::tags(['custom'])->get(sha1('test-key')));
    }
    public function test_base_product_cache_does_not_repeat_http_or_vat(): void
    {
        $data = json_decode(file_get_contents(__DIR__ . '/stubs/product-entity.json'), true);
        $service = new Product($this->http(['products' => [$data]]));
        $first = $service->getProductById((int) $data['id']);
        $second = $service->getProductById((int) $data['id']);
        $this->assertSame((float) $data['price'], $first->getPrice());
        $this->assertSame($first->toArray(), $second->toArray());
        $this->assertNotSame($first, $second);
    }

    public function test_uses_upstream_tax_inclusive_regular_price_before_calculating_discount(): void
    {
        $data = json_decode(file_get_contents(__DIR__ . '/stubs/product-entity.json'), true);
        $data['price'] = '100.000000';
        $data['regular_price'] = '122.000000';
        $data['original_price'] = '109.800000';
        $http = $this->http(['products' => [$data]]);
        $http->expects($this->once())->method('setUrl')->with($this->callback(function (string $url): bool {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            return ($query['price']['regular_price'] ?? []) === ['use_tax' => '1', 'use_reduction' => '0']
                && ($query['price']['original_price'] ?? []) === ['use_tax' => '1', 'use_reduction' => '1'];
        }));
        $product = (new Product($http))->getProductById((int) $data['id']);
        $this->assertSame(122.0, $product->getPrice());
        $this->assertTrue($product->toArray()['on_sale']);
        $this->assertSame('109.800000', $product->toArray()['original_price']);
    }

    public function test_tax_exempt_base_price_is_not_increased_and_is_not_on_sale(): void
    {
        $data = json_decode(file_get_contents(__DIR__ . '/stubs/product-entity.json'), true);
        $data['price'] = '37.000000';
        $data['original_price'] = '37.000000';
        $data['id_tax_rules_group'] = 5;
        $service = new Product($this->http(['products' => [$data]]));
        $product = $service->getProductById((int) $data['id']);
        $this->assertSame(37.0, $product->getPrice());
        $this->assertFalse($product->toArray()['on_sale']);
        $this->assertSame('37.000000', $product->toArray()['original_price']);
    }

    public function test_inactive_product_is_not_cached_or_validated_as_an_incomplete_payload(): void
    {
        $data = json_decode(file_get_contents(__DIR__ . '/stubs/product-entity.json'), true);
        $data['id'] = 251;
        $data['active'] = 0;
        unset($data['description']);

        $http = $this->http(['products' => [$data]], 2);
        $service = new Product($http);

        $this->assertNull($service->getProductById(251));
        $this->assertNull($service->getProductById(251));
    }

    public function test_empty_upstream_payload_is_not_treated_as_an_inactive_product(): void
    {
        $service = new Product($this->http(['products' => []]));
        $this->expectExceptionMessage('Incomplete upstream product payload: 251');
        $service->getProductById(251);
    }

    public function test_active_product_can_be_loaded_without_optional_catalog_fields(): void
    {
        $data = json_decode(file_get_contents(__DIR__ . '/stubs/product-entity.json'), true);
        unset($data['reference'], $data['description'], $data['description_short'], $data['id_manufacturer'], $data['id_supplier'], $data['id_category_default']);
        $service = new Product($this->http(['products' => [$data]]));
        $this->assertSame((int) $data['id'], $service->getProductById((int) $data['id'])->getId());
    }

    public function test_unfiltered_category_keeps_all_products(): void
    {
        $first = json_decode(file_get_contents(__DIR__ . '/stubs/product-entity.json'), true);
        $second = $first;
        $second['id'] = 99;
        $second['name'] = 'Second product';
        $service = new Product($this->http(['products' => [$first, $second]]));
        $connection = Illuminate\Database\Capsule\Manager::connection();
        $connection->enableQueryLog();
        $firstLoad = $service->getProductByCategory('19');
        $queryCount = count($connection->getQueryLog());
        $cachedLoad = $service->getProductByCategory('19');
        $this->assertSame([25, 99], $cachedLoad->map(fn ($product) => $product->getId())->all());
        $this->assertSame($firstLoad->toArray(), $cachedLoad->toArray());
        $this->assertSame($queryCount, count($connection->getQueryLog()));
    }

    public function test_http_response_is_not_repopulated_after_webhook_during_load(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/products');
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->exactly(2))->method('handle')->willReturnCallback(function () {
            Cache::forever(Product::CACHE_REVISION, bin2hex(random_bytes(16)));
            Cache::tags(['product-catalog'])->flush();
            return response(['products' => []]);
        });
        $middleware = new CachingMiddleware('products');
        $middleware->process($request, $handler);
        $this->assertSame('MISS', $middleware->process($request, $handler)->getHeaderLine('X-Cache'));
    }

    public function test_product_and_slug_survive_a_day_without_api_reload(): void
    {
        $data = json_decode(file_get_contents(__DIR__ . '/stubs/product-entity.json'), true);
        $service = new Product($this->http(['products' => [$data]]));
        $first = $service->getProductById((int) $data['id']);
        Carbon\Carbon::setTestNow(Carbon\Carbon::now()->addDay());
        $this->assertSame($first->toArray(), $service->getProductById((int) $data['id'])->toArray());
        $this->assertSame((int) $data['id'], $service->findProductIdBySlug($data['link_rewrite']));
    }

    public function test_single_product_webhook_keeps_other_complete_snapshots(): void
    {
        $service = $this->getMockBuilder(Product::class)->setConstructorArgs([$this->http([], 0)])->onlyMethods(['getProductById'])->getMock();
        $service->expects($this->exactly(3))->method('getProductById')->willReturnCallback(fn (int $id) => ProductEntity::fromSnapshot(['id' => $id, 'price' => 122.0], $service, true));
        $service->getCompleteProductById(1);
        $service->getCompleteProductById(2);
        $queue = $this->createMock(RedisQueue::class);
        $queue->expects($this->exactly(2))->method('push');
        Facade::getFacadeApplication()->instance('queue-service', $queue);
        $controller = (new ReflectionClass(ConfigController::class))->newInstanceWithoutConstructor();
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/webhooks/clear-cache')->withParsedBody(['cache' => [['tags' => ['product:1']]]]);
        $controller->clearCache($request, new Response(), []);
        $this->assertFalse($service->hasCompleteProductCached(1));
        $this->assertTrue($service->hasCompleteProductCached(2));
        $service->getCompleteProductById(2);
        $service->getCompleteProductById(1);
        $this->assertTrue($service->hasCompleteProductCached(1));
    }

    public function test_changed_bundle_invalidates_only_dependent_snapshot(): void
    {
        $service = $this->getMockBuilder(Product::class)->setConstructorArgs([$this->http([], 0)])->onlyMethods(['getProductById'])->getMock();
        $service->expects($this->exactly(2))->method('getProductById')->willReturnCallback(fn () => ProductEntity::fromSnapshot(['id' => 1, 'price' => 122.0, 'bundles' => [['id' => 9]]], $service, true));
        $service->getCompleteProductById(1);
        $this->assertTrue($service->hasCompleteProductCached(1));
        Product::invalidateCacheTags(['product:9', 'product-catalog']);
        $this->assertFalse($service->hasCompleteProductCached(1));
        $service->getCompleteProductById(1);
        $this->assertTrue($service->hasCompleteProductCached(1));
    }

    public function test_warm_command_enqueues_only_missing_active_products_newest_first(): void
    {
        $db = Illuminate\Database\Capsule\Manager::connection();
        $db->statement('CREATE TABLE product (id_product INTEGER, active INTEGER)');
        $db->table('product')->insert([
            ['id_product' => 1, 'active' => 1], ['id_product' => 2, 'active' => 0],
            ['id_product' => 3, 'active' => 1], ['id_product' => 4, 'active' => 1],
        ]);
        $service = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods(['hasCompleteProductCached', 'reserveWarmup'])->getMock();
        $checked = [];
        $service->method('hasCompleteProductCached')->willReturnCallback(function (int $id) use (&$checked) { $checked[] = $id; return $id === 3; });
        $service->method('reserveWarmup')->willReturn(true);
        $queue = $this->createMock(RedisQueue::class);
        $queued = [];
        $queue->method('push')->willReturnCallback(function (string $name, array $payload) use (&$queued) {
            $this->assertSame(Product::WARM_QUEUE, $name);
            $queued[] = $payload['product_id'];
        });
        $command = new PS\Webservice\Commands\WarmProductCacheCommand($service, $queue);
        $tester = new Symfony\Component\Console\Tester\CommandTester($command);
        $this->assertSame(0, $tester->execute([]));
        $this->assertSame([4, 3, 1], $checked);
        $this->assertSame([4, 1], $queued);
    }

    public function test_warm_command_limit_applies_to_missing_products(): void
    {
        $db = Illuminate\Database\Capsule\Manager::connection();
        $db->statement('CREATE TABLE product (id_product INTEGER, active INTEGER)');
        $db->table('product')->insert([
            ['id_product' => 1, 'active' => 1], ['id_product' => 2, 'active' => 1], ['id_product' => 3, 'active' => 1],
        ]);
        $service = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods(['hasCompleteProductCached', 'reserveWarmup'])->getMock();
        $service->method('hasCompleteProductCached')->willReturnCallback(fn (int $id) => $id === 3);
        $service->method('reserveWarmup')->willReturn(true);
        $queue = $this->createMock(RedisQueue::class);
        $queue->expects($this->once())->method('push')->with(Product::WARM_QUEUE, ['product_id' => 2]);
        $tester = new Symfony\Component\Console\Tester\CommandTester(new PS\Webservice\Commands\WarmProductCacheCommand($service, $queue));
        $this->assertSame(0, $tester->execute(['--limit' => '1']));
    }

    public function test_pending_warm_jobs_are_deduplicated(): void
    {
        $service = new Product($this->http([], 0));
        $this->assertTrue($service->reserveWarmup(7));
        $this->assertFalse($service->reserveWarmup(7));
        $service->releaseWarmup(7);
        $this->assertTrue($service->reserveWarmup(7));
    }

    public function test_clear_product_cache_command_invalidates_only_the_requested_product_and_catalog(): void
    {
        Cache::tags(['product:7'])->forever('product-7', 'cached');
        Cache::tags(['product:8'])->forever('product-8', 'cached');
        $productSevenRevision = Product::revisionFor(['product:7']);
        $productEightRevision = Product::revisionFor(['product:8']);
        $catalogRevision = Product::revisionFor(['product-catalog']);

        $products = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCompleteProductById'])
            ->getMock();
        $products->expects($this->once())
            ->method('getCompleteProductById')
            ->with(7)
            ->willReturn(ProductEntity::fromSnapshot(['id' => 7, 'price' => 122.0], $products, true));
        $tester = new Symfony\Component\Console\Tester\CommandTester(new ClearProductCacheCommand($products));
        $this->assertSame(Command::SUCCESS, $tester->execute(['product-id' => '7']));

        $this->assertStringContainsString('rigenerata per il prodotto 7', $tester->getDisplay());
        $this->assertNull(Cache::tags(['product:7'])->get('product-7'));
        $this->assertSame('cached', Cache::tags(['product:8'])->get('product-8'));
        $this->assertNotSame($productSevenRevision, Product::revisionFor(['product:7']));
        $this->assertSame($productEightRevision, Product::revisionFor(['product:8']));
        $this->assertNotSame($catalogRevision, Product::revisionFor(['product-catalog']));
    }

    public function test_clear_product_cache_command_rejects_invalid_product_id(): void
    {
        $products = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCompleteProductById'])
            ->getMock();
        $products->expects($this->never())->method('getCompleteProductById');
        $tester = new Symfony\Component\Console\Tester\CommandTester(new ClearProductCacheCommand($products));

        $this->assertSame(Command::INVALID, $tester->execute(['product-id' => '0']));
        $this->assertStringContainsString('intero positivo', $tester->getDisplay());
    }
    public function test_webhook_invalidates_base_snapshot_and_old_slug(): void
    {
        $data = json_decode(file_get_contents(__DIR__ . '/stubs/product-entity.json'), true);
        $http = $this->http(null, 3);
        $http->method('toArray')->willReturnOnConsecutiveCalls(['products' => [$data]], ['data' => []], ['products' => [$data]]);
        $service = new Product($http);
        $id = (int) $data['id'];
        $service->getProductById($id);
        $this->assertSame($id, $service->findProductIdBySlug($data['link_rewrite']));
        $queue = $this->createMock(RedisQueue::class);
        Facade::getFacadeApplication()->instance('queue-service', $queue);
        $controller = (new ReflectionClass(ConfigController::class))->newInstanceWithoutConstructor();
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/webhooks/clear-cache')->withParsedBody(['cache' => [['tags' => ['product:' . $id]]]]);
        $controller->clearCache($request, new Response(), []);
        // An old slug now resolves through the upstream catalog, rather than its cached mapping.
        $this->assertNull($service->findProductIdBySlug($data['link_rewrite']));
        $this->assertSame($id, $service->getProductById($id)->getId());
    }
}
