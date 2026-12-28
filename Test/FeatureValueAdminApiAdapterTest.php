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
use PS\Webservice\Service\AdminApi\ProductFeatureAdminApiAdapter;

final class FeatureValueAdminApiAdapterTest extends TestCase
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

    private function config(string $locale = 'it-IT', array $enabledOperations = [AdminApiOperation::FeatureValuesGet->value]): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'feature_value_read', $locale, null, 30, 5, $enabledOperations);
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
            'scope' => 'feature_value_read',
        ], 3000);
    }

    /**
     * @param array<int, mixed> $responses
     * @param array<int, array<string, mixed>> $history
     * @return array{0: ProductFeatureAdminApiAdapter, 1: AdminApiConfig}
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
        return [new ProductFeatureAdminApiAdapter($client, $config), $config];
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'featureValueId' => 16,
            'featureId' => 1,
            'values' => ['it-IT' => 'Pelle', 'en-US' => 'Leather'],
            'position' => 7,
        ], $overrides);
    }

    public function test_get_feature_value_maps_payload_and_calls_expected_endpoint(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(200, [], json_encode($this->payload())),
        ], $history);

        $value = $adapter->getFeatureValue(16);

        self::assertSame([
            'id' => 16,
            'id_feature' => 1,
            'id_feature_value' => 16,
            'value' => 'Pelle',
            'position' => 7,
        ], $value);
        self::assertIsInt($value['id']);
        self::assertIsInt($value['id_feature']);
        self::assertIsInt($value['id_feature_value']);
        self::assertIsString($value['value']);
        self::assertIsInt($value['position']);

        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://shop.test/admin-api/features/values/16', (string) $request->getUri());
        self::assertTrue($adapter->supports(AdminApiOperation::FeatureValuesGet));
        self::assertFalse($adapter->supports(AdminApiOperation::ProductsGet));
    }

    public function test_feature_id_and_feature_value_id_are_not_swapped(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(200, [], json_encode($this->payload(['featureValueId' => 16, 'featureId' => 1]))),
        ], $history);

        $value = $adapter->getFeatureValue(16);

        self::assertSame(16, $value['id']);
        self::assertSame(16, $value['id_feature_value']);
        self::assertSame(1, $value['id_feature']);
        self::assertSame('https://shop.test/admin-api/features/values/16', (string) $history[0]['request']->getUri());
        self::assertNotSame('https://shop.test/admin-api/features/values/1', (string) $history[0]['request']->getUri());
    }

    public function test_locale_selection_and_fallback(): void
    {
        $history = [];
        [$enAdapter] = $this->makeAdapter([
            new Response(200, [], json_encode($this->payload())),
        ], $history, $this->config('en-US'));
        self::assertSame('Leather', $enAdapter->getFeatureValue(16)['value']);

        $history = [];
        [$deAdapter] = $this->makeAdapter([
            new Response(200, [], json_encode($this->payload())),
        ], $history, $this->config('de-DE'));
        self::assertSame('Pelle', $deAdapter->getFeatureValue(16)['value']);

        $history = [];
        [$emptyAdapter] = $this->makeAdapter([
            new Response(200, [], json_encode($this->payload(['values' => []]))),
        ], $history);
        $empty = $emptyAdapter->getFeatureValue(16);
        self::assertSame('', $empty['value']);
        self::assertSame(16, $empty['id']);
        self::assertSame(16, $empty['id_feature_value']);
        self::assertSame(1, $empty['id_feature']);
    }

    public function test_multiple_values_fallback_and_cache_reuse(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(200, [], json_encode($this->payload([
                'values' => ['it-IT' => 'Pelle', 'en-US' => 'Leather'],
            ]))),
        ], $history, $this->config('de-DE'));

        $first = $adapter->getFeatureValue(16);
        $second = $adapter->getFeatureValue(16);

        self::assertSame('Pelle', $first['value']);
        self::assertSame($first, $second);
        self::assertCount(1, $history);
    }

    public function test_different_feature_value_ids_are_cached_separately(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(200, [], json_encode($this->payload([
                'featureValueId' => 16,
                'featureId' => 1,
                'values' => ['it-IT' => 'Pelle'],
            ]))),
            new Response(200, [], json_encode($this->payload([
                'featureValueId' => 17,
                'featureId' => 1,
                'values' => ['it-IT' => 'Cotone'],
                'position' => 3,
            ]))),
        ], $history);

        $first = $adapter->getFeatureValue(16);
        $second = $adapter->getFeatureValue(17);

        self::assertSame(16, $first['id']);
        self::assertSame('Pelle', $first['value']);
        self::assertSame(17, $second['id']);
        self::assertSame(17, $second['id_feature_value']);
        self::assertSame('Cotone', $second['value']);
        self::assertCount(2, $history);
        self::assertStringEndsWith('/admin-api/features/values/16', (string) $history[0]['request']->getUri());
        self::assertStringEndsWith('/admin-api/features/values/17', (string) $history[1]['request']->getUri());
    }

    public function test_404_throws_runtime_exception_with_status_message(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(404, [], '{"message":"not found"}'),
        ], $history);

        try {
            $adapter->getFeatureValue(16);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to retrieve product feature: 404', $e->getMessage());
        }
    }

    public function test_500_throws_runtime_exception_with_status_message(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(500, [], 'error'),
        ], $history);

        try {
            $adapter->getFeatureValue(16);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to retrieve product feature: 500', $e->getMessage());
        }
    }

    public function test_403_throws_forbidden_exception(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(403, [], 'forbidden'),
        ], $history);

        $this->expectException(AdminApiForbiddenException::class);
        $adapter->getFeatureValue(16);
    }

    public function test_malformed_payloads_throw_incomplete_payload_exception(): void
    {
        $base = $this->payload();
        $cases = [
            'missing featureValueId' => array_diff_key($base, ['featureValueId' => true]),
            'featureValueId zero' => array_merge($base, ['featureValueId' => 0]),
            'featureValueId non numeric' => array_merge($base, ['featureValueId' => 'abc']),
            'missing featureId' => array_diff_key($base, ['featureId' => true]),
            'featureId non numeric' => array_merge($base, ['featureId' => 'abc']),
            'featureId negative' => array_merge($base, ['featureId' => -1]),
            'missing values' => array_diff_key($base, ['values' => true]),
            'values not array' => array_merge($base, ['values' => 'Pelle']),
        ];

        foreach ($cases as $label => $payload) {
            Cache::flush();
            $history = [];
            [$adapter] = $this->makeAdapter([
                new Response(200, [], json_encode($payload)),
            ], $history);

            try {
                $adapter->getFeatureValue(16);
                self::fail('Expected RuntimeException for ' . $label);
            } catch (\RuntimeException $e) {
                self::assertSame('Incomplete feature value payload: 16', $e->getMessage(), $label);
            }
        }
    }

    public function test_execute_rejects_unsupported_operation(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);

        try {
            $adapter->execute(AdminApiOperation::ProductsGet, ['featureValueId' => 16]);
            self::fail('Expected AdminApiException');
        } catch (AdminApiException $e) {
            self::assertSame('products.get', $e->safeContext()['operation'] ?? null);
        }
        self::assertCount(0, $history);
    }

    public function test_execute_rejects_invalid_feature_value_id(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);

        $invalid = [
            [],
            ['featureValueId' => 0],
            ['featureValueId' => -1],
            ['featureValueId' => 'abc'],
            ['featureValueId' => 1.5],
            ['featureValueId' => null],
        ];
        foreach ($invalid as $parameters) {
            try {
                $adapter->execute(AdminApiOperation::FeatureValuesGet, $parameters);
                self::fail('Expected InvalidArgumentException for ' . json_encode($parameters));
            } catch (\InvalidArgumentException $e) {
                self::assertSame('featureValueId must be a positive integer', $e->getMessage());
            }
        }
        self::assertCount(0, $history);
    }

    public function test_execute_404_returns_raw_response_without_throwing(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(404, [], '{"message":"not found"}'),
        ], $history);

        $response = $adapter->execute(AdminApiOperation::FeatureValuesGet, ['featureValueId' => 16]);

        self::assertInstanceOf(AdminApiResponse::class, $response);
        self::assertSame(404, $response->statusCode());
        self::assertFalse($response->isSuccessful());
        self::assertCount(1, $history);
        self::assertSame('https://shop.test/admin-api/features/values/16', (string) $history[0]['request']->getUri());
    }
}
