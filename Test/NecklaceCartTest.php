<?php
declare(strict_types=1);
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NecklaceCartTest extends TestCase
{
    protected function setUp(): void { require __DIR__ . '/stubs/necklace-cart-runtime.php'; }
    private function selection(string $name = 'Fido', array $charms = ['heart', 'heart']): array {
        return ['combinationId' => 101 + intdiv(count($charms), 2), 'charms' => $charms, 'tagShape' => 'round', 'letteringType' => 'gold', 'name' => $name];
    }
    private function add($cart, ?array $selection = null, ?string $preview = null): void {
        $selection ??= $this->selection(); if ($preview !== null) $selection['previewId'] = $preview;
        MlabNecklaceCart::mutate($cart, ['id_product' => 10, 'id_product_attribute' => $selection['combinationId'], 'quantity' => 1, 'necklace' => $selection]);
    }
    public function test_same_product_and_count_keep_independent_selections_prices_and_quantities(): void {
        $cart = new Cart(); $this->add($cart); $this->add($cart, $this->selection('Luna', ['paw', 'paw']));
        $products = $cart->getProducts(); self::assertCount(2, $products);
        self::assertNotSame($products[0]['id_customization'], $products[1]['id_customization']);
        self::assertSame(29.0, $products[0]['price_wt']); self::assertSame(28.0, $products[1]['price_wt']);
        MlabNecklaceCart::mutate($cart, ['id_product' => 10, 'id_product_attribute' => 102, 'id_customization' => $products[1]['id_customization'], 'quantity' => 2]);
        self::assertSame(3, (int) $cart->getProducts()[1]['quantity']);
        $rows = MlabNecklaceCart::cartRows($cart);
        self::assertSame('Fido', MlabNecklaceCart::metadata($rows[$products[0]['id_customization']])['selection']['name']);
        self::assertSame('Luna', MlabNecklaceCart::metadata($rows[$products[1]['id_customization']])['selection']['name']);
    }
    public function test_base_only_and_preview_are_optional(): void {
        $cart = new Cart(); $this->add($cart, $this->selection('Fido', []));
        self::assertSame(25.0, $cart->getProducts()[0]['price_wt']);
        $row = array_values(MlabNecklaceCart::cartRows($cart))[0];
        self::assertNull(MlabNecklaceCart::metadata($row)['preview']);
        self::assertSame([], MlabNecklaceCart::cartRows(new Cart(21)));
    }
    public function test_preview_must_match_cart_product_and_current_selection(): void {
        $cart = new Cart(); $selection = $this->selection();
        $preview = MlabNecklaceCart::registerPreview($cart, 10, $selection, 'private/necklace-previews/image.png');
        $this->add($cart, $selection, $preview);
        $meta = MlabNecklaceCart::metadata(array_values(MlabNecklaceCart::cartRows($cart))[0]);
        self::assertSame($preview, $meta['preview']['id']);
        foreach ([[new Cart(21), $selection], [$cart, $this->selection('Luna')]] as [$otherCart, $otherSelection]) {
            try { $this->add($otherCart, $otherSelection, $preview); self::fail('Foreign or stale preview accepted.'); }
            catch (MlabFactoryApiException $error) { self::assertSame(422, $error->getStatusCode()); }
        }
        self::assertCount(1, $cart->getProducts());
    }
    public function test_preview_accepts_existing_generated_image_storage(): void {
        $cart = new Cart(); $selection = $this->selection();
        $key = 'generated-images/necklace_' . str_repeat('a', 48) . '.png';
        $preview = MlabNecklaceCart::registerPreview($cart, 10, $selection, $key);
        $this->add($cart, $selection, $preview);
        $metadata = MlabNecklaceCart::metadata(array_values(MlabNecklaceCart::cartRows($cart))[0]);
        self::assertSame($key, $metadata['preview']['storageKey']);
    }
    public function test_removal_targets_customization_even_when_catalog_is_disabled(): void {
        $cart = new Cart(); $this->add($cart); $this->add($cart, $this->selection('Luna'));
        $products = $cart->getProducts(); Db::getInstance()->execute('UPDATE ps_webserviceapi_configurator SET active=0');
        MlabNecklaceCart::mutate($cart, ['id_product' => 10, 'id_product_attribute' => 102, 'id_customization' => $products[0]['id_customization'], 'quantity' => 1, 'op' => 'down']);
        self::assertCount(1, $cart->getProducts()); self::assertSame($products[1]['id_customization'], $cart->getProducts()[0]['id_customization']);
        self::assertSame(1, (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM ps_webserviceapi_necklace_price'));
    }
    public function test_failed_quantity_update_rolls_back_all_new_personalization_and_price_data(): void {
        $cart = new Cart(); $cart->failUpdate = true;
        try { $this->add($cart); self::fail('Expected failure.'); }
        catch (MlabFactoryApiException $error) { self::assertSame(500, $error->getStatusCode()); }
        foreach (['customization', 'webserviceapi_necklace_cart', 'webserviceapi_necklace_price'] as $table) {
            self::assertSame(0, (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM ps_' . $table));
        }
    }
    public function test_necklace_changes_roll_back_with_the_callers_cart_transaction(): void
    {
        $db = Db::getInstance();
        $cart = new Cart();
        $selection = $this->selection();
        self::assertTrue($db->execute('START TRANSACTION'));
        MlabNecklaceCart::mutate($cart, [
            'id_product' => 10, 'id_product_attribute' => $selection['combinationId'],
            'quantity' => 1, 'necklace' => $selection,
        ], true);
        self::assertCount(1, MlabNecklaceCart::cartRows($cart));
        self::assertTrue($db->execute('ROLLBACK'));
        self::assertCount(0, MlabNecklaceCart::cartRows($cart));
        self::assertSame(0, (int) $db->getValue('SELECT COUNT(*) FROM ps_webserviceapi_necklace_price'));
    }

    public function test_refresh_reprices_current_promotions_but_confirmation_does_not_mutate(): void {
        $cart = new Cart(); $this->add($cart, $this->selection('Fido', ['paw', 'paw']));
        $config = json_decode(file_get_contents(__DIR__ . '/../docs/examples/necklace-configurator.json'), true);
        $config['charms'][1]['promotionalPriceEur'] = 1;
        Db::getInstance()->pdo->prepare('UPDATE ps_webserviceapi_configurator SET json=?')->execute([json_encode($config)]);
        try { MlabNecklaceCart::validateCart($cart, false); self::fail('Stale paid price accepted.'); }
        catch (MlabFactoryApiException $error) { self::assertSame(409, $error->getStatusCode()); }
        self::assertSame(28.0, $cart->getProducts()[0]['price_wt']);
        self::assertTrue(MlabNecklaceCart::validateCart($cart, true));
        self::assertSame(27.0, $cart->getProducts()[0]['price_wt']);
        Product::$base = 20.0; self::assertSame(22.0, $cart->getProducts()[0]['price_wt']);
    }
    public function test_order_snapshot_stays_immutable_and_old_cart_cannot_change(): void {
        $cart = new Cart(); $this->add($cart); $line = $cart->getProducts()[0];
        $db = Db::getInstance();
        $db->insert('orders', ['id_order' => 501, 'id_cart' => 20]);
        $db->insert('order_detail', ['id_order' => 501, 'id_customization' => $line['id_customization'], 'product_id' => 10,
            'product_attribute_id' => 102, 'product_quantity' => 1, 'unit_price_tax_incl' => 29, 'total_price_tax_incl' => 29]);
        $order = new Order(); MlabNecklaceCart::captureOrder($order, $cart);
        $before = MlabNecklaceCart::orderRows($order);
        $db->execute('UPDATE ps_webserviceapi_configurator SET active=0');
        MlabNecklaceCart::captureOrder($order, $cart);
        self::assertSame($before, MlabNecklaceCart::orderRows($order));
        self::assertSame('Fido', array_values($before)[0]['selection']['name']);
        self::assertSame([], MlabNecklaceCart::orderRows(new Order(502)));
        $this->expectException(MlabFactoryApiException::class); $this->add($cart, $this->selection('Luna'));
    }
    public function test_foreign_customization_and_client_notes_are_rejected(): void {
        $cart = new Cart(); $this->add($cart); $line = $cart->getProducts()[0];
        try { MlabNecklaceCart::mutate(new Cart(21), ['id_product' => 10, 'id_product_attribute' => 102,
            'id_customization' => $line['id_customization'], 'quantity' => 1]); self::fail(); }
        catch (MlabFactoryApiException $error) { self::assertSame(422, $error->getStatusCode()); }
        $this->expectException(MlabFactoryApiException::class);
        MlabNecklaceCart::mutate($cart, ['id_product' => 10, 'id_product_attribute' => 102, 'quantity' => 1, 'necklace' => $this->selection(), 'notes' => 'Altered']);
    }

    public function test_confirmation_detects_a_changed_name_even_if_price_and_ids_are_unchanged(): void {
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/controllers/front/order.php';
        $cart = new Cart(); $this->add($cart); $line = $cart->getProducts()[0];
        $rows = MlabNecklaceCart::cartRows($cart);
        $snapshot = ['cart_id' => 20, 'carrier_id' => 3, 'currency' => 'EUR', 'totals' => ['grand_total_cents' => 2900],
            'lines' => [['product_id' => 10, 'product_attribute_id' => 102, 'customization_id' => $line['id_customization'],
                'necklace_hash' => $rows[$line['id_customization']]['configuration_hash'], 'quantity' => 1,
                'unit_amount_tax_incl_cents' => 2900, 'total_amount_tax_incl_cents' => 2900]]];
        $id = str_repeat('a', 32);
        Db::getInstance()->insert('stripe_checkout_snapshots', ['id' => $id, 'verification_payload' => pSQL(json_encode($snapshot), true)]);
        $controller = (new ReflectionClass(webserviceapiorderModuleFrontController::class))->newInstanceWithoutConstructor();
        $verify = new ReflectionMethod($controller, 'assertCheckoutSnapshotMatchesCart');
        $verify->invoke($controller, $cart, $id, 3, 29);
        // Same customization, same quantity, same price: only the selection changes.
        $row = $rows[$line['id_customization']]; $data = json_decode($row['configuration_json'], true);
        $data['selection']['name'] = 'Luna';
        Db::getInstance()->pdo->prepare('UPDATE ps_webserviceapi_necklace_cart SET configuration_json=?, configuration_hash=?')->execute([json_encode($data), MlabNecklaceCart::hash($data)]);
        self::assertSame(29.0, $cart->getOrderTotal());
        self::assertTrue(MlabNecklaceCart::validateCart($cart, false));
        $this->expectException(MlabFactoryApiException::class);
        $this->expectExceptionMessage('Cart products changed');
        $verify->invoke($controller, $cart, $id, 3, 29);
    }

    public function test_disabled_configurator_cannot_be_bypassed_by_omitting_necklace_payload(): void {
        $cart = new Cart(); Db::getInstance()->execute('UPDATE ps_webserviceapi_configurator SET active=0');
        self::assertTrue(MlabNecklaceCart::applies($cart, ['id_product' => 10]));
        $this->expectException(MlabFactoryApiException::class);
        MlabNecklaceCart::mutate($cart, ['id_product' => 10, 'id_product_attribute' => 101, 'quantity' => 1]);
    }

    public function test_unsupported_selection_and_metadata_write_failure_leave_no_cart_rows(): void {
        $cart = new Cart();
        foreach ([$this->selection('Fido', ['heart']), $this->selection(str_repeat('x', 21))] as $input) {
            try { $this->add($cart, $input); self::fail('Invalid selection accepted.'); }
            catch (MlabFactoryApiException $error) { self::assertSame(422, $error->getStatusCode()); }
        }
        Db::getInstance()->failTable = 'webserviceapi_necklace_cart';
        try { $this->add($cart); self::fail('Failed write accepted.'); }
        catch (MlabFactoryApiException $error) { self::assertSame(500, $error->getStatusCode()); }
        self::assertSame([], $cart->getProducts());
        self::assertSame(0, (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM ps_customization'));
    }
}
