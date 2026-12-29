<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Entities\CustomerEntity;
use PS\Webservice\Domain\Object\OrderSession;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\Cart;
use PS\Webservice\Service\PS\HarnessQuoteException;
use PS\Webservice\Service\PS\Order;
use PS\Webservice\Service\PS\Product;

final class HarnessQuoteApiTest extends TestCase
{
    public function testPublicEndpointUsesStandardEnvelopeAndNoStore(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->method('invoke')->willReturnSelf();
        $http->method('getHttpCode')->willReturn(422);
        $http->method('toArray')->willReturn(['error' => ['details' => ['code' => 'invalid_harness_configuration']]]);
        $controller = new \PS\Webservice\Http\Controller\ProductController(new Product($http),
            $this->createMock(\PS\Webservice\Service\Promotions\PromotionService::class),
            $this->createMock(\PS\Webservice\Service\ElkService::class),
            $this->createMock(\PS\Webservice\Service\OpenAIService::class));
        $request = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn(['color' => '#000']);
        $response = $controller->harnessQuote($request, new \Slim\Psr7\Response(), ['id_product' => '42']);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame(['success' => false, 'data' => ['error' => 'Invalid harness color or measurements.',
            'code' => 'invalid_harness_configuration']], json_decode((string) $response->getBody(), true));
    }

    public function testQuoteUsesFreshNativeModuleEndpointAndSanitizesError(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects(self::once())->method('setModuleController')->with('harnessquote', ['id_product' => 42]);
        $http->expects(self::once())->method('invoke')->with('POST', ['color' => '#fff'], [404, 409, 422, 503])->willReturnSelf();
        $http->method('getHttpCode')->willReturn(503);
        $http->method('toArray')->willReturn(['error' => ['message' => 'INTERNAL SECRET', 'details' => ['code' => 'harness_pricing_unavailable']]]);
        try {
            (new Product($http))->quoteHarness(42, ['color' => '#fff']);
            self::fail('Quote unexpectedly succeeded.');
        } catch (HarnessQuoteException $error) {
            self::assertSame(503, $error->getCode());
            self::assertSame(['error' => 'Pricing is not configured for this harness.', 'code' => 'harness_pricing_unavailable'], $error->payload());
        }
    }

    public function testUnexpectedSuccessfulUpstreamPayloadCannotInventAnApprovedQuote(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->method('invoke')->willReturnSelf();
        $http->method('getHttpCode')->willReturn(200);
        $http->method('toArray')->willReturn(['quote' => ['amount' => 0.01, 'token' => 'fake']]);
        $this->expectException(HarnessQuoteException::class);
        (new Product($http))->quoteHarness(42, []);
    }

    public function testQuotePassesThroughTheAuthenticatedModuleEnvelope(): void
    {
        $quote = [
            'productId' => 42, 'biothaneWidthMm' => 25, 'band' => 'M/L',
            'amount' => 82, 'currency' => 'EUR', 'token' => '1798452000.' . str_repeat('a', 64),
        ];
        $http = $this->createMock(HttpServiceInterface::class);
        $http->method('invoke')->willReturnSelf();
        $http->method('getHttpCode')->willReturn(200);
        $http->method('toArray')->willReturn(['success' => true, 'data' => ['quote' => $quote]]);
        self::assertSame($quote, (new Product($http))->quoteHarness(42, []));
    }

    public function testCartForwardsSelectionAndTokenButNotBrowserPrice(): void
    {
        $harness = ['color' => '#fff', 'measurements' => ['neck' => 25, 'torso' => 35, 'chest' => 20, 'length' => 30], 'quoteToken' => 'untrusted'];
        $http = $this->createMock(HttpServiceInterface::class);
        $http->method('failed')->willReturn(false);
        $http->expects(self::once())->method('invoke')->with('POST', self::callback(function ($payload) use ($harness) {
            $line = $payload['cart']['products'][0];
            self::assertSame($harness, $line['harness']);
            self::assertArrayNotHasKey('amount', $line);
            self::assertArrayNotHasKey('price', $line);
            return true;
        }))->willReturnSelf();
        (new Cart($http))->newCart(['productId' => 42, 'productAttributeId' => 0, 'qty' => 1,
            'harness' => $harness, 'amount' => 0.01, 'price' => 0.01]);
    }

    public function testServerCartHarnessFlagBlocksPaymentLine(): void
    {
        $order = $this->createMock(Order::class);
        $customer = CustomerEntity::create(['email' => 'test@example.com', 'firstname' => 'Test', 'lastname' => 'Customer'], $order);
        $session = OrderSession::create(['cart_id' => 42, 'id_carrier' => 1, 'customer' => $customer], $order);
        $this->expectException(HarnessQuoteException::class);
        $session->addCartLineItem(['id_product' => 42, 'price_wt' => 1, 'quantity' => 1, 'requires_harness_quote' => true]);
    }

    public function testVerifiedCartLinesUseNativeGrossTotalAndBindTheirCustomization(): void
    {
        $order = $this->createMock(Order::class);
        $customer = CustomerEntity::create(['email' => 'test@example.com', 'firstname' => 'Test', 'lastname' => 'Customer'], $order);
        $session = OrderSession::create(['cart_id' => 42, 'id_carrier' => 1, 'customer' => $customer], $order);
        $harness = [
            'productId' => 42, 'currency' => 'EUR', 'amountEurCents' => 7400,
            'configurationHash' => str_repeat('a', 64),
        ];
        $session->addCartLineItem([
            'id_product' => 42, 'id_customization' => 19, 'name' => 'Pettorina',
            'price_tax_excl' => 74, 'price_wt' => 81.7701, 'total_wt' => 245.32, 'quantity' => 3,
            'requires_harness_quote' => true, 'harness' => $harness,
        ]);
        $lines = $session->getLineItems();
        self::assertCount(2, $lines);
        self::assertEqualsWithDelta(245.32, $session->total(), 0.00001);
        self::assertSame('19', $lines[0]['price_data']['product_data']['metadata']['id_customization']);
        self::assertSame($harness['configurationHash'], $lines[0]['price_data']['product_data']['metadata']['harness_configuration_hash']);
    }
}
