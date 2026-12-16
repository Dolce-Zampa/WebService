<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Object\WebserviceConfig;
use PS\Webservice\Service\HttpService;

final class ShopScopedHttpTest extends TestCase
{
    public function test_shop_parameter_reaches_resource_and_module_urls_with_valid_query_syntax(): void
    {
        $previous = Facade::getFacadeApplication();
        $history = [];
        $stack = HandlerStack::create(new MockHandler(array_fill(0, 3, new Response(200, [], '{}'))));
        $stack->push(Middleware::history($history));
        try {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication(['log' => new Psr\Log\NullLogger()]);
            $config = new WebserviceConfig('https://shop.test/api');
            $config->addQueryParams(['id_shop' => 2]);
            $http = new HttpService($config, new Client(['handler' => $stack]));
            $http->setUrl('/products/10');
            $http->invoke('GET');
            $http->setUrl('/products/10?display=full');
            $http->invoke('GET');
            $http->setModuleController('product', ['by_slug' => 'collana']);
            $http->invoke('GET');
            self::assertSame('/api/products/10', $history[0]['request']->getUri()->getPath());
            self::assertSame('id_shop=2', $history[0]['request']->getUri()->getQuery());
            self::assertSame('display=full&id_shop=2', $history[1]['request']->getUri()->getQuery());
            self::assertSame('fc=module&module=webserviceapi&controller=product&by_slug=collana&id_shop=2', $history[2]['request']->getUri()->getQuery());
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($previous);
        }
    }
}
