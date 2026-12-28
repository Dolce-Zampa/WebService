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
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Object\WebserviceConfig;
use PS\Webservice\Service\AdminApi\AdminApiConfig;
use PS\Webservice\Service\AdminApi\AdminApiOperation;
use PS\Webservice\Service\AdminApi\TransportSelector;
use PS\Webservice\Service\HttpService;

final class LegacyTransportIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        $app = new Container();
        Facade::clearResolvedInstances();
        $app->instance('cache', new Repository(new ArrayStore()));
        $app->instance('log', new Psr\Log\NullLogger());
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    public function test_custom_module_controller_always_uses_legacy_transport_even_with_all_admin_operations_enabled(): void
    {
        $adminConfig = new AdminApiConfig(
            'https://shop.test',
            'cid',
            'secret-xyz',
            'category_read',
            'it-IT',
            null,
            30,
            5,
            array_map(static fn (AdminApiOperation $op): string => $op->value, AdminApiOperation::cases()),
        );
        $selector = new TransportSelector($adminConfig);
        self::assertTrue($selector->usesAdminApi(AdminApiOperation::ProductsList));

        $history = [];
        $handler = HandlerStack::create(new MockHandler([new Response(200, [], '{"success":true}')]));
        $handler->push(Middleware::history($history));
        $config = new WebserviceConfig('https://shop.test/api', [
            'Host' => 'aidyis-prod-backoffice.dolcezampa.com',
            'X-WS-Key' => 'legacy-key',
            'Authorization' => 'Basic ' . base64_encode('legacy-key:'),
            'Accept' => 'application/json',
        ]);
        $http = new HttpService($config, new Client(['handler' => $handler]));

        // The custom module controller is never part of AdminApiOperation: it stays on /index.php legacy.
        $http->setModuleController('catalog', ['by_slug' => 'cane']);
        $http->invoke('GET');

        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('shop.test', $request->getUri()->getHost());
        self::assertSame('/index.php', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame('module', $query['fc'] ?? null);
        self::assertSame('webserviceapi', $query['module'] ?? null);
        self::assertSame('catalog', $query['controller'] ?? null);
        self::assertSame('cane', $query['by_slug'] ?? null);
        self::assertSame('legacy-key', $request->getHeaderLine('X-WS-Key'));
        self::assertStringStartsWith('Basic ', $request->getHeaderLine('Authorization'));
        self::assertStringNotContainsString('Bearer', $request->getHeaderLine('Authorization'));
        self::assertStringNotContainsString('/admin-api', (string) $request->getUri());
    }

    public function test_legacy_webservice_transport_is_not_affected_by_selector(): void
    {
        $history = [];
        $handler = HandlerStack::create(new MockHandler([new Response(200, [], '{"products":[]}')]));
        $handler->push(Middleware::history($history));
        $config = new WebserviceConfig('https://shop.test/api', [
            'X-WS-Key' => 'legacy-key',
            'Authorization' => 'Basic ' . base64_encode('legacy-key:'),
        ]);
        $http = new HttpService($config, new Client(['handler' => $handler]));

        $http->setUrl('/products?display=full');
        $http->invoke('GET');

        $uri = (string) $history[0]['request']->getUri();
        self::assertStringStartsWith('https://shop.test/api/products?display=full', $uri);
        self::assertStringNotContainsString('/admin-api', $uri);
        self::assertStringNotContainsString('/index.php', $uri);
    }
}
