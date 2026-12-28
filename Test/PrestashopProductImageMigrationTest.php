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
use PS\Webservice\Domain\Entities\ImageEntity;
use PS\Webservice\Domain\Enums\ImageTail;
use PS\Webservice\Service\AdminApi\AccessTokenManager;
use PS\Webservice\Service\AdminApi\AdminApiClient;
use PS\Webservice\Service\AdminApi\AdminApiConfig;
use PS\Webservice\Service\AdminApi\AdminApiOperation;
use PS\Webservice\Service\AdminApi\ProductImageAdminApiAdapter;
use PS\Webservice\Service\AdminApi\TransportSelector;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\PrestashopService;

final class PrestashopProductImageMigrationTest extends TestCase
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

    private function config(array $enabledOperations = ['product_images.list']): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'product_read', 'it-IT', null, 30, 5, $enabledOperations);
    }

    private function primeToken(): void
    {
        $key = 'ps-admin-api:token:' . hash('sha256', 'https://shop.test|cid|product_read|it-IT|');
        Cache::put($key, [
            'token' => 'tok-1',
            'expiresAt' => time() + 3600,
            'refreshAt' => time() + 3000,
            'scope' => 'product_read',
        ], 3000);
    }

    /**
     * @param array<int, mixed> $responses
     * @param array<int, array<string, mixed>> $history
     * @return array{0: ProductImageAdminApiAdapter, 1: AdminApiConfig}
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
        return [new ProductImageAdminApiAdapter($client, $config), $config];
    }

    private function collectionPayload(): array
    {
        return [
            [
                'imageId' => 5,
                'imageUrl' => 'https://img/5.jpg',
                'thumbnailUrl' => 'https://img/5-xs.jpg',
                'cover' => true,
                'position' => 1,
                'legends' => ['it-IT' => 'x'],
            ],
        ];
    }

    private function legacyHttp(): HttpServiceInterface
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects($this->once())->method('setUrl')->with('/images/products/10/5/product_main');
        $http->expects($this->once())->method('invoke')->with('GET')->willReturnSelf();
        $http->method('toArray')->willReturn(['url' => 'legacy.jpg', 'id' => '5']);
        return $http;
    }

    public function test_enabled_selector_uses_admin_api_and_never_legacy_http(): void
    {
        $history = [];
        [$adapter, $config] = $this->makeAdapter([
            new Response(200, [], json_encode($this->collectionPayload())),
        ], $history);
        $selector = new TransportSelector($config);
        self::assertTrue($selector->usesAdminApi(AdminApiOperation::ProductImagesList));

        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects($this->never())->method('setUrl');
        $http->expects($this->never())->method('invoke');

        $image = (new PrestashopService($http, $selector, null, $adapter))
            ->getSpecificationsImage(10, 5, ImageTail::ORIGINAL);

        self::assertInstanceOf(ImageEntity::class, $image);
        self::assertSame(['url' => 'https://img/5.jpg', 'id' => '5'], $image->toArray());
        self::assertCount(1, $history);
        self::assertSame('https://shop.test/admin-api/products/10/images', (string) $history[0]['request']->getUri());
    }

    public function test_enabled_selector_returns_null_for_unexposed_tail(): void
    {
        $history = [];
        [$adapter, $config] = $this->makeAdapter([
            new Response(200, [], json_encode($this->collectionPayload())),
        ], $history);
        $selector = new TransportSelector($config);

        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects($this->never())->method('setUrl');
        $http->expects($this->never())->method('invoke');

        $image = (new PrestashopService($http, $selector, null, $adapter))
            ->getSpecificationsImage(10, 5, ImageTail::CATEGORY);

        self::assertNull($image);
        self::assertCount(0, $history);
    }

    public function test_disabled_selector_uses_legacy_http_and_never_adapter(): void
    {
        $history = [];
        [$adapter, $config] = $this->makeAdapter([], $history, $this->config([]));
        $selector = new TransportSelector($config);
        self::assertFalse($selector->usesAdminApi(AdminApiOperation::ProductImagesList));

        $image = (new PrestashopService($this->legacyHttp(), $selector, null, $adapter))
            ->getSpecificationsImage(10, 5, ImageTail::ORIGINAL);

        self::assertInstanceOf(ImageEntity::class, $image);
        self::assertSame(['url' => 'legacy.jpg', 'id' => '5'], $image->toArray());
        self::assertCount(0, $history);
    }

    public function test_construction_without_selector_or_adapter_stays_legacy(): void
    {
        $image = (new PrestashopService($this->legacyHttp()))
            ->getSpecificationsImage(10, 5, ImageTail::ORIGINAL);

        self::assertInstanceOf(ImageEntity::class, $image);
        self::assertSame(['url' => 'legacy.jpg', 'id' => '5'], $image->toArray());
    }
}
