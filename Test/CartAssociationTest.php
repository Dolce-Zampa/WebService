<?php
declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Entities\CartEntity;
use PS\Webservice\Http\Controller\CartController;
use PS\Webservice\Repositories\PrestashopRepository;
use PS\Webservice\Service\Necklace\NecklacePreviewAccess;
use PS\Webservice\Service\Payments\PaymentGatewayInterface;
use PS\Webservice\Service\PS\Cart;
use PS\Webservice\Service\PurchaseProtection\CartPaymentGuard;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CartAssociationTest extends TestCase
{
    public static function claims(): array
    {
        return [
            'valid proof' => [true, false, false, 200],
            'already transferred' => [true, false, true, 200],
            'wrong proof' => [false, false, false, 403],
            'paid checkout' => [true, true, false, 409],
        ];
    }

    #[DataProvider('claims')]
    public function testAssociationUsesVerifiedAccountAndKeepsTheOriginalCart(
        bool $validProof, bool $paid, bool $alreadyClaimed, int $status
    ): void {
        $_SERVER['PURCHASE_PROTECTION_CHECKOUT_ENABLED'] = $_ENV['PURCHASE_PROTECTION_CHECKOUT_ENABLED'] = 'true';
        $_SERVER['APP_DISABLE_CACHE'] = $_ENV['APP_DISABLE_CACHE'] = 'false';
        $lock = $this->createMock(\Illuminate\Contracts\Cache\Lock::class);
        $lock->method('get')->willReturn(true);
        $store = $this->createMock(RedisStore::class);
        $store->expects(self::once())->method('lock')->with('purchase-protection-cart:42', 0)->willReturn($lock);
        Facade::setFacadeApplication([
            'cache' => new Repository($store),
            'log' => new \Psr\Log\NullLogger(),
        ]);

        $capsule = new Manager();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        $db = $capsule->getConnection();
        $db->statement('CREATE TABLE cart (id_cart INT, id_guest INT, id_customer INT)');
        $db->statement('CREATE TABLE webserviceapi_necklace_guest_owner (id_cart INT, token_hash TEXT)');
        $db->statement('CREATE TABLE protection_cart_mutations (cart_id INT)');
        $db->statement('CREATE TABLE stripe_checkout_snapshots (cart_id INT, checkout_session_id TEXT, order_id INT,
            gift_card_reservation_id TEXT, gift_card_payment_verified_at TEXT, gift_card_released_at TEXT)');
        $db->table('cart')->insert(['id_cart' => 42, 'id_guest' => 13, 'id_customer' => 0]);
        $key = str_repeat('a', 64);
        $db->table('webserviceapi_necklace_guest_owner')->insert(['id_cart' => 42, 'token_hash' => hash('sha256', $key)]);
        $db->table('stripe_checkout_snapshots')->insert(['cart_id' => 42, 'checkout_session_id' => 'cs_unpaid',
            'order_id' => $paid ? 77 : null]);

        $carts = $this->createMock(Cart::class);
        $line = ['id_product' => 17, 'id_product_attribute' => 3, 'id_customization' => 19, 'quantity' => 2];
        $adopted = CartEntity::create(['id' => 42, 'id_customer' => 5, 'products' => [$line]], $carts);
        $carts->expects(self::once())->method('openAccountCart')->with(5, 42, true)->willReturn($alreadyClaimed ? $adopted : null);
        $adopts = $validProof && !$paid && !$alreadyClaimed;
        $carts->expects($adopts ? self::once() : self::never())->method('claimGuestCart')->with(42, 5, $key)->willReturn($adopted);
        $payments = $this->createMock(PaymentGatewayInterface::class);
        $payments->expects($adopts ? self::once() : self::never())->method('expireUnpaidSession')->with('cs_unpaid');
        $customers = $this->createMock(PrestashopRepository::class);
        $customers->method('findUserIdFromSub')->with('buyer')->willReturn(5);
        $controller = new CartController($carts, new CartPaymentGuard($capsule, $payments), $customers, new NecklacePreviewAccess($db));
        $request = (new ServerRequest('POST', '/api/cart/42/claim'))->withAttribute('user_id', 'buyer')
            ->withParsedBody(['id_customer' => 999])
            ->withHeader('X-Necklace-Preview-Key', $validProof ? $key : str_repeat('b', 64));
        $result = $controller->claimGuestCart($request, new Response(), ['cartId' => 42]);
        self::assertSame($status, $result->getStatusCode());
        if ($status === 200) {
            $data = json_decode((string) $result->getBody(), true)['data'];
            self::assertSame(5, $data['customer_id']);
            self::assertSame(42, $data['cart']['id']);
            self::assertSame($line, array_intersect_key($data['cart']['products'][0], $line));
        }
    }

    public function testRestoresAccountCartUsingOnlyTheAuthenticatedOwner(): void
    {
        $carts = $this->createMock(Cart::class);
        $open = CartEntity::create(['id' => 99, 'id_customer' => 5, 'products' => []], $carts);
        $carts->expects(self::exactly(2))->method('openAccountCart')->willReturnCallback(
            static function (int $customer, ?int $cart = null) use ($open): ?CartEntity {
                self::assertSame(5, $customer);
                return $cart === null ? $open : null;
            }
        );
        $customers = $this->createMock(PrestashopRepository::class);
        $customers->method('findUserIdFromSub')->with('buyer')->willReturn(5);
        $controller = new CartController($carts, null, $customers);
        $request = (new ServerRequest('GET', '/api/cart/account'))->withQueryParams(['cart_id' => 42, 'id_customer' => 9]);
        self::assertSame(401, $controller->accountCart($request, new Response(), [])->getStatusCode());
        $response = $controller->accountCart($request->withAttribute('user_id', 'buyer'), new Response(), []);
        self::assertSame(99, json_decode((string) $response->getBody(), true)['data']['cart']['id']);
    }
}
