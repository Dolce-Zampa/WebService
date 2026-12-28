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
use PS\Webservice\Service\AdminApi\AdminApiPaginator;

final class AdminApiPaginatorTest extends TestCase
{
    protected function setUp(): void
    {
        $app = new Container();
        Facade::clearResolvedInstances();
        $app->instance('cache', new Repository(new ArrayStore()));
        $app->instance('log', new Psr\Log\NullLogger());
        Facade::setFacadeApplication($app);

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
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    /**
     * @param array<int, mixed> $responses
     * @param array<int, array<string, mixed>> $history
     */
    private function paginator(array $responses, array &$history): AdminApiPaginator
    {
        $config = new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'category_read', 'it-IT', null, 30, 5, ['products.list']);
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($history));
        $http = new Client(['handler' => $handler]);
        $client = new AdminApiClient($config, $http, new AccessTokenManager($config, $http));
        return new AdminApiPaginator($client);
    }

    private function page(int $count, int $startId = 1, ?int $totalItems = null): Response
    {
        $items = [];
        for ($i = 0; $i < $count; ++$i) {
            $items[] = ['id' => $startId + $i];
        }
        $payload = ['items' => $items];
        if ($totalItems !== null) {
            $payload['totalItems'] = $totalItems;
        }
        return new Response(200, [], json_encode($payload));
    }

    /** @param array<int, array<string, mixed>> $history @return list<array<string, string>> */
    private function queries(array $history): array
    {
        return array_map(static function (array $entry): array {
            parse_str($entry['request']->getUri()->getQuery(), $query);
            return $query;
        }, $history);
    }

    /** @param array<int, array<string, mixed>> $history @return list<string> */
    private function paths(array $history): array
    {
        return array_map(static fn (array $entry): string => $entry['request']->getUri()->getPath(), $history);
    }

    public function test_fetch_all_across_three_pages_with_total_items(): void
    {
        $history = [];
        $paginator = $this->paginator([
            $this->page(50, 1, 120),
            $this->page(50, 51, 120),
            $this->page(20, 101, 120),
        ], $history);

        $items = $paginator->fetchAll('/products', [], 50);

        self::assertCount(120, $items);
        self::assertSame(1, $items[0]['id']);
        self::assertSame(120, $items[119]['id']);
        self::assertCount(3, $history);
        foreach ($this->paths($history) as $path) {
            self::assertSame('/admin-api/products', $path);
        }
        $queries = $this->queries($history);
        self::assertSame('50', $queries[0]['limit']);
        self::assertSame('0', $queries[0]['offset']);
        self::assertSame('50', $queries[1]['offset']);
        self::assertSame('100', $queries[2]['offset']);
    }

    public function test_continues_when_page_has_fewer_items_than_limit_but_total_items_remains(): void
    {
        $history = [];
        $paginator = $this->paginator([
            $this->page(30, 1, 60),
            $this->page(30, 31, 60),
        ], $history);

        $items = $paginator->fetchAll('/products', [], 50);

        self::assertCount(60, $items);
        self::assertCount(2, $history);
        $queries = $this->queries($history);
        self::assertSame('30', $queries[1]['offset']);
    }

    public function test_without_total_items_stops_when_page_is_short(): void
    {
        $history = [];
        $paginator = $this->paginator([
            $this->page(50, 1, null),
            $this->page(30, 51, null),
        ], $history);

        $items = $paginator->fetchAll('/products', [], 50);

        self::assertCount(80, $items);
        self::assertCount(2, $history);
    }

    public function test_empty_page_stops_and_returns_accumulated_items(): void
    {
        $history = [];
        $paginator = $this->paginator([
            $this->page(50, 1, null),
            $this->page(0, 1, null),
        ], $history);

        $items = $paginator->fetchAll('/products', [], 50);

        self::assertCount(50, $items);
        self::assertCount(2, $history);
        $queries = $this->queries($history);
        self::assertSame('50', $queries[1]['offset']);
    }

    public function test_max_items_caps_results_and_non_positive_max_returns_empty_without_requests(): void
    {
        $history = [];
        $paginator = $this->paginator([
            $this->page(50, 1, null),
            $this->page(50, 51, null),
            $this->page(50, 101, null),
        ], $history);

        $items = $paginator->fetchAll('/products', [], 50, 120);
        self::assertCount(120, $items);
        self::assertSame(120, $items[119]['id']);
        self::assertCount(3, $history);

        $zeroHistory = [];
        $zeroPaginator = $this->paginator([], $zeroHistory);
        self::assertSame([], $zeroPaginator->fetchAll('/products', [], 50, 0));
        self::assertSame([], $zeroPaginator->fetchAll('/products', [], 50, -10));
        self::assertCount(0, $zeroHistory);
    }

    public function test_nested_filters_and_limit_offset_cannot_be_overridden_by_caller(): void
    {
        $history = [];
        $paginator = $this->paginator([
            $this->page(2, 1, 2),
        ], $history);

        $query = [
            'filters' => ['enabled' => 1],
            'orderBy' => 'position',
            'sortOrder' => 'asc',
            'limit' => 999,
            'offset' => 50,
        ];
        $items = $paginator->fetchAll('/products', $query, 50);

        self::assertCount(2, $items);
        $uri = $history[0]['request']->getUri();
        $rawQuery = $uri->getQuery();
        self::assertStringContainsString('filters%5Benabled%5D=1', $rawQuery);
        parse_str($rawQuery, $parsed);
        self::assertSame('1', $parsed['filters']['enabled'] ?? null);
        self::assertSame('position', $parsed['orderBy'] ?? null);
        self::assertSame('asc', $parsed['sortOrder'] ?? null);
        self::assertSame('50', $parsed['limit'] ?? null);
        self::assertSame('0', $parsed['offset'] ?? null);
    }

    public function test_non_2xx_response_throws_with_status(): void
    {
        $history = [];
        $paginator = $this->paginator([new Response(503, [], 'unavailable')], $history);

        try {
            $paginator->fetchAll('/products', [], 50);
            self::fail('Expected AdminApiException');
        } catch (AdminApiException $e) {
            self::assertSame(503, $e->safeContext()['status'] ?? null);
        }
    }

    public function test_missing_or_non_array_items_throws(): void
    {
        foreach (['{}', '{"items":"nope"}', '{"totalItems":10}'] as $body) {
            $history = [];
            $paginator = $this->paginator([new Response(200, [], $body)], $history);
            try {
                $paginator->fetchAll('/products', [], 50);
                self::fail('Expected AdminApiException for body ' . $body);
            } catch (AdminApiException $e) {
                self::assertStringContainsString('items', $e->getMessage());
            }
        }
    }

    public function test_repeated_full_pages_without_total_items_stop_at_max_items(): void
    {
        // The offset advances every page, so page hashes differ and the maxItems cap
        // (not the runaway-page guard) ends pagination.
        $responses = [];
        for ($i = 0; $i < 10; ++$i) {
            $responses[] = $this->page(5, 1, null);
        }
        $history = [];
        $paginator = $this->paginator($responses, $history);

        $items = $paginator->fetchAll('/products', [], 5, 10);

        self::assertCount(10, $items);
        self::assertCount(2, $history);
    }
}
