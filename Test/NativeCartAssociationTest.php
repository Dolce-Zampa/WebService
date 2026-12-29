<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class NativeCartAssociationTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTransfersTheOriginalLinesAndLeavesTheAccountCartSeparate(): void
    {
        require __DIR__ . '/stubs/cart-transfer-runtime.php';
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/controllers/front/cart.php';
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/controllers/front/order.php';
        $db = Db::getInstance();
        $db->execute("INSERT INTO ps_cart VALUES (42,0,13,'guest-key',4,4,3),(43,5,0,'account-key',7,7,5)");
        $db->execute('INSERT INTO ps_cart_product VALUES (42,7,8,11,2),(42,7,8,12,3),(43,7,8,44,1)');
        $db->execute('INSERT INTO ps_cart_cart_rule VALUES (42,7),(43,9)');
        $key = str_repeat('a', 64);
        $db->pdo->prepare('INSERT INTO ps_webserviceapi_necklace_guest_owner VALUES (42,?)')->execute([hash('sha256', $key)]);

        $controller = new class extends webserviceapicartModuleFrontController {
            public function claim(string $key, int $customer): Cart
            {
                $this->context = (object) ['shop' => (object) ['id' => 1]];
                return $this->claimGuestCart(['id_cart' => 42, 'id_customer' => $customer, 'previewAccessKey' => $key]);
            }
        };
        try {
            $controller->claim(str_repeat('b', 64), 5);
            self::fail('Cart transferred without its possession proof.');
        } catch (MlabFactoryApiException $error) {
            self::assertSame(403, $error->getStatusCode());
        }
        self::assertSame(0, (new Cart(42))->id_customer);

        $cart = $controller->claim($key, 5);
        self::assertSame(42, $cart->id);
        self::assertSame(5, $cart->id_customer);
        self::assertSame(0, $cart->id_guest);
        self::assertSame('registered-customer-key', $cart->secure_key);
        self::assertSame([0, 0, 0], [$cart->id_address_delivery, $cart->id_address_invoice, $cart->id_carrier]);
        self::assertSame([11, 12], array_column($cart->getProducts(), 'id_customization'));
        self::assertSame([8, 8], array_column($cart->getProducts(), 'id_product_attribute'));
        self::assertSame([2, 3], array_column($cart->getProducts(), 'quantity'));
        self::assertSame([44], array_column((new Cart(43))->getProducts(), 'id_customization'));
        self::assertSame([43], array_column($db->executeS('SELECT id_cart FROM ps_cart_cart_rule'), 'id_cart'));
        self::assertFalse($db->getValue('SELECT token_hash FROM ps_webserviceapi_necklace_guest_owner WHERE id_cart=42'));
        self::assertSame($cart->getProducts(), $controller->claim($key, 5)->getProducts());

        $order = new webserviceapiorderModuleFrontController();
        $assertOwner = new ReflectionMethod($order, 'assertConfirmationOwner');
        $assertOwner->invoke($order, $cart, ['id_customer' => 5], false);
        $this->expectException(MlabFactoryApiException::class);
        $assertOwner->invoke($order, $cart, ['id_guest' => 13], false);
    }
}
