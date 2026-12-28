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
use PS\Webservice\Domain\Entities\CategoryEntity;
use PS\Webservice\Service\AdminApi\AccessTokenManager;
use PS\Webservice\Service\AdminApi\AdminApiClient;
use PS\Webservice\Service\AdminApi\AdminApiConfig;
use PS\Webservice\Service\AdminApi\CategoryAdminApiAdapter;
use PS\Webservice\Service\AdminApi\TransportSelector;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\PrestashopService;

final class PrestashopCategoryMigrationTest extends TestCase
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

    private function config(array $enabledOperations = ['categories.get']): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'category_read', 'it-IT', null, 30, 5, $enabledOperations);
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

    private function categoryResponse(): Response
    {
        return new Response(200, [], json_encode([
            'categoryId' => 12,
            'enabled' => true,
            'names' => ['it-IT' => 'Cani', 'en-US' => 'Dogs'],
        ]));
    }

    private function legacyHttp(): HttpServiceInterface
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects($this->once())->method('setUrl')->with('/categories/12?display=full');
        $http->expects($this->once())->method('invoke')->with('GET')->willReturnSelf();
        $http->method('failed')->willReturn(false);
        $http->method('toArray')->willReturn(['categories' => [['id' => '12', 'name' => 'Cani']]]);
        return $http;
    }

    public function test_enabled_selector_uses_admin_api_and_never_legacy_http(): void
    {
        $history = [];
        [$adapter, $config] = $this->makeAdapter([$this->categoryResponse()], $history);
        $selector = new TransportSelector($config);
        self::assertTrue($selector->usesAdminApi(\PS\Webservice\Service\AdminApi\AdminApiOperation::CategoriesGet));

        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects($this->never())->method('setUrl');
        $http->expects($this->never())->method('invoke');

        $category = (new PrestashopService($http, $selector, $adapter))->getSpecificationsCategory(12);

        self::assertInstanceOf(CategoryEntity::class, $category);
        self::assertSame(['id' => 12, 'name' => 'Cani'], $category->toArray());
        self::assertCount(1, $history);
    }

    public function test_disabled_selector_uses_legacy_http_and_never_adapter(): void
    {
        $history = [];
        [$adapter, $config] = $this->makeAdapter([], $history, $this->config([]));
        $selector = new TransportSelector($config);
        self::assertFalse($selector->usesAdminApi(\PS\Webservice\Service\AdminApi\AdminApiOperation::CategoriesGet));

        $category = (new PrestashopService($this->legacyHttp(), $selector, $adapter))->getSpecificationsCategory(12);

        self::assertInstanceOf(CategoryEntity::class, $category);
        self::assertSame(['id' => 12, 'name' => 'Cani'], $category->toArray());
        self::assertCount(0, $history);
    }

    public function test_unconfigured_selector_uses_legacy_http_and_never_adapter(): void
    {
        $history = [];
        $config = new AdminApiConfig(enabledOperations: ['categories.get']);
        $this->primeToken($config);
        $handler = HandlerStack::create(new MockHandler([]));
        $handler->push(Middleware::history($history));
        $httpAdmin = new Client(['handler' => $handler]);
        $client = new AdminApiClient($config, $httpAdmin, new AccessTokenManager($config, $httpAdmin));
        $adapter = new CategoryAdminApiAdapter($client, $config);
        $selector = new TransportSelector($config);
        self::assertFalse($selector->usesAdminApi(\PS\Webservice\Service\AdminApi\AdminApiOperation::CategoriesGet));

        $category = (new PrestashopService($this->legacyHttp(), $selector, $adapter))->getSpecificationsCategory(12);

        self::assertSame(['id' => 12, 'name' => 'Cani'], $category->toArray());
        self::assertCount(0, $history);
    }

    public function test_enabled_selector_propagates_admin_404_as_runtime_exception(): void
    {
        $history = [];
        [$adapter, $config] = $this->makeAdapter([new Response(404, [], '{"message":"not found"}')], $history);
        $selector = new TransportSelector($config);

        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects($this->never())->method('setUrl');
        $http->expects($this->never())->method('invoke');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed to retrieve category: 404');
        (new PrestashopService($http, $selector, $adapter))->getSpecificationsCategory(12);
    }

    public function test_construction_without_selector_or_adapter_stays_legacy(): void
    {
        $category = (new PrestashopService($this->legacyHttp()))->getSpecificationsCategory(12);

        self::assertInstanceOf(CategoryEntity::class, $category);
        self::assertSame(['id' => 12, 'name' => 'Cani'], $category->toArray());
    }
}
