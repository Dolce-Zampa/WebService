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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\AdminApi\AccessTokenManager;
use PS\Webservice\Service\AdminApi\AdminApiClient;
use PS\Webservice\Service\AdminApi\AdminApiConfig;
use PS\Webservice\Service\AdminApi\AdminApiException;
use PS\Webservice\Service\AdminApi\AdminApiOperation;
use PS\Webservice\Service\AdminApi\AdminApiPaginator;
use PS\Webservice\Service\AdminApi\AdminApiResponse;
use PS\Webservice\Service\AdminApi\CategoryListAdminApiAdapter;

final class CategoryListAdminApiAdapterTest extends TestCase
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

    private function config(array $enabledOperations = ['categories.list'], string $locale = 'it-IT'): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'category_read', $locale, null, 30, 5, $enabledOperations);
    }

    /**
     * @param array<int, mixed> $responses
     * @param array<int, array<string, mixed>> $history
     */
    private function makeAdapter(array $responses, array &$history, ?AdminApiConfig $config = null): CategoryListAdminApiAdapter
    {
        $config ??= $this->config();
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($history));
        $http = new Client(['handler' => $handler]);
        $client = new AdminApiClient($config, $http, new AccessTokenManager($config, $http));
        return new CategoryListAdminApiAdapter($client, $config, new AdminApiPaginator($client));
    }

    /** @return Response */
    private function listResponse(int $startId, int $count, int $totalItems): Response
    {
        $items = [];
        for ($i = 0; $i < $count; ++$i) {
            $id = $startId + $i;
            $items[] = [
                'categoryId' => $id,
                'enabled' => true,
                'name' => 'Cat ' . $id,
            ];
        }
        return new Response(200, [], json_encode([
            'items' => $items,
            'totalItems' => $totalItems,
            'limit' => 50,
        ]));
    }

    /** @param array<string, mixed> $overrides */
    private function detailResponse(int $id, array $overrides = []): Response
    {
        $payload = array_merge([
            'categoryId' => $id,
            'enabled' => true,
            'names' => ['it-IT' => 'Cat ' . $id, 'en-US' => 'Cat ' . $id . ' EN'],
            'descriptions' => ['it-IT' => 'Desc ' . $id],
            'additionalDescriptions' => ['it-IT' => 'Short ' . $id],
            'linkRewrites' => ['it-IT' => 'cat-' . $id],
            'metaTitles' => ['it-IT' => 'Meta ' . $id],
            'metaDescriptions' => ['it-IT' => 'Meta desc ' . $id],
            'position' => $id,
            'parentCategoryId' => $id === 1 ? 0 : 1,
        ], $overrides);
        return new Response(200, [], json_encode($payload));
    }

    /** @param array<string, mixed> $payload */
    private function jsonResponse(int $status, array $payload): Response
    {
        return new Response($status, [], json_encode($payload));
    }

    /** @param array<int, array<string, mixed>> $history @return list<string> */
    private function paths(array $history): array
    {
        return array_map(
            static fn (array $entry): string => $entry['request']->getUri()->getPath(),
            $history
        );
    }

    public function test_paginates_beyond_50_and_hydrates_every_category(): void
    {
        $_ENV['PS_BASE_URL'] = 'shop.test';

        $responses = [];
        $responses[] = $this->listResponse(1, 50, 60);
        $responses[] = $this->listResponse(51, 10, 60);
        for ($i = 1; $i <= 60; ++$i) {
            $responses[] = $this->detailResponse($i);
        }

        $history = [];
        $adapter = $this->makeAdapter($responses, $history);

        $categories = $adapter->listCategories(['display' => 'full']);

        self::assertCount(60, $categories);
        self::assertSame(range(1, 60), array_column($categories, 'id'));
        for ($i = 1; $i <= 60; ++$i) {
            $expected = [
                'id' => $i,
                'parent_id' => $i === 1 ? 0 : 1,
                'name' => 'Cat ' . $i,
                'url' => 'https://shop.test/' . $i . '-cat-' . $i,
                'slug' => 'cat-' . $i,
                'short_description' => 'Short ' . $i,
                'description' => 'Desc ' . $i,
                'title' => 'Meta ' . $i,
                'meta_title' => 'Meta ' . $i,
                'meta_description' => 'Meta desc ' . $i,
                'meta_keywords' => '',
                'active' => true,
                'position' => $i,
                'is_root_category' => $i === 1,
                'date_add' => '',
                'date_upd' => '',
                'associations' => [],
            ];
            self::assertSame($expected, $categories[$i - 1], 'Category ' . $i);
        }

        self::assertCount(62, $history);
        $paths = $this->paths($history);

        $listQueries = [];
        $detailPaths = [];
        foreach ($history as $entry) {
            $path = $entry['request']->getUri()->getPath();
            if ($path === '/admin-api/categories') {
                self::assertSame('GET', $entry['request']->getMethod());
                parse_str($entry['request']->getUri()->getQuery(), $query);
                $listQueries[] = $query;
            } elseif (str_starts_with($path, '/admin-api/categories/')) {
                $detailPaths[] = $path;
            }
        }

        self::assertCount(2, $listQueries);
        self::assertSame('50', $listQueries[0]['limit'] ?? null);
        self::assertSame('0', $listQueries[0]['offset'] ?? null);
        self::assertSame('50', $listQueries[1]['limit'] ?? null);
        self::assertSame('50', $listQueries[1]['offset'] ?? null);

        self::assertCount(60, $detailPaths);
        $expectedDetailPaths = [];
        for ($i = 1; $i <= 60; ++$i) {
            $expectedDetailPaths[] = '/admin-api/categories/' . $i;
        }
        self::assertSame($expectedDetailPaths, $detailPaths);
        self::assertCount(62, $paths);
    }

    public function test_warm_detail_cache_avoids_second_detail_fetch_per_category(): void
    {
        $_ENV['PS_BASE_URL'] = 'shop.test';
        $history = [];
        $adapter = $this->makeAdapter([
            $this->listResponse(1, 2, 2),
            $this->detailResponse(1),
            $this->detailResponse(2),
            $this->listResponse(1, 2, 2),
        ], $history);

        $first = $adapter->listCategories(['display' => 'full']);
        $second = $adapter->listCategories(['display' => 'full']);

        self::assertCount(2, $first);
        self::assertSame($first, $second);
        self::assertSame([
            '/admin-api/categories',
            '/admin-api/categories/1',
            '/admin-api/categories/2',
            '/admin-api/categories',
        ], $this->paths($history));

        $detailRequests = array_filter(
            $this->paths($history),
            static fn (string $path): bool => str_starts_with($path, '/admin-api/categories/')
        );
        self::assertCount(2, $detailRequests);
    }

    public function test_filter_by_id_fetches_only_detail_and_maps_single_category(): void
    {
        $_ENV['PS_BASE_URL'] = 'shop.test';
        $history = [];
        $adapter = $this->makeAdapter([$this->detailResponse(12)], $history);

        $result = $adapter->listCategories(['display' => 'full', 'filter[id]' => '12']);

        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://shop.test/admin-api/categories/12', (string) $request->getUri());
        self::assertCount(1, $result);
        self::assertSame(12, $result[0]['id']);
        self::assertSame('Cat 12', $result[0]['name']);
        self::assertSame('https://shop.test/12-cat-12', $result[0]['url']);
        self::assertSame(1, $result[0]['parent_id']);
        self::assertSame('Desc 12', $result[0]['description']);
        self::assertSame('Short 12', $result[0]['short_description']);
        self::assertSame('Meta 12', $result[0]['title']);
        self::assertSame('Meta desc 12', $result[0]['meta_description']);
        self::assertTrue($result[0]['active']);
    }

    public function test_filter_by_id_404_returns_empty_array(): void
    {
        $history = [];
        $adapter = $this->makeAdapter([new Response(404, [], '{"message":"not found"}')], $history);

        self::assertSame([], $adapter->listCategories(['display' => 'full', 'filter[id]' => '12']));
        self::assertCount(1, $history);
        self::assertSame('/admin-api/categories/12', $history[0]['request']->getUri()->getPath());
    }

    public function test_filter_by_id_500_throws_runtime_exception(): void
    {
        $history = [];
        $adapter = $this->makeAdapter([new Response(500, [], 'error')], $history);

        try {
            $adapter->listCategories(['display' => 'full', 'filter[id]' => '12']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to retrieve category: 500', $e->getMessage());
        }
    }

    public function test_filter_by_id_malformed_payload_throws_incomplete(): void
    {
        $cases = [
            'missing categoryId' => ['enabled' => true, 'names' => ['it-IT' => 'Cat 12']],
            'names not array' => ['categoryId' => 12, 'enabled' => true, 'names' => 'Cat 12'],
        ];

        foreach ($cases as $label => $payload) {
            $history = [];
            $adapter = $this->makeAdapter([$this->jsonResponse(200, $payload)], $history);

            try {
                $adapter->listCategories(['display' => 'full', 'filter[id]' => '12']);
                self::fail('Expected RuntimeException for ' . $label);
            } catch (\RuntimeException $e) {
                self::assertSame('Incomplete category payload: 12', $e->getMessage(), $label);
            }
        }
    }

    public function test_language_fallback_and_missing_optional_fields(): void
    {
        $_ENV['PS_BASE_URL'] = 'shop.test';
        $history = [];
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, [
                'categoryId' => 12,
                'enabled' => true,
                'names' => ['en-US' => 'Dogs'],
            ]),
        ], $history);

        $result = $adapter->listCategories(['display' => 'full', 'filter[id]' => '12']);

        self::assertCount(1, $result);
        $category = $result[0];
        self::assertSame('Dogs', $category['name']);
        self::assertSame('', $category['slug']);
        self::assertSame('https://shop.test/12', $category['url']);
        self::assertSame('', $category['description']);
        self::assertSame('', $category['short_description']);
        self::assertSame('Dogs', $category['title']);
        self::assertSame('', $category['meta_title']);
        self::assertSame('', $category['meta_description']);
    }

    public function test_404_detail_during_list_skips_category(): void
    {
        $_ENV['PS_BASE_URL'] = 'shop.test';
        $history = [];
        $adapter = $this->makeAdapter([
            $this->listResponse(1, 2, 2),
            new Response(404, [], '{"message":"not found"}'),
            $this->detailResponse(2),
        ], $history);

        $result = $adapter->listCategories(['display' => 'full']);

        self::assertCount(1, $result);
        self::assertSame(2, $result[0]['id']);
        self::assertSame('Cat 2', $result[0]['name']);
        self::assertSame([
            '/admin-api/categories',
            '/admin-api/categories/1',
            '/admin-api/categories/2',
        ], $this->paths($history));
    }

    public function test_500_detail_during_list_throws_runtime_exception(): void
    {
        $history = [];
        $adapter = $this->makeAdapter([
            $this->listResponse(1, 1, 1),
            new Response(500, [], 'error'),
        ], $history);

        try {
            $adapter->listCategories(['display' => 'full']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to retrieve category: 500', $e->getMessage());
        }
    }

    public function test_supports_and_execute_categories_list(): void
    {
        $history = [];
        $adapter = $this->makeAdapter([$this->jsonResponse(200, ['items' => []])], $history);

        self::assertTrue($adapter->supports(AdminApiOperation::CategoriesList));
        self::assertFalse($adapter->supports(AdminApiOperation::CategoriesGet));

        $response = $adapter->execute(AdminApiOperation::CategoriesList, ['query' => ['limit' => 5]]);

        self::assertInstanceOf(AdminApiResponse::class, $response);
        self::assertSame(200, $response->statusCode());
        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://shop.test/admin-api/categories?limit=5', (string) $request->getUri());
        self::assertSame('/admin-api/categories', $request->getUri()->getPath());
        self::assertSame('limit=5', $request->getUri()->getQuery());

        $unsupportedHistory = [];
        $unsupportedAdapter = $this->makeAdapter([], $unsupportedHistory);
        try {
            $unsupportedAdapter->execute(AdminApiOperation::CategoriesGet);
            self::fail('Expected AdminApiException');
        } catch (AdminApiException $e) {
            self::assertSame('categories.get', $e->safeContext()['operation'] ?? null);
        }
        self::assertCount(0, $unsupportedHistory);
    }

    public function test_disabled_and_non_root_flags(): void
    {
        $_ENV['PS_BASE_URL'] = 'shop.test';
        $history = [];
        $adapter = $this->makeAdapter([
            $this->detailResponse(12, ['enabled' => false, 'parentCategoryId' => 5]),
        ], $history);

        $result = $adapter->listCategories(['display' => 'full', 'filter[id]' => '12']);

        self::assertCount(1, $result);
        self::assertFalse($result[0]['active']);
        self::assertFalse($result[0]['is_root_category']);
        self::assertSame(5, $result[0]['parent_id']);
    }
}
