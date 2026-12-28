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
use PS\Webservice\Domain\Entities\ProductFeatureEntity;
use PS\Webservice\Service\AdminApi\AccessTokenManager;
use PS\Webservice\Service\AdminApi\AdminApiClient;
use PS\Webservice\Service\AdminApi\AdminApiConfig;
use PS\Webservice\Service\AdminApi\AdminApiOperation;
use PS\Webservice\Service\AdminApi\ProductFeatureAdminApiAdapter;
use PS\Webservice\Service\AdminApi\TransportSelector;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\PrestashopService;

final class PrestashopProductFeatureMigrationTest extends TestCase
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

    private function config(array $enabledOperations = [AdminApiOperation::FeatureValuesGet->value]): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'feature_value_read', 'it-IT', null, 30, 5, $enabledOperations);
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

    private function payload(): array
    {
        return [
            'featureValueId' => 16,
            'featureId' => 1,
            'values' => ['it-IT' => 'Pelle', 'en-US' => 'Leather'],
            'position' => 7,
        ];
    }

    public function test_selector_enabled_uses_admin_api_adapter_and_never_calls_legacy_http(): void
    {
        $history = [];
        [$adapter, $config] = $this->makeAdapter([
            new Response(200, [], json_encode($this->payload())),
        ], $history);
        $selector = new TransportSelector($config);
        $httpLegacy = $this->createMock(HttpServiceInterface::class);
        $httpLegacy->expects($this->never())->method('setUrl');
        $httpLegacy->expects($this->never())->method('invoke');

        $service = new PrestashopService($httpLegacy, $selector, null, $adapter);
        $entity = $service->getSpecificationsProductFeature(1, 16);

        self::assertInstanceOf(ProductFeatureEntity::class, $entity);
        self::assertSame([
            'id' => 16,
            'id_feature' => 1,
            'id_feature_value' => 16,
            'value' => 'Pelle',
            'position' => 7,
        ], $entity->toArray());
        self::assertCount(1, $history);
        self::assertSame('https://shop.test/admin-api/features/values/16', (string) $history[0]['request']->getUri());
    }

    public function test_selector_disabled_uses_legacy_http_and_never_calls_adapter(): void
    {
        $history = [];
        // Real adapter with no queued responses: any accidental Admin API call would fail.
        [$adapter, $config] = $this->makeAdapter([], $history, $this->config([]));
        $selector = new TransportSelector($config);
        $httpLegacy = $this->createMock(HttpServiceInterface::class);
        $httpLegacy->expects($this->once())
            ->method('setUrl')
            ->with('/product_feature_values/16?display=full');
        $httpLegacy->expects($this->once())
            ->method('invoke')
            ->with('GET')
            ->willReturn($httpLegacy);
        $httpLegacy->expects($this->once())
            ->method('failed')
            ->willReturn(false);
        $httpLegacy->expects($this->once())
            ->method('toArray')
            ->willReturn([
                'product_feature_values' => [
                    ['id' => '16', 'id_feature' => '1', 'value' => 'Pelle'],
                ],
            ]);

        $service = new PrestashopService($httpLegacy, $selector, null, $adapter);
        $entity = $service->getSpecificationsProductFeature(1, 16);

        self::assertInstanceOf(ProductFeatureEntity::class, $entity);
        self::assertSame([
            'id' => '16',
            'id_feature' => '1',
            'value' => 'Pelle',
        ], $entity->toArray());
        self::assertCount(0, $history);
    }

    public function test_selector_enabled_admin_404_throws_runtime_exception(): void
    {
        $history = [];
        [$adapter, $config] = $this->makeAdapter([
            new Response(404, [], '{"message":"not found"}'),
        ], $history);
        $selector = new TransportSelector($config);
        $httpLegacy = $this->createMock(HttpServiceInterface::class);
        $httpLegacy->expects($this->never())->method('setUrl');
        $httpLegacy->expects($this->never())->method('invoke');

        $service = new PrestashopService($httpLegacy, $selector, null, $adapter);

        try {
            $service->getSpecificationsProductFeature(1, 16);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to retrieve product feature: 404', $e->getMessage());
        }
        self::assertCount(1, $history);
    }

    public function test_without_new_arguments_falls_back_to_legacy_http(): void
    {
        $httpLegacy = $this->createMock(HttpServiceInterface::class);
        $httpLegacy->expects($this->once())
            ->method('setUrl')
            ->with('/product_feature_values/16?display=full');
        $httpLegacy->expects($this->once())
            ->method('invoke')
            ->with('GET')
            ->willReturn($httpLegacy);
        $httpLegacy->expects($this->once())
            ->method('failed')
            ->willReturn(false);
        $httpLegacy->expects($this->once())
            ->method('toArray')
            ->willReturn([
                'product_feature_values' => [
                    ['id' => '16', 'id_feature' => '1', 'value' => 'Pelle'],
                ],
            ]);

        $service = new PrestashopService($httpLegacy);
        $entity = $service->getSpecificationsProductFeature(1, 16);

        self::assertInstanceOf(ProductFeatureEntity::class, $entity);
        self::assertSame([
            'id' => '16',
            'id_feature' => '1',
            'value' => 'Pelle',
        ], $entity->toArray());
    }
}
