<?php
declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\AdminApi\AccessTokenManager;
use PS\Webservice\Service\AdminApi\AdminApiClient;
use PS\Webservice\Service\AdminApi\AdminApiConfig;
use PS\Webservice\Service\AdminApi\AdminApiOperation;
use PS\Webservice\Service\AdminApi\AdminApiPaginator;
use PS\Webservice\Service\AdminApi\CategoryListAdminApiAdapter;
use PS\Webservice\Service\AdminApi\TransportSelector;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\Category;

final class CategoryListMigrationTest extends TestCase
{
    /** @var bool */
    private bool $hadBaseUrl = false;
    /** @var mixed */
    private mixed $previousBaseUrl = null;

    protected function setUp(): void
    {
        $app = new Container();
        Facade::clearResolvedInstances();
        $app->instance('cache', new Repository(new ArrayStore()));
        $app->instance('log', new Psr\Log\NullLogger());
        Facade::setFacadeApplication($app);
        Cache::flush();

        $this->hadBaseUrl = array_key_exists('PS_BASE_URL', $_ENV);
        $this->previousBaseUrl = $_ENV['PS_BASE_URL'] ?? null;

        $key = 'ps-admin-api:token:' . hash('sha256', 'https://shop.test|cid|category_read|it-IT|');
        Cache::put($key, [
            'token' => 'tok-1',
            'expiresAt' => time() + 3600,
            'refreshAt' => time() + 3000,
            'scope' => 'category_read',
        ], 3000);
    }

