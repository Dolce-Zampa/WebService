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

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testGuestConfirmationRetryAcceptsOnlyTheGuestDerivedCustomer(): void
    {
        require __DIR__ . '/stubs/cart-transfer-runtime.php';
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/controllers/front/order.php';
        $db = Db::getInstance();
        $db->execute("INSERT INTO ps_cart VALUES (50,77,13,'guest-key',4,4,3),(51,78,13,'guest-key',4,4,3),(52,79,13,'guest-key',4,4,3)");
        Customer::$rows = [
            77 => ['is_guest' => 1, 'email' => 'guest@example.test'],
            78 => ['is_guest' => 0, 'email' => 'buyer@example.test'],
            79 => ['is_guest' => 0, 'email' => 'other@example.test'],
        ];
        $order = new webserviceapiorderModuleFrontController();
        $assertOwner = new ReflectionMethod($order, 'assertConfirmationOwner');

        // A guest customer already attached by the first guest flow may retry.
        $assertOwner->invoke($order, new Cart(50), ['id_guest' => 13], false);
        // A registered account matching the checkout email may also retry.
        $assertOwner->invoke($order, new Cart(51), ['id_guest' => 13, 'email' => ' Buyer@Example.TEST '], false);

        foreach ([
            [new Cart(50), ['id_guest' => 14]],
            [new Cart(51), ['id_guest' => 13]],
            [new Cart(52), ['id_guest' => 13, 'email' => 'buyer@example.test']],
        ] as [$cart, $payload]) {
            try {
                $assertOwner->invoke($order, $cart, $payload, false);
                self::fail('Guest confirmation accepted a cart owned by another customer.');
            } catch (MlabFactoryApiException $error) {
                self::assertSame(409, $error->getStatusCode());
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testClaimRemovesThePurchaseProtectionLineAndCartRules(): void
    {
        require __DIR__ . '/stubs/cart-transfer-runtime.php';
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/controllers/front/cart.php';
        Configuration::$values['PURCHASE_PROTECTION_PRODUCT_ID'] = '99';
        SpecificPrice::$deletedByIdCart = [];
        SpecificPrice::$flushCalls = 0;
        $db = Db::getInstance();
        $db->execute("INSERT INTO ps_cart VALUES (42,0,13,'guest-key',4,4,3)");
        $db->execute('INSERT INTO ps_cart_product VALUES (42,7,8,11,2),(42,99,0,0,1)');
        $db->execute('INSERT INTO ps_cart_cart_rule VALUES (42,7),(42,8)');
        $key = str_repeat('a', 64);
        $db->pdo->prepare('INSERT INTO ps_webserviceapi_necklace_guest_owner VALUES (42,?)')->execute([hash('sha256', $key)]);

        $controller = new class extends webserviceapicartModuleFrontController {
            public function claim(string $key, int $customer): Cart
            {
                $this->context = (object) ['shop' => (object) ['id' => 1]];
                return $this->claimGuestCart(['id_cart' => 42, 'id_customer' => $customer, 'previewAccessKey' => $key]);
            }
        };
        $cart = $controller->claim($key, 5);

        self::assertSame(5, $cart->id_customer);
        self::assertSame(0, $cart->id_guest);
        self::assertSame([7], array_column($cart->getProducts(), 'id_product'));
        self::assertSame([], $db->executeS('SELECT * FROM ps_cart_cart_rule WHERE id_cart=42'));
        self::assertSame([[42, 99, 0]], SpecificPrice::$deletedByIdCart);
        self::assertSame(1, SpecificPrice::$flushCalls);
    }
}
