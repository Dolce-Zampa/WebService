<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Entities\CustomerEntity;
use PS\Webservice\Domain\Object\OrderSession;
use PS\Webservice\Service\Payments\CheckoutSnapshotService;
use PS\Webservice\Service\GiftCard\GiftCardTender;
use PS\Webservice\Service\PS\Order;
use PS\Webservice\Service\PurchaseProtection\ProtectionQuote;

final class CheckoutSnapshotServiceTest extends TestCase
{
    public function test_necklace_snapshot_and_payment_keep_native_totals_and_bind_selection_privately(): void
    {
        $db = $this->database();
        $order = $this->createMock(Order::class);
        $create = fn () => OrderSession::create(['cart_id' => 42, 'id_customer' => 9, 'id_carrier' => 3,
            'customer' => CustomerEntity::create(['email' => 'buyer@example.test', 'firstname' => 'Buyer', 'lastname' => 'Test'], $order)], $order);
        $session = $create();
        $product = ['id_product' => 10, 'id_product_attribute' => 102, 'id_customization' => 12, 'id_manufacturer' => 7,
            'name' => 'Collana', 'price_wt' => '24.333333', 'total_wt' => '73.00', 'quantity' => 3,
            'necklace' => ['configurationHash' => str_repeat('a', 64), 'selection' => ['name' => 'Fido'],
                'preview' => ['id' => str_repeat('b', 32), 'url' => 'https://private.example.test/temporary']]];
        $session->addCartLineItem($product);
        self::assertSame(73.0, $session->total());
        self::assertCount(2, $session->getLineItems());
        $other = $create(); $changed = $product;
        $changed['necklace']['configurationHash'] = str_repeat('c', 64);
        $other->addCartLineItem($changed);
        self::assertNotSame($session->checkoutAttemptFingerprint(), $other->checkoutAttemptFingerprint());
        $snapshot = (new CheckoutSnapshotService($db))->create($session, ['currency_iso' => 'EUR', 'products' => [$product],
            'totals' => ['shipping_tax_incl' => 0]]);
        self::assertSame(7300, $snapshot['payload']['lines'][0]['total_amount_tax_incl_cents']);
        self::assertSame('Fido', $snapshot['payload']['lines'][0]['necklace']['selection']['name']);
        self::assertArrayNotHasKey('url', $snapshot['payload']['lines'][0]['necklace']['preview']);
        $verification = $db->getConnection()->table('stripe_checkout_snapshots')->where('id', $snapshot['id'])->value('verification_payload');
        self::assertSame(str_repeat('a', 64), json_decode($verification, true)['lines'][0]['necklace_hash']);
        self::assertStringNotContainsString('Fido', $verification);
        self::assertStringNotContainsString('private.example', $verification);
        self::assertStringNotContainsString('Fido', $session->toJson());
    }

    public function test_keeps_the_native_harness_total_and_binds_the_configured_row(): void
    {
        $db = $this->database();
        $order = $this->createMock(Order::class);
        $session = OrderSession::create([
            'cart_id' => 42, 'id_guest' => 8, 'id_carrier' => 3,
            'customer' => CustomerEntity::create(['email' => 'buyer@example.test', 'firstname' => 'Buyer', 'lastname' => 'Test'], $order),
        ], $order);
        $hash = str_repeat('b', 64);
        $harness = [
            'productId' => 42, 'currency' => 'EUR', 'amountEurCents' => 7400,
            'configurationHash' => $hash, 'notes' => 'Pettorina su misura — Dorso: 15 cm',
        ];
        $line = [
            'id_product' => 42, 'id_customization' => 19, 'name' => 'Pettorina', 'id_manufacturer' => 3,
            'price_tax_excl' => 74, 'price_wt' => 81.7701, 'total_wt' => 245.32, 'quantity' => 3,
            'requires_harness_quote' => true, 'harness' => $harness,
        ];
        $session->addCartLineItem($line);
        $snapshot = (new CheckoutSnapshotService($db))->create($session, [
            'currency_iso' => 'EUR', 'products' => [$line], 'totals' => ['shipping_tax_incl' => 0],
        ]);
        self::assertSame(24532, $snapshot['payload']['totals']['products_cents']);
        self::assertSame($harness, $snapshot['payload']['lines'][0]['harness']);
        $verification = json_decode($db->table('stripe_checkout_snapshots')->where('id', $snapshot['id'])->value('verification_payload'), true);
        self::assertSame(19, $verification['lines'][0]['customization_id']);
        self::assertSame($hash, $verification['lines'][0]['harness_configuration_hash']);
        self::assertArrayNotHasKey('harness', $verification['lines'][0]);
    }

