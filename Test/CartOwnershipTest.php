<?php
declare(strict_types=1);

use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use PS\Webservice\Domain\Entities\CartEntity;
use PS\Webservice\Http\Controller\CartController;
use PS\Webservice\Repositories\PrestashopRepository;
use PS\Webservice\Service\Necklace\NecklacePreviewAccess;
use PS\Webservice\Service\PS\Cart;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class CartOwnershipTest extends TestCase
{
    /** @var array<string, array{env: array{0: bool, 1: mixed}, server: array{0: bool, 1: mixed}}> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['PURCHASE_PROTECTION_CHECKOUT_ENABLED'] as $key) {
            $this->originalEnv[$key] = [
                'env' => [array_key_exists($key, $_ENV), $_ENV[$key] ?? null],
                'server' => [array_key_exists($key, $_SERVER), $_SERVER[$key] ?? null],
            ];
            $_ENV[$key] = $_SERVER[$key] = 'false';
        }
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(['log' => new \Psr\Log\NullLogger()]);
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $sources) {
            foreach (['env', 'server'] as $source) {
                [$existed, $value] = $sources[$source];
                if ($source === 'env') {
                    if ($existed) $_ENV[$key] = $value; else unset($_ENV[$key]);
                } else {
                    if ($existed) $_SERVER[$key] = $value; else unset($_SERVER[$key]);
                }
            }
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------ getCart

    public function test_get_cart_returns_403_when_no_owner_id_provided(): void
    {
        $cartService = $this->getMockBuilder(Cart::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId'])
            ->getMock();

        // getCartFromId should never be called when ownership info is missing
        $cartService->expects($this->never())->method('getCartFromId');

        $controller = new CartController($cartService);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn([]);

        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->getCart($request, $response, ['cartId' => 42]);

        $this->assertSame(403, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertArrayHasKey('error', $body['data']);
    }

    public function test_get_cart_returns_404_when_cart_does_not_belong_to_customer(): void
    {
        $cartService = $this->getMockBuilder(Cart::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId'])
            ->getMock();

        $cartService->expects($this->never())->method('getCartFromId');

        $customers = $this->createMock(PrestashopRepository::class);
        $customers->method('findUserIdFromSub')->with('customer-sub')->willReturn(5);
        $controller = new CartController($cartService, null, $customers);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['id_customer' => 99]);
        $request->method('getAttribute')->with('user_id')->willReturn('customer-sub');

        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->getCart($request, $response, ['cartId' => 42]);

        $this->assertSame(404, $result->getStatusCode());
    }

    public function test_get_cart_returns_404_when_cart_does_not_belong_to_guest(): void
    {
        $cartService = $this->getMockBuilder(Cart::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId'])
            ->getMock();

        $cartService->expects($this->once())
            ->method('getCartFromId')
            ->with(42, null, 7)
            ->willReturn(null);

        $controller = new CartController($cartService);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['id_guest' => 7]);

        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->getCart($request, $response, ['cartId' => 42]);

        $this->assertSame(404, $result->getStatusCode());
    }

    public function test_get_cart_returns_200_for_verified_owner(): void
    {
        $cartService = $this->getMockBuilder(Cart::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId'])
            ->getMock();

        $stubCartService = $this->getMockBuilder(Cart::class)
            ->disableOriginalConstructor()
            ->getMock();

        $cartEntity = CartEntity::create(
            ['id' => 42, 'id_customer' => 5, 'products' => []],
            $stubCartService
        );

        $cartService->expects($this->once())
            ->method('getCartFromId')
            ->with(42, 5, null)
            ->willReturn($cartEntity);

        $customers = $this->createMock(PrestashopRepository::class);
        $customers->method('findUserIdFromSub')->with('customer-sub')->willReturn(5);
        $controller = new CartController($cartService, null, $customers);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['id_customer' => 5]);
        $request->method('getAttribute')->with('user_id')->willReturn('customer-sub');

        $response = $this->createMock(ResponseInterface::class);

        $result = $controller->getCart($request, $response, ['cartId' => 42]);

        $this->assertSame(200, $result->getStatusCode());
    }

    public function test_get_cart_refuses_guest_without_ownership_proof_when_protection_is_enabled(): void
    {
        $_ENV['PURCHASE_PROTECTION_CHECKOUT_ENABLED'] = $_SERVER['PURCHASE_PROTECTION_CHECKOUT_ENABLED'] = 'true';
        $cartService = $this->getMockBuilder(Cart::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId'])
            ->getMock();
        $cartService->expects($this->never())->method('getCartFromId');

        $controller = new CartController($cartService);
        $request = (new \GuzzleHttp\Psr7\ServerRequest('GET', '/api/cart/42'))
            ->withQueryParams(['id_guest' => 7]);
        $result = $controller->getCart($request, new \GuzzleHttp\Psr7\Response(), ['cartId' => 42]);

        $this->assertSame(404, $result->getStatusCode());
    }

    public function test_get_cart_accepts_guest_with_ownership_proof_when_protection_is_enabled(): void
    {
        $_ENV['PURCHASE_PROTECTION_CHECKOUT_ENABLED'] = $_SERVER['PURCHASE_PROTECTION_CHECKOUT_ENABLED'] = 'true';
        $db = new Manager();
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->setAsGlobal();
        $connection = $db->getConnection();
        $connection->statement('CREATE TABLE cart (id_cart INT, id_guest INT, id_customer INT)');
        $connection->statement('CREATE TABLE webserviceapi_necklace_guest_owner (id_cart INT, token_hash TEXT)');
        $connection->table('cart')->insert(['id_cart' => 42, 'id_guest' => 7, 'id_customer' => 0]);
        $key = str_repeat('a', 64);
        $connection->table('webserviceapi_necklace_guest_owner')
            ->insert(['id_cart' => 42, 'token_hash' => hash('sha256', $key)]);

        $cartService = $this->getMockBuilder(Cart::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCartFromId'])
            ->getMock();
        $stubCartService = $this->getMockBuilder(Cart::class)
            ->disableOriginalConstructor()
            ->getMock();
        $cartEntity = CartEntity::create(['id' => 42, 'id_customer' => 0, 'products' => []], $stubCartService);
        $cartService->expects($this->once())->method('getCartFromId')
            ->with(42, null, 7)->willReturn($cartEntity);

        $controller = new CartController($cartService, null, null, new NecklacePreviewAccess($connection));
        $request = (new \GuzzleHttp\Psr7\ServerRequest('GET', '/api/cart/42'))
            ->withQueryParams(['id_guest' => 7])
            ->withHeader('X-Necklace-Preview-Key', $key);
        $result = $controller->getCart($request, new \GuzzleHttp\Psr7\Response(), ['cartId' => 42]);

        $this->assertSame(200, $result->getStatusCode());
    }
}
