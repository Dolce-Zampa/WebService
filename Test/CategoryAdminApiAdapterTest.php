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
use PS\Webservice\Service\AdminApi\AdminApiForbiddenException;
use PS\Webservice\Service\AdminApi\AdminApiOperation;
use PS\Webservice\Service\AdminApi\AdminApiResponse;
use PS\Webservice\Service\AdminApi\CategoryAdminApiAdapter;

final class CategoryAdminApiAdapterTest extends TestCase
{
    protected function setUp(): void
    {
        $app = new Container();
        Facade::clearResolvedInstances();
        $app->instance('cache', new Repository(new ArrayStore()));
        $app->instance('log', new Psr\Log\NullLogger());
        Facade::setFacadeApplication($app);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Cache::flush();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    private function config(string $locale = 'it-IT', array $enabledOperations = ['categories.get']): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'category_read', $locale, null, 30, 5, $enabledOperations);
    }

    private function primeToken(AdminApiConfig $config): void
    {
        $key = 'ps-admin-api:token:' . hash(
            'sha256',
            $config->baseUrl() . '|' . $config->clientId() . '|' . $config->scope() . '|' . $config->locale() . '|' . ($config->shopId() ?? '')
        );
        Cache::put($key, [
            'token' => 'tok-1',
            'expiresAt' => time() + 3600,
            'refreshAt' => time() + 3000,
            'scope' => 'category_read',
        ], 3000);
    }

    /**
     * @param array<int, mixed> $responses
     * @param array<int, array<string, mixed>> $history
     * @return array{0: CategoryAdminApiAdapter, 1: AdminApiConfig}
     */
    private function makeAdapter(array $responses, array &$history, ?AdminApiConfig $config = null): array
    {
        $config ??= $this->config();
        $this->primeToken($config);
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($history));
        $http = new Client(['handler' => $handler]);
        $tokenManager = new AccessTokenManager($config, $http);
        $client = new AdminApiClient($config, $http, $tokenManager);
        return [new CategoryAdminApiAdapter($client, $config), $config];
    }

    private function categoryPayload(array $overrides = []): array
    {
        return array_merge([
            'categoryId' => 12,
            'enabled' => true,
            'names' => ['it-IT' => 'Cani', 'en-US' => 'Dogs'],
        ], $overrides);
    }

    public function test_get_category_maps_payload_and_calls_expected_endpoint(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(200, [], json_encode($this->categoryPayload())),
        ], $history);

        $category = $adapter->getCategory(12);

        self::assertSame(['id' => 12, 'name' => 'Cani'], $category);
        self::assertIsInt($category['id']);
        self::assertIsString($category['name']);
        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://shop.test/admin-api/categories/12', (string) $request->getUri());
        self::assertTrue($adapter->supports(AdminApiOperation::CategoriesGet));
        self::assertFalse($adapter->supports(AdminApiOperation::ProductsGet));
    }

    public function test_explicit_locale_selects_translation_and_falls_back_deterministically(): void
    {
        $history = [];
        [$enAdapter] = $this->makeAdapter([
            new Response(200, [], json_encode($this->categoryPayload())),
        ], $history, $this->config('en-US'));
        self::assertSame(['id' => 12, 'name' => 'Dogs'], $enAdapter->getCategory(12));

        $history = [];
        [$deAdapter] = $this->makeAdapter([
            new Response(200, [], json_encode($this->categoryPayload())),
        ], $history, $this->config('de-DE'));
        self::assertSame(['id' => 12, 'name' => 'Cani'], $deAdapter->getCategory(12));
    }

    public function test_empty_names_returns_empty_name_with_valid_id(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(200, [], json_encode($this->categoryPayload(['names' => []]))),
        ], $history);

        self::assertSame(['id' => 12, 'name' => ''], $adapter->getCategory(12));
    }

    public function test_404_throws_runtime_exception_with_status_message(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(404, [], '{"message":"not found"}'),
        ], $history);

        try {
            $adapter->getCategory(12);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to retrieve category: 404', $e->getMessage());
        }
    }

    public function test_500_throws_runtime_exception_with_status_message(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(500, [], 'error'),
        ], $history);

        try {
            $adapter->getCategory(12);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to retrieve category: 500', $e->getMessage());
        }
    }

    public function test_403_throws_forbidden_exception(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(403, [], 'forbidden'),
        ], $history);

        $this->expectException(AdminApiForbiddenException::class);
        $adapter->getCategory(12);
    }

    public function test_malformed_payloads_throw_incomplete_payload_exception(): void
    {
        $cases = [
            'missing categoryId' => ['enabled' => true, 'names' => ['it-IT' => 'Cani']],
            'categoryId zero' => ['categoryId' => 0, 'enabled' => true, 'names' => ['it-IT' => 'Cani']],
            'categoryId non numeric' => ['categoryId' => 'abc', 'enabled' => true, 'names' => ['it-IT' => 'Cani']],
            'missing names' => ['categoryId' => 12, 'enabled' => true],
            'names not array' => ['categoryId' => 12, 'enabled' => true, 'names' => 'Cani'],
        ];

        foreach ($cases as $label => $payload) {
            Cache::flush();
            $history = [];
            [$adapter] = $this->makeAdapter([
                new Response(200, [], json_encode($payload)),
            ], $history);

            try {
                $adapter->getCategory(12);
                self::fail('Expected RuntimeException for ' . $label);
            } catch (\RuntimeException $e) {
                self::assertSame('Incomplete category payload: 12', $e->getMessage(), $label);
            }
        }
    }

    public function test_execute_rejects_unsupported_operation(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);

        try {
            $adapter->execute(AdminApiOperation::ProductsGet, ['categoryId' => 12]);
            self::fail('Expected AdminApiException');
        } catch (AdminApiException $e) {
            self::assertSame('products.get', $e->safeContext()['operation'] ?? null);
        }
        self::assertCount(0, $history);
    }

    public function test_execute_rejects_invalid_category_id(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);

        $invalid = [
            [],
            ['categoryId' => 0],
            ['categoryId' => -1],
            ['categoryId' => 'abc'],
            ['categoryId' => 1.5],
            ['categoryId' => null],
        ];
        foreach ($invalid as $parameters) {
            try {
                $adapter->execute(AdminApiOperation::CategoriesGet, $parameters);
                self::fail('Expected InvalidArgumentException for ' . json_encode($parameters));
            } catch (\InvalidArgumentException $e) {
                self::assertSame('categoryId must be a positive integer', $e->getMessage());
            }
        }
        self::assertCount(0, $history);
    }

    public function test_execute_accepts_int_and_integer_string(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(200, [], json_encode($this->categoryPayload())),
            new Response(200, [], json_encode($this->categoryPayload())),
        ], $history);

        $fromInt = $adapter->execute(AdminApiOperation::CategoriesGet, ['categoryId' => 12]);
        $fromString = $adapter->execute(AdminApiOperation::CategoriesGet, ['categoryId' => '12']);

        self::assertSame(200, $fromInt->statusCode());
        self::assertSame(200, $fromString->statusCode());
        self::assertCount(2, $history);
        self::assertSame('https://shop.test/admin-api/categories/12', (string) $history[0]['request']->getUri());
        self::assertSame('https://shop.test/admin-api/categories/12', (string) $history[1]['request']->getUri());
    }

    public function test_execute_get_404_returns_raw_response_without_throwing(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(404, [], '{"message":"not found"}'),
        ], $history);

        $response = $adapter->execute(AdminApiOperation::CategoriesGet, ['categoryId' => 12]);

        self::assertInstanceOf(AdminApiResponse::class, $response);
        self::assertSame(404, $response->statusCode());
        self::assertFalse($response->isSuccessful());
        self::assertCount(1, $history);
    }
}