    public function test_mixed_configurators_keep_native_totals_and_independent_snapshot_hashes(): void
    {
        $db = $this->database();
        $order = $this->createMock(Order::class);
        $session = OrderSession::create([
            'cart_id' => 42, 'id_customer' => 9, 'id_carrier' => 3,
            'customer' => CustomerEntity::create(['email' => 'buyer@example.test', 'firstname' => 'Buyer', 'lastname' => 'Test'], $order),
        ], $order);
        $necklaceHash = str_repeat('a', 64);
        $harnessHash = str_repeat('b', 64);
        $products = [
            [
                'id_product' => 10, 'id_customization' => 12, 'id_manufacturer' => 7,
                'name' => 'Collana', 'price_wt' => 24.333333, 'total_wt' => 73, 'quantity' => 3,
                'necklace' => ['configurationHash' => $necklaceHash],
            ],
            [
                'id_product' => 42, 'id_customization' => 19, 'id_manufacturer' => 7,
                'name' => 'Pettorina', 'price_tax_excl' => 74, 'price_wt' => 81.7701, 'total_wt' => 245.32, 'quantity' => 3,
                'requires_harness_quote' => true,
                'harness' => ['productId' => 42, 'currency' => 'EUR', 'amountEurCents' => 7400, 'configurationHash' => $harnessHash],
            ],
        ];
        foreach ($products as $product) {
            $session->addCartLineItem($product);
        }

        $snapshot = (new CheckoutSnapshotService($db))->create($session, [
            'currency_iso' => 'EUR', 'products' => $products, 'totals' => ['shipping_tax_incl' => 0],
        ]);
        self::assertSame(31832, (int) round($session->total() * 100));
        self::assertSame(31832, $snapshot['payload']['totals']['products_cents']);
        $verification = json_decode($db->table('stripe_checkout_snapshots')->where('id', $snapshot['id'])->value('verification_payload'), true);
        $lines = array_column($verification['lines'], null, 'product_id');
        self::assertSame($necklaceHash, $lines[10]['necklace_hash']);
        self::assertSame($harnessHash, $lines[42]['harness_configuration_hash']);
        self::assertArrayNotHasKey('harness_configuration_hash', $lines[10]);
        self::assertArrayNotHasKey('necklace_hash', $lines[42]);
    }

    public function test_protection_is_saved_for_manual_purchase_and_excluded_from_seller_totals(): void
    {
        $db = $this->database();
        $db->table('manufacturer_details')->insert(['id_manufacturer' => 7, 'commission' => '20.00']);
        $order = $this->createMock(Order::class);
        $session = OrderSession::create([
            'cart_id' => 42, 'id_customer' => 9, 'id_carrier' => 3,
            'customer' => CustomerEntity::create(['email' => 'buyer@example.test', 'firstname' => 'Buyer', 'lastname' => 'Test'], $order),
        ], $order);
        $item = ['id_product' => 10, 'id_manufacturer' => 7, 'name' => 'Collare', 'price_wt' => '80.00', 'quantity' => 1];
        $service = ['id_product' => 999, 'id_manufacturer' => 0, 'name' => 'Protezione spedizione', 'price_wt' => '4.00', 'quantity' => 1, 'is_virtual' => true];
        $session->addCartLineItem($item);
        $session->addCartLineItem($service);
        $session->addCartShipping(['totals' => ['shipping_tax_incl' => '6.90']]);
        $session->setPurchaseProtection(ProtectionQuote::calculate(8000, 500), 999);
        $snapshot = (new CheckoutSnapshotService($db))->create($session, [
            'currency_iso' => 'EUR', 'products' => [$item, $service], 'totals' => ['shipping_tax_incl' => '6.90'],
        ]);
        self::assertSame(400, $snapshot['payload']['totals']['protection_cents']);
        self::assertSame('pending_purchase', $snapshot['payload']['purchase_protection']['status']);
        self::assertSame(8000, $snapshot['payload']['sellers'][0]['gross_cents']);
        self::assertNull($snapshot['payload']['lines'][1]['seller_id']);
    }

