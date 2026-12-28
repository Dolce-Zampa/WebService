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
use PS\Webservice\Service\AdminApi\AdminApiOperation;
use PS\Webservice\Service\AdminApi\ProductImageDeleteAdminApiAdapter;
use PS\Webservice\Service\AdminApi\TransportSelector;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\PrestashopConnectorException;
use PS\Webservice\Service\PS\PrestashopService;
use PS\Webservice\Service\PS\Product;

final class ProductDeleteImageMigrationTest extends TestCase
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

    private function config(array $enabledOperations = ['product_images.delete']): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'product_write', 'it-IT', null, 30, 5, $enabledOperations);
    }

    private function primeToken(): void
    {
        $key = 'ps-admin-api:token:' . hash('sha256', 'https://shop.test|cid|product_write|it-IT|');
        Cache::put($key, [
            'token' => 'tok-1',
            'expiresAt' => time() + 3600,
            'refreshAt' => time() + 3000,
            'scope' => 'product_write',
        ], 3000);
    }

    /**
     * @param array<int, mixed> $responses
     * @param array<int, array<string, mixed>> $history
     * @return array{0: ProductImageDeleteAdminApiAdapter, 1: AdminApiConfig}
     */
    private function makeAdapter(array $responses, array &$history, ?AdminApiConfig $config = null): array
    {
        $config ??= $this->config();
        $this->primeToken();
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($history));
        $http = new Client(['handler' => $handler]);
        $tokenManager = new AccessTokenManager($config, $http);
        $client = new AdminApiClient($config, $http, $tokenManager);
        return [new ProductImageDeleteAdminApiAdapter($client), $config];
    }

    private function collectionResponse(int ...$imageIds): Response
    {
        return new Response(200, [], json_encode([
            'items' => array_map(static fn (int $id): array => ['imageId' => $id], $imageIds),
        ]));
    }

    private function legacyHttpNeverCalled(): HttpServiceInterface
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects($this->never())->method('setUrl');
        $http->expects($this->never())->method('invoke');
        return $http;
    }

    private function legacyHttpDelete(bool $failed): HttpServiceInterface
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects($this->once())->method('setUrl')->with('/images/products/10/5');
        $http->expects($this->once())->method('invoke')->with('DELETE')->willReturnSelf();
        $http->method('failed')->willReturn($failed);
        return $http;
    }

    public function test_enabled_selector_deletes_via_admin_api_and_invalidates_revision(): void
    {
        $history = [];
        [$adapter, $config] = $this->makeAdapter([
            $this->collectionResponse(5),
            new Response(204, [], ''),
        ], $history);
        $selector = new TransportSelector($config);
        self::assertTrue($selector->usesAdminApi(AdminApiOperation::ProductImagesDelete));

        $before = Product::revisionFor(['product:10']);
        $result = (new Product($this->legacyHttpNeverCalled(), $selector, null, $adapter))->deleteImage(10, 5);
        $after = Product::revisionFor(['product:10']);

        self::assertTrue($result);
        self::assertNotSame($before, $after);
        self::assertCount(2, $history);
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame('https://shop.test/admin-api/products/10/images', (string) $history[0]['request']->getUri());
        self::assertSame('DELETE', $history[1]['request']->getMethod());
        self::assertSame('https://shop.test/admin-api/products/images/5', (string) $history[1]['request']->getUri());
    }

    public function test_relation_error_throws_connector_exception_without_delete_and_keeps_revision(): void
    {
        $history = [];
        [$adapter, $config] = $this->makeAdapter([
            $this->collectionResponse(6),
        ], $history);
        $selector = new TransportSelector($config);
        $before = Product::revisionFor(['product:10']);

        try {
            (new Product($this->legacyHttpNeverCalled(), $selector, null, $adapter))->deleteImage(10, 5);
            self::fail('Expected PrestashopConnectorException');
        } catch (PrestashopConnectorException $e) {
            self::assertSame(424, $e->getCode());
        }

        self::assertSame($before, Product::revisionFor(['product:10']));
        self::assertCount(1, $history);
        self::assertSame('GET', $history[0]['request']->getMethod());
    }

    public function test_delete_404_throws_connector_exception_and_keeps_revision(): void
    {
        $history = [];
        [$adapter, $config] = $this->makeAdapter([
            $this->collectionResponse(5),
            new Response(404, [], ''),
        ], $history);
        $selector = new TransportSelector($config);
        $before = Product::revisionFor(['product:10']);

        try {
            (new Product($this->legacyHttpNeverCalled(), $selector, null, $adapter))->deleteImage(10, 5);
            self::fail('Expected PrestashopConnectorException');
        } catch (PrestashopConnectorException $e) {
            self::assertSame(424, $e->getCode());
        }

        self::assertSame($before, Product::revisionFor(['product:10']));
        self::assertCount(2, $history);
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame('DELETE', $history[1]['request']->getMethod());
    }

    public function test_disabled_selector_uses_legacy_http_and_never_admin_api(): void
    {
        $history = [];
        [$adapter, $config] = $this->makeAdapter([], $history, $this->config([]));
        $selector = new TransportSelector($config);
        self::assertFalse($selector->usesAdminApi(AdminApiOperation::ProductImagesDelete));

        $result = (new Product($this->legacyHttpDelete(false), $selector, null, $adapter))->deleteImage(10, 5);

        self::assertTrue($result);
        self::assertCount(0, $history);
    }

    public function test_legacy_failure_throws_connector_exception(): void
    {
        $history = [];
        [$adapter, $config] = $this->makeAdapter([], $history, $this->config([]));
        $selector = new TransportSelector($config);

        $this->expectException(PrestashopConnectorException::class);
        (new Product($this->legacyHttpDelete(true), $selector, null, $adapter))->deleteImage(10, 5);
    }

    public function test_prestashop_service_is_constructible_with_legacy_http_only(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $service = new PrestashopService($http);

        self::assertInstanceOf(PrestashopService::class, $service);
    }
}