    protected function tearDown(): void
    {
        if ($this->hadBaseUrl) {
            $_ENV['PS_BASE_URL'] = $this->previousBaseUrl;
        } else {
            unset($_ENV['PS_BASE_URL']);
        }
        Cache::flush();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    private function config(array $enabledOperations = ['categories.list']): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'category_read', 'it-IT', null, 30, 5, $enabledOperations);
    }

    /**
     * @param array<int, mixed> $responses
     * @param array<int, array<string, mixed>> $history
     */
    private function makeAdapter(array $responses, array &$history, AdminApiConfig $config): CategoryListAdminApiAdapter
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($history));
        $http = new Client(['handler' => $handler]);
        $client = new AdminApiClient($config, $http, new AccessTokenManager($config, $http));
        return new CategoryListAdminApiAdapter($client, $config, new AdminApiPaginator($client));
    }

    private function legacyHttp(string $expectedUrl = '/categories?display=full'): HttpServiceInterface
    {
        $httpService = $this->createMock(HttpServiceInterface::class);
        $httpService->expects($this->once())
            ->method('setUrl')
            ->with($expectedUrl);
        $httpService->expects($this->once())
            ->method('invoke')
            ->with('GET')
            ->willReturn($httpService);
        $httpService->expects($this->once())
            ->method('failed')
            ->willReturn(false);
        $httpService->expects($this->once())
            ->method('toArray')
            ->willReturn([
                'categories' => [
                    [
                        'id' => '12',
                        'id_parent' => '2',
                        'name' => [
                            ['id' => '1', 'value' => 'Cani'],
                        ],
                        'link_rewrite' => [
                            ['id' => '1', 'value' => 'cani'],
                        ],
                        'description' => [
                            ['id' => '1', 'value' => '<p>Tutto per i cani</p>'],
                        ],
                        'additional_description' => [
                            ['id' => '1', 'value' => 'Promo cani'],
                        ],
                        'meta_title' => [
                            ['id' => '1', 'value' => 'Categoria Cani'],
                        ],
                        'meta_description' => [
                            ['id' => '1', 'value' => 'Acquista prodotti per cani'],
                        ],
                        'meta_keywords' => [
                            ['id' => '1', 'value' => 'cani,pet'],
                        ],
                        'active' => '1',
                        'position' => '4',
                        'is_root_category' => '0',
                        'date_add' => '2024-01-01 00:00:00',
                        'date_upd' => '2024-01-02 00:00:00',
                        'associations' => [
                            'products' => [
                                ['id' => '99'],
                            ],
                        ],
                    ],
                ],
            ]);
        return $httpService;
    }

    public function test_enabled_selector_uses_admin_api_adapter_and_never_legacy_http(): void
    {
        $_ENV['PS_BASE_URL'] = 'shop.test';
        $config = $this->config(['categories.list']);
        $selector = new TransportSelector($config);
        self::assertTrue($selector->usesAdminApi(AdminApiOperation::CategoriesList));

        $history = [];
        $adapter = $this->makeAdapter([
            new Response(200, [], json_encode([
                'items' => [
                    ['categoryId' => 12, 'enabled' => true, 'name' => 'Cani'],
                ],
                'totalItems' => 1,
            ])),
            new Response(200, [], json_encode([
                'categoryId' => 12,
                'enabled' => true,
                'names' => ['it-IT' => 'Cani', 'en-US' => 'Dogs'],
                'descriptions' => ['it-IT' => '<p>Tutto per i cani</p>'],
                'additionalDescriptions' => ['it-IT' => 'Promo cani'],
                'linkRewrites' => ['it-IT' => 'cani'],
                'metaTitles' => ['it-IT' => 'Categoria Cani'],
                'metaDescriptions' => ['it-IT' => 'Acquista prodotti per cani'],
                'position' => 4,
                'parentCategoryId' => 2,
            ])),
        ], $history, $config);

        $httpLegacy = $this->createMock(HttpServiceInterface::class);
        $httpLegacy->expects($this->never())->method('setUrl');
        $httpLegacy->expects($this->never())->method('invoke');

        $category = new Category($httpLegacy, $selector, null, $adapter);
        $result = $category->categoriesList(['display' => 'full']);

        self::assertInstanceOf(Collection::class, $result);
        self::assertCount(1, $result);
        self::assertSame([
            'id' => 12,
            'parent_id' => 2,
            'name' => 'Cani',
            'url' => 'https://shop.test/12-cani',
            'slug' => 'cani',
            'short_description' => 'Promo cani',
            'description' => '<p>Tutto per i cani</p>',
            'title' => 'Categoria Cani',
            'meta_title' => 'Categoria Cani',
            'meta_description' => 'Acquista prodotti per cani',
            'meta_keywords' => '',
            'active' => true,
            'position' => 4,
            'is_root_category' => false,
            'date_add' => '',
            'date_upd' => '',
            'associations' => [],
        ], $result->first());

        self::assertCount(2, $history);
        self::assertSame(
            ['/admin-api/categories', '/admin-api/categories/12'],
            array_map(static fn (array $entry): string => $entry['request']->getUri()->getPath(), $history)
        );
    }

    public function test_disabled_selector_keeps_legacy_http_and_never_calls_admin_api(): void
    {
        $_ENV['PS_BASE_URL'] = 'shop.test';
        $config = $this->config([]);
        $selector = new TransportSelector($config);
        self::assertFalse($selector->usesAdminApi(AdminApiOperation::CategoriesList));

        $history = [];
        $adapter = $this->makeAdapter([], $history, $config);

        $category = new Category($this->legacyHttp('/categories?display=full'), $selector, null, $adapter);
        $result = $category->categoriesList(['display' => 'full']);

        self::assertInstanceOf(Collection::class, $result);
        self::assertCount(1, $result);
        self::assertSame([
            'id' => 12,
            'parent_id' => 2,
            'name' => 'Cani',
            'url' => 'https://shop.test/12-cani',
            'slug' => 'cani',
            'short_description' => 'Promo cani',
            'description' => '<p>Tutto per i cani</p>',
            'title' => 'Categoria Cani',
            'meta_title' => 'Categoria Cani',
            'meta_description' => 'Acquista prodotti per cani',
            'meta_keywords' => 'cani,pet',
            'active' => true,
            'position' => 4,
            'is_root_category' => false,
            'date_add' => '2024-01-01 00:00:00',
            'date_upd' => '2024-01-02 00:00:00',
            'associations' => [
                'products' => [
                    ['id' => '99'],
                ],
            ],
        ], $result->first());
        self::assertCount(0, $history);
    }

    public function test_category_constructed_with_only_legacy_http_still_works(): void
    {
        $_ENV['PS_BASE_URL'] = 'shop.test';
        $category = new Category($this->legacyHttp('/categories?display=full'));

        $result = $category->categoriesList(['display' => 'full']);

        self::assertInstanceOf(Collection::class, $result);
        self::assertCount(1, $result);
        $first = $result->first();
        self::assertSame(12, $first['id']);
        self::assertSame('Cani', $first['name']);
        self::assertSame('https://shop.test/12-cani', $first['url']);
    }
}