    public function test_protection_quote_cannot_disagree_with_the_cart_total(): void
    {
        $db = $this->database();
        $order = $this->createMock(Order::class);
        $session = OrderSession::create(['cart_id' => 42, 'id_customer' => 9, 'id_carrier' => 3,
            'customer' => CustomerEntity::create(['email' => 'buyer@example.test', 'firstname' => 'Buyer', 'lastname' => 'Test'], $order)], $order);
        $item = ['id_product' => 10, 'id_manufacturer' => 7, 'name' => 'Collare', 'price_wt' => '80.00', 'quantity' => 1];
        $service = ['id_product' => 999, 'id_manufacturer' => 0, 'name' => 'Protezione spedizione', 'price_wt' => '4.00', 'quantity' => 1, 'is_virtual' => true];
        $session->addCartLineItem($item);
        $session->addCartLineItem($service);
        $session->setPurchaseProtection(ProtectionQuote::calculate(7000, 500), 999);
        $this->expectException(InvalidArgumentException::class);
        (new CheckoutSnapshotService($db))->create($session, ['currency_iso' => 'EUR', 'products' => [$item, $service],
            'totals' => ['shipping_tax_incl' => 0]]);
    }

    public function test_recovers_agreed_protection_fee_when_coupon_changes_list_price(): void
    {
        $db = $this->database();
        $order = $this->createMock(Order::class);
        $session = OrderSession::create(['cart_id' => 42, 'id_customer' => 9, 'id_carrier' => 3,
            'customer' => CustomerEntity::create(['email' => 'buyer@example.test', 'firstname' => 'Buyer', 'lastname' => 'Test'], $order)], $order);
        $item = ['id_product' => 10, 'id_manufacturer' => 7, 'name' => 'Collare', 'price_wt' => '80.00', 'quantity' => 1];
        $protection = ['id_product' => 999, 'name' => 'Protezione', 'price_wt' => '4.44', 'quantity' => 1, 'is_virtual' => true];
        $cart = ['id' => 42, 'currency_iso' => 'EUR', 'products' => [$item, $protection],
            'cart_rules' => [['code' => 'PROMO']], 'totals' => ['shipping_tax_incl' => '6.90', 'grand_total_tax_incl' => '90.90']];
        $session->addCartLineItem($item);
        $session->addCartLineItem($protection);
        $session->applyCouponCart($cart, true);
        $session->setPurchaseProtection(ProtectionQuote::calculate(8000, 500), 999);
        $snapshots = new CheckoutSnapshotService($db);
        $snapshots->create($session, $cart);
        self::assertSame(400, $snapshots->protectionFeeForCart(42, 999, 444, 9090));
        self::assertNull($snapshots->protectionFeeForCart(42, 999, 445, 9090));
        self::assertNull($snapshots->protectionFeeForCart(42, 999, 444, 9091));
    }
    public function test_coupon_on_gift_card_checkout_does_not_create_a_stripe_coupon(): void
    {
        $order = $this->createMock(Order::class);
        $order->expects(self::never())->method('createCouponCode');
        $session = OrderSession::create(['cart_id' => 42, 'id_customer' => 9, 'id_carrier' => 3,
            'customer' => CustomerEntity::create(['email' => 'buyer@example.test', 'firstname' => 'Buyer', 'lastname' => 'Test'], $order)], $order);
        $session->addCartLineItem(['id_product' => 10, 'name' => 'Collare', 'price_wt' => '30.00', 'quantity' => 1]);
        $session->applyCouponCart(['id' => 42, 'currency_iso' => 'EUR',
            'cart_rules' => [['code' => 'PROMO']], 'totals' => ['shipping_tax_incl' => 0, 'grand_total_tax_incl' => 25]], true);
        self::assertSame(25.0, $session->payableTotal());
        self::assertArrayNotHasKey('discounts', $session->toArray());
    }

