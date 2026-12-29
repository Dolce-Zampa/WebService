<?php
declare(strict_types=1);
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NecklacePreviewOwnershipTest extends TestCase
{
    protected function setUp(): void
    {
        require __DIR__ . '/stubs/necklace-cart-runtime.php';
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/classes/MlabNecklacePreview.php';
        Db::getInstance()->execute('CREATE TABLE ps_webserviceapi_necklace_guest_owner (id_cart INTEGER PRIMARY KEY, token_hash TEXT)');
    }
    public function test_new_guest_capability_is_random_hashed_and_not_in_serialized_lookup(): void
    {
        $cart = new Cart(); $cart->id_customer = 0;
        $key = MlabNecklacePreview::issueOwnerKey($cart);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $key);
        self::assertSame(hash('sha256', $key), Db::getInstance()->getValue('SELECT token_hash FROM ps_webserviceapi_necklace_guest_owner WHERE id_cart=20'));
        self::assertArrayNotHasKey('preview_access_key', MlabNecklacePreview::cartData($cart));
        self::assertNull(MlabNecklacePreview::issueOwnerKey(new Cart(21)));
    }
    public function test_native_guest_cart_needs_dedicated_capability_even_when_native_secure_key_is_known(): void
    {
        Cart::$owners[20] = 0; Cart::$owners[21] = 0;
        $key = MlabNecklacePreview::issueOwnerKey(new Cart(20));
        self::assertSame(20, MlabNecklacePreview::ownedCart(['id' => 20, 'previewAccessKey' => $key], 0, 1)->id);
        foreach ([['id' => 20, 'secureKey' => 'native-secure-key'], ['id' => 21, 'previewAccessKey' => $key],
            ['id' => 20, 'previewAccessKey' => $key, 'secureKey' => 'wrong']] as $input) {
            try { MlabNecklacePreview::ownedCart($input, 0, 1); self::fail('Guest capability missing or wrong'); }
            catch (MlabFactoryApiException $error) { self::assertSame(403, $error->getStatusCode()); }
        }
    }
    public function test_registered_owner_must_match_and_closed_cart_cannot_generate(): void
    {
        self::assertSame(20, MlabNecklacePreview::ownedCart(['id' => 20], 9, 1)->id);
        foreach ([[['id' => 20], 8, 1, 403], [['id' => 20], 9, 2, 409]] as [$input, $customer, $shop, $status]) {
            try { MlabNecklacePreview::ownedCart($input, $customer, $shop); self::fail('Foreign cart accepted'); }
            catch (MlabFactoryApiException $error) { self::assertSame($status, $error->getStatusCode()); }
        }
        Db::getInstance()->execute('INSERT INTO ps_orders VALUES(501,20)');
        try { MlabNecklacePreview::ownedCart(['id' => 20], 9, 1); self::fail('Ordered cart accepted'); }
        catch (MlabFactoryApiException $error) { self::assertSame(409, $error->getStatusCode()); }
    }
}
