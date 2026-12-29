<?php
declare(strict_types=1);

use PS\Webservice\Domain\Entities\CartEntity;
use PS\Webservice\Http\Controller\CartController;
use PS\Webservice\Repositories\PrestashopRepository;
use PS\Webservice\Service\PS\Cart;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class CartOwnershipTest extends TestCase
{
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
}
