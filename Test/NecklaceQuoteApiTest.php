<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as UpstreamResponse;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Object\WebserviceConfig;
use PS\Webservice\Http\Controller\ProductController;
use PS\Webservice\Service\HttpService;
use PS\Webservice\Service\PS\Product;
use PS\Webservice\Service\ElkService;
use PS\Webservice\Service\OpenAIService;
use PS\Webservice\Service\Promotions\PromotionService;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class NecklaceQuoteApiTest extends TestCase
{
    private function selection(): array
    {
        return ['combinationId' => 102, 'charms' => ['heart', 'paw'], 'tagShape' => 'round', 'letteringType' => 'gold', 'name' => 'Fido'];
    }
    private function quote(): array
    {
        return ['productId' => 10, 'shopId' => 1, 'priceContext' => 'catalog', 'selection' => $this->selection() + ['quantity' => 1],
            'price' => ['currency' => 'EUR', 'baseCents' => 2500, 'charmCount' => 2,
                'charms' => [['id' => 'heart', 'quantity' => 1, 'unitPriceCents' => 200, 'totalCents' => 200],
                    ['id' => 'paw', 'quantity' => 1, 'unitPriceCents' => 150, 'totalCents' => 150]],
                'supplementCents' => 350, 'unitTotalCents' => 2850, 'quantity' => 1, 'lineTotalCents' => 2850, 'roundingAdjustmentCents' => 0]];
    }
    private function controller(Product $product): ProductController
    {
        return new ProductController($product, $this->createMock(PromotionService::class), $this->createMock(ElkService::class), $this->createMock(OpenAIService::class));
    }
    private function request(mixed $body = null)
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/api/product/10/necklace/quote')->withParsedBody($body ?? $this->selection());
    }

    public function test_quote_uses_native_module_route_and_is_never_cached(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new UpstreamResponse(200, [], json_encode(['success' => true, 'data' => $this->quote()])),
            new UpstreamResponse(200, [], json_encode(['success' => true, 'data' => $this->quote()])),
        ]));
        $stack->push(Middleware::history($history));
        $config = new WebserviceConfig('https://shop.test/api', ['X-WS-Key' => 'test-only']);
        $config->addQueryParams(['id_shop' => 1]);
        $http = new HttpService($config, new Client(['handler' => $stack]));
        $controller = $this->controller(new Product($http));
        foreach ([1, 2] as $_) {
            $response = $controller->necklaceQuote($this->request(), new Response(), ['id_product' => '10']);
            self::assertSame(200, $response->getStatusCode());
            self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
            self::assertSame($this->quote(), json_decode((string) $response->getBody(), true)['data']);
        }
        self::assertCount(2, $history);
        self::assertSame('https://shop.test/index.php?fc=module&module=webserviceapi&controller=necklacequote&id_product=10&id_shop=1', (string) $history[0]['request']->getUri());
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame($this->selection(), json_decode((string) $history[0]['request']->getBody(), true));
    }

    public function test_input_errors_preserve_safe_codes_and_do_not_leak_upstream_messages(): void
    {
        $http = $this->createMock(\PS\Webservice\Service\HttpServiceInterface::class);
        $http->method('invoke')->willReturnSelf(); $http->method('getHttpCode')->willReturn(422);
        $http->method('toArray')->willReturn(['success' => false, 'error' => ['message' => 'secret upstream value', 'details' => ['code' => 'invalid_necklace_configuration']]]);
        $response = $this->controller(new Product($http))->necklaceQuote($this->request(), new Response(), ['id_product' => '10']);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('invalid_necklace_configuration', json_decode((string) $response->getBody(), true)['data']['code']);
        self::assertStringNotContainsString('secret', (string) $response->getBody());
    }

    public static function invalidResponses(): array
    {
        return [['shopId', 2], ['productId', 11], ['priceContext', 'cart'], ['price', ['currency' => 'USD']],
            ['selection', null], ['price.unitTotalCents', '2850'], ['price.quantity', 0], ['price.charmCount', 3], ['price.roundingAdjustmentCents', null]];
    }
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidResponses')]
    public function test_malformed_or_wrong_scope_responses_fail_closed(string $field, mixed $value): void
    {
        $quote = $this->quote(); $keys = explode('.', $field);
        if (count($keys) === 2) $quote[$keys[0]][$keys[1]] = $value;
        else $quote[$field] = $value;
        $http = $this->createMock(\PS\Webservice\Service\HttpServiceInterface::class);
        $http->method('getConfig')->willReturn(new WebserviceConfig('https://shop.test/api'));
        $http->method('invoke')->willReturnSelf(); $http->method('getHttpCode')->willReturn(200);
        $http->method('toArray')->willReturn(['success' => true, 'data' => $quote]);
        $response = $this->controller(new Product($http))->necklaceQuote($this->request(), new Response(), ['id_product' => '10']);
        self::assertSame(503, $response->getStatusCode());
    }

    public function test_transport_failure_returns_retryable_price_error(): void
    {
        $http = $this->createMock(\PS\Webservice\Service\HttpServiceInterface::class);
        $http->method('invoke')->willThrowException(new RuntimeException('secret credentials'));
        $response = $this->controller(new Product($http))->necklaceQuote($this->request(), new Response(), ['id_product' => '10']);
        self::assertSame(503, $response->getStatusCode());
        self::assertStringNotContainsString('secret', (string) $response->getBody());
    }

    public function test_invalid_route_or_body_does_not_call_prestashop(): void
    {
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods(['quoteNecklace'])->getMock();
        $product->expects(self::never())->method('quoteNecklace');
        $controller = $this->controller($product);
        self::assertSame(422, $controller->necklaceQuote($this->request(), new Response(), ['id_product' => '-1'])->getStatusCode());
        self::assertSame(422, $controller->necklaceQuote($this->request(new stdClass()), new Response(), ['id_product' => '10'])->getStatusCode());
    }
}
