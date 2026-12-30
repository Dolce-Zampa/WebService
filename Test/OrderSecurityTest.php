<?php
declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Mockery;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Entities\CartEntity;
use PS\Webservice\Domain\Entities\OrderEntity;
use PS\Webservice\Http\Controller\OrderController;
use PS\Webservice\Repositories\PrestashopRepository;
use PS\Webservice\Service\Payments\PaymentGatewayInterface;
use PS\Webservice\Service\PS\Cart;
use PS\Webservice\Service\PS\Order;
use PS\Webservice\Service\PS\Product;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class OrderSecurityTest extends TestCase
{
    private $cache;
    private $taggedCache;
    private ?string $previousStripeShippingRates = null;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();

        $this->cache = $this->createMock(\Illuminate\Cache\Repository::class);
        $this->taggedCache = $this->createMock(\Illuminate\Cache\TaggedCache::class);

        $this->cache
            ->method('tags')
            ->willReturn($this->taggedCache);

        $this->taggedCache
            ->method('tags')
            ->willReturn($this->taggedCache);

        \Illuminate\Support\Facades\Facade::setFacadeApplication([
            'cache' => $this->cache,
            'log' => $this->createMock(\Psr\Log\LoggerInterface::class),
            'queue-service' => $this->createMock(\PS\Webservice\Service\RedisQueue::class)
        ]);
        $this->previousStripeShippingRates = $_ENV['STRIPE_SHIPPING_RATE_IDS'] ?? null;
        $_ENV['STRIPE_SHIPPING_RATE_IDS'] = '{"2":"shr_testCarrier2"}';
        
        // create table webserviceapi_configurator
        \Illuminate\Database\Capsule\Manager::schema()->dropIfExists('webserviceapi_configurator');
        \Illuminate\Database\Capsule\Manager::schema()->create('webserviceapi_configurator', function ($table) {
            $table->integer('id_product')->primary();
            $table->string('json');
            $table->integer('active');
            $table->integer('id_shop');
        });
    }

    protected function tearDown(): void
    {
        if ($this->previousStripeShippingRates === null) {
            unset($_ENV['STRIPE_SHIPPING_RATE_IDS']);
        } else {
            $_ENV['STRIPE_SHIPPING_RATE_IDS'] = $this->previousStripeShippingRates;
        }
        parent::tearDown();
    }

    private function createOrderController(
        Order $orderService,
        ?PaymentGatewayInterface $stripeService = null,
        ?PrestashopRepository $customerRepository = null
    ): OrderController
    {
        $stripe = $stripeService ?? $this->createMock(PaymentGatewayInterface::class);
        return new OrderController($orderService, $stripe, $customerRepository);
    }

    // -------------------------------------------------------- order read ownership

    public function test_order_history_does_not_allow_another_customers_history(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrderListFromUserId'])
            ->getMock();
        $orderService->expects($this->never())->method('getOrderListFromUserId');

        $customerRepository = $this->createMock(PrestashopRepository::class);
        $customerRepository->expects($this->once())
            ->method('findUserIdFromSub')
            ->with('cognito-subject')
            ->willReturn(5);

        $controller = $this->createOrderController($orderService, null, $customerRepository);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->with('user_id')->willReturn('cognito-subject');
        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->orderHistory($request, $response, ['customerId' => 6]);

        $this->assertSame(404, $result->getStatusCode());
    }

    public function test_order_history_uses_the_authenticated_customers_id(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrderListFromUserId'])
            ->getMock();
        $orderService->expects($this->once())
            ->method('getOrderListFromUserId')
            ->with('5')
            ->willReturn([]);

        $customerRepository = $this->createMock(PrestashopRepository::class);
        $customerRepository->method('findUserIdFromSub')->with('cognito-subject')->willReturn(5);

        $controller = $this->createOrderController($orderService, null, $customerRepository);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->with('user_id')->willReturn('cognito-subject');
        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->orderHistory($request, $response, ['customerId' => '5']);

        $this->assertSame(200, $result->getStatusCode());
    }

    public function test_order_detail_does_not_allow_another_customers_order(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['orderDetails'])
            ->getMock();
        $order = $this->createMock(OrderEntity::class);
        $order->method('toArray')->willReturn(['id' => 100, 'id_customer' => 6]);
        $orderService->expects($this->once())
            ->method('orderDetails')
            ->with('100')
            ->willReturn($order);

        $customerRepository = $this->createMock(PrestashopRepository::class);
        $customerRepository->method('findUserIdFromSub')->with('cognito-subject')->willReturn(5);

        $controller = $this->createOrderController($orderService, null, $customerRepository);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->with('user_id')->willReturn('cognito-subject');
        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->getOrder($request, $response, ['orderId' => '100']);

        $this->assertSame(404, $result->getStatusCode());
    }

    // -------------------------------------------------------- confirmOrder polling

    public function test_confirm_order_returns_400_when_cart_id_is_invalid(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrderByCartId'])
            ->getMock();

        $orderService->expects($this->never())->method('getOrderByCartId');

        $controller = $this->createOrderController($orderService);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn([]);
        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->confirmOrder($request, $response, []);

        $this->assertSame(400, $result->getStatusCode());
    }

    public function test_confirm_order_returns_202_while_waiting_for_order(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrderByCartId'])
            ->getMock();

        $orderService->expects($this->once())
            ->method('getOrderByCartId')
            ->with(42, 5, null)
            ->willReturn(null);

        $customerRepository = $this->createMock(PrestashopRepository::class);
        $customerRepository->method('findUserIdFromSub')->with('buyer')->willReturn(5);
        $controller = $this->createOrderController($orderService, null, $customerRepository);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->with('user_id')->willReturn('buyer');
        $request->method('getParsedBody')->willReturn(['id_cart' => 42, 'id_customer' => 5]);
        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->confirmOrder($request, $response, []);

        $this->assertSame(202, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertFalse($body['data']['success']);
        $this->assertSame('pending', $body['data']['status']);
    }

    public function test_confirm_order_returns_success_true_only_for_payment_accepted_state(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrderByCartId'])
            ->getMock();

        $orderEntity = $this->createMock(OrderEntity::class);
        $orderEntity->method('toArray')->willReturn([
            'id' => 100,
            'id_cart' => 42,
            'current_state' => 2,
        ]);

        $orderService->expects($this->once())
            ->method('getOrderByCartId')
            ->with(42, 5, null)
            ->willReturn($orderEntity);

        $customerRepository = $this->createMock(PrestashopRepository::class);
        $customerRepository->method('findUserIdFromSub')->with('buyer')->willReturn(5);
        $controller = $this->createOrderController($orderService, null, $customerRepository);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->with('user_id')->willReturn('buyer');
        $request->method('getParsedBody')->willReturn(['id_cart' => 42, 'id_customer' => 5]);
        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->confirmOrder($request, $response, []);

        $this->assertSame(200, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertTrue($body['data']['success']);
    }

    public function test_confirm_order_returns_success_false_for_non_accepted_state(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrderByCartId'])
            ->getMock();

        $orderEntity = $this->createMock(OrderEntity::class);
        $orderEntity->method('toArray')->willReturn([
            'id' => 100,
            'id_cart' => 42,
            'current_state' => 3,
        ]);

        $orderService->expects($this->once())
            ->method('getOrderByCartId')
            ->with(42, 5, null)
            ->willReturn($orderEntity);

        $customerRepository = $this->createMock(PrestashopRepository::class);
        $customerRepository->method('findUserIdFromSub')->with('buyer')->willReturn(5);
        $controller = $this->createOrderController($orderService, null, $customerRepository);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->with('user_id')->willReturn('buyer');
        $request->method('getParsedBody')->willReturn(['id_cart' => 42, 'id_customer' => 5]);
        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->confirmOrder($request, $response, []);

        $this->assertSame(200, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertFalse($body['data']['success']);
    }

    public function test_confirm_order_returns_500_when_order_state_is_missing(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrderByCartId'])
            ->getMock();

        $orderEntity = $this->createMock(OrderEntity::class);
        $orderEntity->method('toArray')->willReturn([
            'id' => 100,
            'id_cart' => 42,
        ]);

        $orderService->expects($this->once())
            ->method('getOrderByCartId')
            ->with(42, 5, null)
            ->willReturn($orderEntity);

        $customerRepository = $this->createMock(PrestashopRepository::class);
        $customerRepository->method('findUserIdFromSub')->with('buyer')->willReturn(5);
        $controller = $this->createOrderController($orderService, null, $customerRepository);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->with('user_id')->willReturn('buyer');
        $request->method('getParsedBody')->willReturn(['id_cart' => 42, 'id_customer' => 5]);
        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->confirmOrder($request, $response, []);

        $this->assertSame(500, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertFalse($body['success']);
    }

    // -------------------------------------------------------- createOrder ownership

    public function test_create_order_does_not_ignore_a_gift_card_and_create_a_full_price_checkout(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId'])
            ->getMock();
        $orderService->expects($this->never())->method('getCartFromId');

        $paymentService = $this->createMock(PaymentGatewayInterface::class);
        $paymentService->expects($this->never())->method('createPaymentSession');

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn([
            'id_cart' => 10,
            'id_customer' => 5,
            'id_carrier' => 2,
            'gift_card' => 'sensitive-gift-card-code',
        ]);

        $result = $this->createOrderController($orderService, $paymentService)
            ->createOrder($request, $this->createMock(ResponseInterface::class), []);

        $this->assertSame(503, $result->getStatusCode());
        $this->assertSame(['code' => 'temporarily_unavailable'], json_decode((string) $result->getBody(), true)['data']['error']);
        $this->assertStringNotContainsString('sensitive-gift-card-code', (string) $result->getBody());
    }

    public function test_create_order_returns_403_when_no_owner_id_provided(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId'])
            ->getMock();

        $orderService->expects($this->never())->method('getCartFromId');

        $controller = $this->createOrderController($orderService);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn([
            'id_cart' => 10,
            'id_carrier' => 2,
        ]);
        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->createOrder($request, $response, []);

        $this->assertSame(403, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertArrayHasKey('error', $body['data']);
    }

    public function test_create_order_returns_404_when_cart_not_found_for_owner(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId'])
            ->getMock();

        $orderService->expects($this->once())
            ->method('getCartFromId')
            ->with(10, 5, null)
            ->willReturn(null);

        $customerRepository = $this->createMock(PrestashopRepository::class);
        $customerRepository->method('findUserIdFromSub')->with('buyer')->willReturn(5);
        $controller = $this->createOrderController($orderService, null, $customerRepository);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->with('user_id')->willReturn('buyer');
        $request->method('getParsedBody')->willReturn([
            'id_cart' => 10,
            'id_customer' => 5,
            'id_carrier' => 2,
        ]);
        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->createOrder($request, $response, []);

        $this->assertSame(404, $result->getStatusCode());
    }

    public function test_create_order_rejects_a_missing_carrier_before_creating_checkout(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId'])
            ->getMock();
        $orderService->expects($this->once())->method('getCartFromId')
            ->willReturn(CartEntity::create(['id' => 10, 'id_customer' => 5, 'products' => [['id_product' => 1]], 'is_virtual' => false], $orderService));

        $customerRepository = $this->createMock(PrestashopRepository::class);
        $customerRepository->method('findUserIdFromSub')->with('buyer')->willReturn(5);
        $controller = $this->createOrderController($orderService, null, $customerRepository);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->with('user_id')->willReturn('buyer');
        $request->method('getParsedBody')->willReturn([
            'id_cart' => 10,
            'id_customer' => 5,
        ]);

        $result = $controller->createOrder($request, $this->createMock(ResponseInterface::class), []);

        $this->assertSame(422, $result->getStatusCode());
        $this->assertSame(
            'A valid carrier ID is required',
            json_decode((string) $result->getBody(), true)['data']['error']
        );
    }

    // -------------------------------------------------------- server-side prices

    public static function serverCartShippingCases(): array
    {
        return [
            'free shipping from cart' => ['119.99', '29.90', 2, 0.0],
            'cart shipping price' => ['30.00', '38.99', 2, 4.55],
            'different cart shipping price' => ['30.00', '39.00', 2, 3.32],
            'free shipping over threshold' => ['30.00', '39.01', 2, 0.0],
            'free shipping for quantity' => ['33.00', '0.00', 3, 0.0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('serverCartShippingCases')]
    public function test_create_order_uses_server_cart_variant_prices_and_ignores_frontend_prices(
        string $firstPrice, string $secondPrice, int $firstQuantity, float $expectedShipping
    ): void
    {
        $this->taggedCache
            ->method('has')
            ->willReturn(true);

        $this->taggedCache
            ->method('get')
            ->willReturn(true);

        $serviceMock = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId', 'getProductPriceById', 'getProductById', 'prepareCouponCart'])
            ->getMock();

        $cartServiceStub = $this->getMockBuilder(Cart::class)
            ->disableOriginalConstructor()
            ->getMock();

        $cartEntity = CartEntity::create([
            'id' => 10,
            'id_customer' => 5,
            'id_carrier' => 2,
            'products' => [
                ['id_product' => 7, 'id_product_attribute' => 665, 'quantity' => $firstQuantity, 'name' => 'Croquette', 'attributes' => 'Formato: 12 kg', 'reference' => 'CROQ-12', 'price_wt' => $firstPrice],
                ['id_product' => 7, 'id_product_attribute' => 666, 'quantity' => 1, 'name' => 'Croquette', 'attributes' => 'Formato: 3 kg', 'reference' => 'CROQ-3', 'price_wt' => $secondPrice],
            ],
            'totals' => ['shipping_tax_incl' => $expectedShipping],
        ], $cartServiceStub);
        $serviceMock->expects($this->once())
            ->method('getCartFromId')
            ->with('10', '5', null)
            ->willReturn($cartEntity);
        $serviceMock->expects($this->once())
            ->method('prepareCouponCart')
            ->with(10, '5', null, 2, [], $this->isType('array'))
            ->willReturn($cartEntity);

        // The catalog's base price must not replace the selected variant's server cart price.
        $serviceMock->expects($this->never())->method('getProductPriceById');
        $serviceMock->expects($this->never())->method('getProductById');

        $stripe = $this->createMock(PaymentGatewayInterface::class);
        $stripe->expects($this->once())
            ->method('createPaymentSession')
            ->willReturnCallback(function (\PS\Webservice\Domain\Object\OrderSession $session) use ($firstPrice, $secondPrice, $firstQuantity, $expectedShipping): string {
                $lines = array_values(array_filter($session->getLineItems(),
                    static fn (array $line): bool => isset($line['price_data']['product_data']['metadata']['id_product'])));
                $this->assertCount(2, $lines);
                foreach ([[665, (int) round((float) $firstPrice * 100), $firstQuantity, 'Formato: 12 kg', 'CROQ-12'], [666, (int) round((float) $secondPrice * 100), 1, 'Formato: 3 kg', 'CROQ-3']] as $index => $expected) {
                    [$variantId, $amount, $quantity, $attributes, $reference] = $expected;
                    $line = $lines[$index];
                    $product = $line['price_data']['product_data'];
                    $this->assertSame('7', $product['metadata']['id_product']);
                    $this->assertSame((string) $variantId, $product['metadata']['id_product_attribute']);
                    $this->assertSame($amount, $line['price_data']['unit_amount']);
                    $this->assertSame($quantity, $line['quantity']);
                    $this->assertSame('Croquette - ' . $attributes, $product['name']);
                    $this->assertSame($reference, $product['description']);
                }
                $shippingLines = array_values(array_filter($session->getLineItems(),
                    static fn (array $line): bool => !isset($line['price_data']['product_data']['metadata']['id_product'])));
                if ($expectedShipping > 0) {
                    $this->assertCount(1, $shippingLines);
                    $this->assertSame((int) round($expectedShipping * 100), $shippingLines[0]['price_data']['unit_amount']);
                } else {
                    $this->assertCount(0, $shippingLines);
                }
                return 'https://example.com/checkout';
            });
        $customerRepository = $this->createMock(PrestashopRepository::class);
        $customerRepository->method('findUserIdFromSub')->with('buyer')->willReturn(5);
        $controller = $this->createOrderController($serviceMock, $stripe, $customerRepository);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->with('user_id')->willReturn('buyer');
        $request->method('getParsedBody')->willReturn([
            'id' => 1,
            'id_cart' => 10,
            'id_customer' => 5,
            'id_carrier' => 2,
            'shipping_expected_cents' => (int) round($expectedShipping * 100),
            'id_lang' => 1,
            'payment_module' => 'webserviceapi',
            'reference' => 'REF123',
            'current_state' => 2,
            'date_add' => '2026-01-01',
            // Deliberately forged frontend amounts and variants must be ignored.
            'products' => [['id_product' => 7, 'id_product_attribute' => 999, 'quantity' => 1, 'price_wt' => '0.01']],
            'total_paid_tax_incl' => 0.01,
            'total_paid_tax_excl' => 20.00,
            'delivery_address' => ['address1' => 'Via Main', 'city' => 'Roma', 'id_country' => 10],
            'invoice_address' => ['address1' => 'Via Main', 'city' => 'Roma', 'id_country' => 10],
            'customer' => [
                'id_customer' => 5,
                'firstname' => 'Mario',
                'lastname' => 'Rossi',
                'email' => 'mario@example.com',
                'phone' => '123456789',
                'delivery_address' => ['address1' => 'Via Main', 'city' => 'Roma', 'id_country' => 10],
                'invoice_address' => ['address1' => 'Via Main', 'city' => 'Roma', 'id_country' => 10],
            ],
        ]);
        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->createOrder($request, $response, []);

        $this->assertSame(201, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertSame('https://example.com/checkout', $body['data']['payment_url']);
        $this->assertSame(2, $body['data']['order']['id_carrier']);
        $this->assertSame($expectedShipping, (float) $body['data']['order']['totals']['shipping_tax_incl']);
    }

    // -------------------------------------------------------- initiatePayment ownership

    public function test_checkout_rejects_a_changed_shipping_quote_before_payment(): void
    {
        $service = $this->getMockBuilder(Order::class)->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId', 'prepareCouponCart'])->getMock();
        $cart = CartEntity::create([
            'id' => 10, 'id_customer' => 5, 'products' => [['id_product' => 7, 'name' => 'Collare', 'quantity' => 1, 'price_wt' => 25]],
            'totals' => ['shipping_tax_incl' => 7.80], 'cart_rules' => [],
        ], $service);
        $service->method('getCartFromId')->willReturn($cart);
        $service->method('prepareCouponCart')->willReturn($cart);
        $stripe = $this->createMock(PaymentGatewayInterface::class);
        $stripe->expects($this->never())->method('createPaymentSession');
        $customerRepository = $this->createMock(PrestashopRepository::class);
        $customerRepository->method('findUserIdFromSub')->with('buyer')->willReturn(5);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->with('user_id')->willReturn('buyer');
        $request->method('getParsedBody')->willReturn([
            'id_cart' => 10, 'id_customer' => 5, 'id_carrier' => 20, 'id_lang' => 1,
            'shipping_expected_cents' => 390,
            'customer' => ['firstname' => 'Ada', 'lastname' => 'Rossi', 'email' => 'ada@example.com'],
            'delivery_address' => ['address1' => 'Via Roma', 'city' => 'Roma', 'id_country' => 10],
            'invoice_address' => ['address1' => 'Via Roma', 'city' => 'Roma', 'id_country' => 10],
        ]);
        $response = $this->createOrderController($service, $stripe, $customerRepository)->createOrder($request, $this->createMock(ResponseInterface::class), []);
        self::assertSame(409, $response->getStatusCode());
    }

    public function test_initiate_payment_returns_403_when_no_owner_id_provided(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId'])
            ->getMock();

        $orderService->expects($this->never())->method('getCartFromId');

        $controller = $this->createOrderController($orderService);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn([
            'id_cart' => 10,
        ]);
        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->initiatePayment($request, $response, []);

        $this->assertSame(403, $result->getStatusCode());
    }

    public function test_initiate_payment_returns_400_when_no_cart_id(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId'])
            ->getMock();

        $orderService->expects($this->never())->method('getCartFromId');

        $controller = $this->createOrderController($orderService);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn([
            'id_customer' => 5,
            // no id_cart
        ]);
        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->initiatePayment($request, $response, []);

        $this->assertSame(400, $result->getStatusCode());
    }

    public function test_initiate_payment_returns_404_when_cart_not_found_for_owner(): void
    {
        $orderService = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId'])
            ->getMock();

        $orderService->expects($this->once())
            ->method('getCartFromId')
            ->with(10, 5, null)
            ->willReturn(null);

        $controller = $this->createOrderController($orderService);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn([
            'id_cart' => 10,
            'id_customer' => 5,
        ]);
        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->initiatePayment($request, $response, []);

        $this->assertSame(404, $result->getStatusCode());
    }
}