    public function test_virtual_cart_snapshot_keeps_zero_carrier_and_no_shipping(): void
    {
        $db = $this->database();
        $order = $this->createMock(Order::class);
        $session = OrderSession::create([
            'cart_id' => 42, 'id_customer' => 9, 'id_carrier' => 0, 'is_virtual' => true,
            'customer' => CustomerEntity::create(['email' => 'buyer@example.test', 'firstname' => 'Test', 'lastname' => 'Customer'], $order),
        ], $order);
        $product = ['id_product' => 22, 'id_manufacturer' => 7, 'name' => 'Gift card', 'price_wt' => '20.00', 'quantity' => 1];
        $session->addCartLineItem($product);
        $service = new CheckoutSnapshotService($db);
        $snapshot = $service->create($session, ['currency_iso' => 'EUR', 'is_virtual' => true,
            'products' => [$product], 'totals' => ['shipping_tax_incl' => 0]]);
        $resolved = $service->resolveForStripeSession($snapshot['id'], \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_virtual', 'amount_total' => 2000, 'currency' => 'eur',
            'metadata' => ['checkout_snapshot_id' => $snapshot['id']],
        ]));
        self::assertSame(0, $resolved['payload']['carrier_id']);
        self::assertSame(0, $resolved['payload']['totals']['shipping_cents']);
    }

    public function test_inpost_selection_is_in_the_encrypted_checkout_snapshot(): void
    {
        $db = $this->database();
        $order = $this->createMock(Order::class);
        $session = OrderSession::create([
            'cart_id' => 42, 'id_guest' => 8, 'id_carrier' => 17,
            'customer' => CustomerEntity::create(['email' => 'buyer@example.test', 'firstname' => 'Test', 'lastname' => 'Customer',
                'delivery_address' => ['address1' => 'Via Locker', 'city' => 'Milano', 'postcode' => '20100', 'country' => 'IT']], $order),
        ], $order);
        $product = ['id_product' => 22, 'id_manufacturer' => 7, 'name' => 'Product', 'price_wt' => '20.00', 'quantity' => 1];
        $session->addCartLineItem($product);
        $before = $session->checkoutAttemptFingerprint();
        $session->setInpostPointId('MI001');
        self::assertNotSame($before, $session->checkoutAttemptFingerprint());
        $service = new CheckoutSnapshotService($db);
        $snapshot = $service->create($session, ['currency_iso' => 'EUR', 'products' => [$product], 'totals' => ['shipping_tax_incl' => 0]]);
        self::assertSame('MI001', $snapshot['payload']['inpost_point_id']);
        self::assertSame('Via Locker', $snapshot['payload']['customer']['delivery_address']['address1']);
    }

    private string|false $previousAppKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousAppKey = getenv('APP_KEY');
        putenv('APP_KEY=checkout-snapshot-test-key');
        $_ENV['APP_KEY'] = 'checkout-snapshot-test-key';
    }

    protected function tearDown(): void
    {
        if ($this->previousAppKey === false) {
            putenv('APP_KEY');
            unset($_ENV['APP_KEY']);
        } else {
            putenv('APP_KEY=' . $this->previousAppKey);
            $_ENV['APP_KEY'] = $this->previousAppKey;
        }
        parent::tearDown();
    }

    public function test_persists_encrypted_server_quote_and_binds_it_to_the_stripe_session(): void
    {
        $db = $this->database();
        $db->table('manufacturer_details')->insert(['id_manufacturer' => 7, 'commission' => '17.50']);
        $order = $this->createMock(Order::class);
        $session = OrderSession::create([
            'cart_id' => 42,
            'id_customer' => 9,
            'id_carrier' => 3,
            'payment_module' => 'webserviceapi',
            'customer' => CustomerEntity::create([
                'email' => 'buyer@example.test',
                'firstname' => 'Buyer',
                'lastname' => 'Example',
                'delivery_address' => ['address1' => 'Via Roma 1', 'city' => 'Roma', 'postcode' => '00100', 'country' => 'IT'],
            ], $order),
        ], $order);
        $session->addCartLineItem(['id_product' => 10, 'id_product_attribute' => 4, 'id_customization' => 2, 'id_manufacturer' => 7, 'manufacturer_name' => 'Venditore', 'name' => 'Collare', 'reference' => 'COL-10', 'price_wt' => '60.00', 'quantity' => 1]);
        $session->addCartShipping(['totals' => ['shipping_tax_incl' => '6.10']]);

        $service = new CheckoutSnapshotService($db);
        $snapshot = $service->create($session, [
            'currency_iso' => 'EUR',
            'products' => [[
                'id_product' => 10, 'id_product_attribute' => 4, 'id_customization' => 2,
                'id_manufacturer' => 7, 'manufacturer_name' => 'Venditore', 'name' => 'Collare', 'reference' => 'COL-10',
                'price_wt' => '60.00', 'price_tax_excl' => '49.18', 'total_tax_excl' => '49.18', 'quantity' => 1,
            ]],
            'totals' => ['shipping_tax_incl' => '6.10'],
        ]);
        $session->setCheckoutSnapshotId($snapshot['id']);

        $stored = $db->table('stripe_checkout_snapshots')->where('id', $snapshot['id'])->first();
        self::assertNotNull($stored);
        self::assertStringStartsWith('encrypted:v1:', $stored->payload_ciphertext);
        self::assertStringNotContainsString('buyer@example.test', $stored->payload_ciphertext);

        $service->bindStripeSession($snapshot['id'], 'cs_snapshot_42', 'pi_snapshot_42', 'dz_cart_42');
        $resolved = $service->resolveForStripeSession($snapshot['id'], \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_snapshot_42', 'payment_intent' => 'pi_snapshot_42', 'amount_total' => 6610, 'currency' => 'eur',
            'metadata' => ['checkout_snapshot_id' => $snapshot['id'], 'transfer_group' => 'dz_cart_42'],
        ]));

        self::assertSame(42, $resolved['payload']['cart_id']);
        self::assertSame(6610, $resolved['payload']['totals']['grand_total_cents']);
        self::assertSame(7, $resolved['payload']['lines'][0]['seller_id']);
        self::assertSame(1750, $resolved['payload']['sellers'][0]['commission_basis_points']);
        self::assertSame(4918, $resolved['payload']['lines'][0]['unit_amount_tax_excl_cents']);
        self::assertSame($snapshot['id'], $session->metadata['checkout_snapshot_id']);
    }

    public function test_rejects_a_stripe_total_that_differs_from_the_frozen_quote(): void
    {
        $db = $this->database();
        $db->table('manufacturer_details')->insert(['id_manufacturer' => 7, 'commission' => '20.00']);
        $order = $this->createMock(Order::class);
        $session = OrderSession::create([
            'cart_id' => 42, 'id_customer' => 9, 'id_carrier' => 3,
            'customer' => CustomerEntity::create(['email' => 'buyer@example.test', 'firstname' => 'Buyer', 'lastname' => 'Example'], $order),
        ], $order);
        $session->addCartLineItem(['id_product' => 10, 'id_manufacturer' => 7, 'name' => 'Collare', 'price_wt' => '10.00', 'quantity' => 1]);
        $snapshot = (new CheckoutSnapshotService($db))->create($session, [
            'currency_iso' => 'EUR', 'products' => [['id_product' => 10, 'id_manufacturer' => 7, 'name' => 'Collare', 'price_wt' => '10.00', 'quantity' => 1]],
            'totals' => ['shipping_tax_incl' => '0.00'],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not match its immutable checkout snapshot');
        (new CheckoutSnapshotService($db))->resolveForStripeSession($snapshot['id'], \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_wrong_total', 'amount_total' => 999, 'currency' => 'eur',
            'metadata' => ['checkout_snapshot_id' => $snapshot['id']],
        ]));
    }

    public function test_snapshot_preserves_order_total_and_verifies_only_the_stripe_residual(): void
    {
        $db = $this->database();
        $order = $this->createMock(Order::class);
        $session = OrderSession::create([
            'cart_id' => 42, 'id_customer' => 9, 'id_carrier' => 3,
            'customer' => CustomerEntity::create(['email' => 'buyer@example.test', 'firstname' => 'Buyer', 'lastname' => 'Example'], $order),
        ], $order);
        $product = ['id_product' => 10, 'id_manufacturer' => 7, 'name' => 'Collare', 'price_wt' => '75.00', 'quantity' => 1];
        $session->addCartLineItem($product);
        $session->attachGiftCardTender(GiftCardTender::fromReservation([
            'reservation' => ['id' => str_repeat('a', 32), 'card_id' => str_repeat('b', 32), 'cart_id' => 42, 'customer_id' => 9,
                'amount_cents' => 5000, 'status' => 'held', 'expires_at' => '2099-01-01T00:00:00Z'],
            'card' => ['id' => str_repeat('b', 32), 'status' => 'active', 'currency' => 'EUR'],
        ], 42, 9, 7500, time()));
        $stripePayload = $session->toStripePaymentArray();
        self::assertSame(2500, $stripePayload['line_items'][0]['price_data']['unit_amount']);
        self::assertArrayNotHasKey('gift_card', $stripePayload);
        $service = new CheckoutSnapshotService($db);
        $snapshot = $service->create($session, [
            'currency_iso' => 'EUR', 'products' => [$product], 'totals' => ['shipping_tax_incl' => '0.00'],
        ]);
        $again = $service->create($session, [
            'currency_iso' => 'EUR', 'products' => [$product], 'totals' => ['shipping_tax_incl' => '0.00'],
        ]);
        self::assertSame($snapshot['id'], $again['id']);

        $resolved = $service->resolveForStripeSession($snapshot['id'], \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_gift_split', 'amount_total' => 2500, 'currency' => 'eur',
            'metadata' => ['checkout_snapshot_id' => $snapshot['id']],
        ]));
        self::assertSame(7500, $resolved['payload']['totals']['grand_total_cents']);
        self::assertSame(5000, $resolved['payload']['gift_card']['gift_card_cents']);
        self::assertSame(2500, $resolved['payload']['gift_card']['stripe_cents']);
        self::assertArrayNotHasKey('code', $resolved['payload']['gift_card']);
        $stripe = \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_gift_split', 'payment_intent' => 'pi_gift123', 'amount_total' => 2500, 'currency' => 'eur', 'payment_status' => 'unpaid',
            'metadata' => ['checkout_snapshot_id' => $snapshot['id']],
        ]);
        try {
            $service->markGiftCardPaymentVerified($snapshot['id'], $stripe);
            self::fail('An unpaid Stripe session must not be marked as verified.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('not been verified', $exception->getMessage());
        }
        self::assertNull($db->table('stripe_checkout_snapshots')->where('id', $snapshot['id'])->value('gift_card_payment_verified_at'));
        $stripe->payment_status = 'paid';
        $service->markGiftCardPaymentVerified($snapshot['id'], $stripe);
        self::assertNotNull($db->table('stripe_checkout_snapshots')->where('id', $snapshot['id'])->value('gift_card_payment_verified_at'));
    }

    private function database(): Manager
    {
        $db = new Manager();
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->bootEloquent();
        $db->setAsGlobal();
        $db->schema()->create('country', function ($t) { $t->integer('id_country'); $t->string('iso_code'); });
        $db->table('country')->insert(['id_country' => 42, 'iso_code' => 'IT']);
        $db->schema()->create('manufacturer_details', function ($table): void {
            $table->unsignedInteger('id_manufacturer')->primary();
            $table->string('commission');
        });
        $db->schema()->create('stripe_checkout_snapshots', function ($table): void {
            $table->string('id', 32)->primary();
            $table->unsignedInteger('cart_id');
            $table->string('checkout_session_id')->nullable()->unique();
            $table->string('stripe_payment_intent_id')->nullable()->unique();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('transfer_group')->nullable();
            $table->string('currency', 3);
            $table->text('payload_ciphertext');
            $table->string('payload_hash', 64);
            $table->text('verification_payload');
            $table->string('gift_card_reservation_id', 32)->nullable()->unique();
            $table->dateTime('gift_card_payment_verified_at')->nullable();
            $table->dateTime('gift_card_settled_at')->nullable();
            $table->dateTime('gift_card_allocated_at')->nullable();
            $table->dateTime('gift_card_next_recovery_at')->nullable();
            $table->dateTime('gift_card_released_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });
        return $db;
    }
}
