<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as DB;
use PS\Webservice\Service\Financial\SellerSaleNotificationService;
use PS\Webservice\Service\MailerInterface;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Commands\SendSellerSaleNotificationCommand;
use Symfony\Component\Console\Tester\CommandTester;

final class SellerSaleNotificationServiceTest extends TestCase
{
    private DB $db;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new DB();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        $schema = $this->db->schema();

        $schema->create('order_state', function ($table): void {
            $table->unsignedInteger('id_order_state')->primary();
            $table->boolean('paid');
        });
        DB::table('order_state')->insert([['id_order_state' => 2, 'paid' => 1], ['id_order_state' => 21, 'paid' => 0]]);

        $schema->create('orders', function ($table): void {
            $table->unsignedInteger('id_order')->primary();
            $table->unsignedInteger('id_cart');
            $table->unsignedInteger('id_lang');
            $table->string('reference', 64);
            $table->unsignedInteger('current_state');
            $table->dateTime('date_add');
            $table->decimal('total_paid_tax_incl', 20, 6);
            $table->decimal('total_shipping_tax_incl', 20, 6);
            $table->decimal('total_wrapping_tax_incl', 20, 6);
        });
        $schema->create('order_detail', function ($table): void {
            $table->increments('id_order_detail');
            $table->unsignedInteger('id_order');
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('product_attribute_id')->default(0);
            $table->string('product_name');
            $table->unsignedInteger('product_quantity');
            $table->decimal('total_price_tax_incl', 20, 6)->nullable();
            $table->decimal('unit_price_tax_incl', 20, 6)->nullable();
        });
        $schema->create('product', function ($table): void {
            $table->unsignedInteger('id_product')->primary();
            $table->unsignedInteger('id_manufacturer');
        });
        $schema->create('manufacturer', function ($table): void {
            $table->unsignedInteger('id_manufacturer')->primary();
            $table->string('email')->nullable();
            $table->string('name');
        });
        $schema->create('product_attribute_combination', function ($table): void {
            $table->unsignedInteger('id_product_attribute');
            $table->unsignedInteger('id_attribute');
        });
        $schema->create('attribute', function ($table): void {
            $table->unsignedInteger('id_attribute')->primary();
            $table->unsignedInteger('id_attribute_group');
        });
        $schema->create('attribute_lang', function ($table): void {
            $table->unsignedInteger('id_attribute');
            $table->unsignedInteger('id_lang');
            $table->string('name');
        });
        $schema->create('attribute_group_lang', function ($table): void {
            $table->unsignedInteger('id_attribute_group');
            $table->unsignedInteger('id_lang');
            $table->string('name');
        });
        $schema->create('customization', function ($table): void {
            $table->unsignedInteger('id_customization')->primary();
            $table->unsignedInteger('id_cart');
            $table->unsignedInteger('id_product');
            $table->unsignedInteger('id_product_attribute')->default(0);
        });
        $schema->create('customized_data', function ($table): void {
            $table->unsignedInteger('id_customization');
            $table->unsignedInteger('type');
            $table->unsignedInteger('index');
            $table->string('value');
        });
        $schema->create('customization_field', function ($table): void {
            $table->unsignedInteger('id_customization_field')->primary();
        });
        $schema->create('customization_field_lang', function ($table): void {
            $table->unsignedInteger('id_customization_field');
            $table->unsignedInteger('id_lang');
            $table->string('name');
        });
        $schema->create('seller_sale_notification_logs', function ($table): void {
            $table->increments('id');
            $table->unsignedBigInteger('id_order');
            $table->unsignedBigInteger('id_manufacturer');
            $table->string('order_reference', 64);
            $table->string('status', 16);
            $table->unsignedInteger('attempts');
            $table->string('last_error', 191)->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->unique(['id_order', 'id_manufacturer']);
        });

        DB::table('orders')->insert([
            'id_order' => 501,
            'id_cart' => 701,
            'id_lang' => 1,
            'reference' => 'ORDER-501',
            'current_state' => 2,
            'date_add' => '2026-10-09 09:00:00',
            'total_paid_tax_incl' => '32.50',
            'total_shipping_tax_incl' => '0.00',
            'total_wrapping_tax_incl' => '0.00',
        ]);
        DB::table('manufacturer')->insert([
            ['id_manufacturer' => 11, 'email' => 'one@example.test', 'name' => 'Venditore uno'],
            ['id_manufacturer' => 12, 'email' => 'two@example.test', 'name' => 'Venditore due'],
        ]);
        DB::table('product')->insert([
            ['id_product' => 101, 'id_manufacturer' => 11],
            ['id_product' => 102, 'id_manufacturer' => 12],
        ]);
        DB::table('order_detail')->insert([
            ['id_order' => 501, 'product_id' => 101, 'product_attribute_id' => 1001, 'product_name' => 'Prodotto uno', 'product_quantity' => 2, 'total_price_tax_incl' => '24.00', 'unit_price_tax_incl' => '12.00'],
            ['id_order' => 501, 'product_id' => 102, 'product_attribute_id' => 0, 'product_name' => 'Prodotto due', 'product_quantity' => 1, 'total_price_tax_incl' => '8.50', 'unit_price_tax_incl' => '8.50'],
        ]);
        DB::table('product_attribute_combination')->insert([
            ['id_product_attribute' => 1001, 'id_attribute' => 201],
            ['id_product_attribute' => 1001, 'id_attribute' => 202],
        ]);
        DB::table('attribute')->insert([
            ['id_attribute' => 201, 'id_attribute_group' => 1],
            ['id_attribute' => 202, 'id_attribute_group' => 2],
        ]);
        DB::table('attribute_lang')->insert([
            ['id_attribute' => 201, 'id_lang' => 1, 'name' => 'Rosso'],
            ['id_attribute' => 202, 'id_lang' => 1, 'name' => 'M'],
        ]);
        DB::table('attribute_group_lang')->insert([
            ['id_attribute_group' => 1, 'id_lang' => 1, 'name' => 'Colore'],
            ['id_attribute_group' => 2, 'id_lang' => 1, 'name' => 'Taglia'],
        ]);
        DB::table('customization')->insert([
            ['id_customization' => 301, 'id_cart' => 701, 'id_product' => 101, 'id_product_attribute' => 1001],
        ]);
        DB::table('customized_data')->insert([
            ['id_customization' => 301, 'type' => 1, 'index' => 401, 'value' => 'Luna'],
        ]);
        DB::table('customization_field')->insert(['id_customization_field' => 401]);
        DB::table('customization_field_lang')->insert([
            'id_customization_field' => 401, 'id_lang' => 1, 'name' => 'Nome',
        ]);
    }

    public function test_sends_each_seller_only_its_own_items_and_is_idempotent(): void
    {
        $deliveries = [];
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::exactly(2))
            ->method('sendSellerSaleNotification')
            ->willReturnCallback(function (
                string $email,
                string $sellerName,
                string $orderReference,
                string $finalizedAt,
                array $items,
                string $amount,
                string $status,
            ) use (&$deliveries): void {
                $deliveries[$email] = compact('sellerName', 'orderReference', 'finalizedAt', 'items', 'amount', 'status');
            });

        $service = new SellerSaleNotificationService($this->db, $mailer);
        $service->notifyFinalizedSalesForCart(701, new DateTimeImmutable('2026-10-09 10:30:00'));
        $service->notifyFinalizedSalesForCart(701, new DateTimeImmutable('2026-10-09 10:30:00'));

        self::assertSame('24.00', $deliveries['one@example.test']['amount']);
        self::assertSame([[
            'name' => 'Prodotto uno',
            'quantity' => 2,
            'amount' => '24.00',
            'details' => ['Colore: Rosso', 'Taglia: M', 'Nome: Luna'],
        ]], $deliveries['one@example.test']['items']);
        self::assertSame('8.50', $deliveries['two@example.test']['amount']);
        self::assertSame([[
            'name' => 'Prodotto due',
            'quantity' => 1,
            'amount' => '8.50',
            'details' => [],
        ]], $deliveries['two@example.test']['items']);
        self::assertSame('payment_accepted', $deliveries['one@example.test']['status']);
        self::assertSame('2026-10-09 10:30:00', $deliveries['one@example.test']['finalizedAt']);
        self::assertSame(2, DB::table('seller_sale_notification_logs')->where('status', 'sent')->count());
        self::assertSame(1, DB::table('seller_sale_notification_logs')->where('id_manufacturer', 11)->value('attempts'));
    }

    public function test_allocates_order_discount_across_multiple_items_and_sellers(): void
    {
        DB::table('order_detail')->insert([
            'id_order' => 501,
            'product_id' => 101,
            'product_attribute_id' => 0,
            'product_name' => 'Prodotto tre',
            'product_quantity' => 1,
            'total_price_tax_incl' => '4.00',
            'unit_price_tax_incl' => '4.00',
        ]);
        // The €7.30 cart discount is reflected in the paid order total,
        // while the order_detail rows retain their pre-coupon prices.
        DB::table('orders')->where('id_order', 501)->update([
            'total_paid_tax_incl' => '34.20',
            'total_shipping_tax_incl' => '5.00',
        ]);

        $deliveries = [];
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::exactly(2))->method('sendSellerSaleNotification')
            ->willReturnCallback(function (string $email, string $sellerName, string $reference, string $date, array $items, string $amount) use (&$deliveries): void {
                $deliveries[$email] = ['items' => $items, 'amount' => $amount];
            });

        (new SellerSaleNotificationService($this->db, $mailer))->notifyFinalizedSalesForOrder(501);

        self::assertSame('22.40', $deliveries['one@example.test']['amount']);
        self::assertSame(['19.20', '3.20'], array_column($deliveries['one@example.test']['items'], 'amount'));
        self::assertSame('6.80', $deliveries['two@example.test']['amount']);
        self::assertSame(['6.80'], array_column($deliveries['two@example.test']['items'], 'amount'));
    }

    public function test_failed_delivery_is_retried_without_creating_another_journal_row(): void
    {
        $failingMailer = $this->createMock(MailerInterface::class);
        $failingMailer->expects(self::exactly(2))
            ->method('sendSellerSaleNotification')
            ->willThrowException(new RuntimeException('mail provider unavailable'));
        (new SellerSaleNotificationService($this->db, $failingMailer))->notifyFinalizedSalesForCart(701);

        self::assertSame(2, DB::table('seller_sale_notification_logs')->where('status', 'failed')->count());
        self::assertSame(RuntimeException::class, DB::table('seller_sale_notification_logs')->where('id_manufacturer', 11)->value('last_error'));

        $recoveredMailer = $this->createMock(MailerInterface::class);
        $recoveredMailer->expects(self::exactly(2))->method('sendSellerSaleNotification');
        (new SellerSaleNotificationService($this->db, $recoveredMailer))->retryFailedNotifications();

        self::assertSame(2, DB::table('seller_sale_notification_logs')->count());
        self::assertSame(2, DB::table('seller_sale_notification_logs')->where('status', 'sent')->count());
        self::assertSame(2, DB::table('seller_sale_notification_logs')->where('id_manufacturer', 11)->value('attempts'));
        self::assertNull(DB::table('seller_sale_notification_logs')->where('id_manufacturer', 11)->value('last_error'));
    }

    public function test_console_sends_missing_notifications_only_once(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::exactly(2))->method('sendSellerSaleNotification');
        $command = new CommandTester(new SendSellerSaleNotificationCommand($this->db, new SellerSaleNotificationService($this->db, $mailer)));
        self::assertSame(0, $command->execute(['cart-id' => '701']));
        self::assertStringContainsString('inviata', $command->getDisplay());
        self::assertSame(0, $command->execute(['cart-id' => '701']));
        self::assertStringContainsString('già inviata', $command->getDisplay());
    }

    public function test_console_rejects_unpaid_order_and_reports_delivery_failure(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::exactly(2))->method('sendSellerSaleNotification')->willThrowException(new RuntimeException('mail failure'));
        $command = new CommandTester(new SendSellerSaleNotificationCommand($this->db, new SellerSaleNotificationService($this->db, $mailer)));
        DB::table('orders')->where('id_order', 501)->update(['current_state' => 21]);
        self::assertSame(1, $command->execute(['cart-id' => '701']));
        self::assertSame(0, DB::table('seller_sale_notification_logs')->count());
        DB::table('orders')->where('id_order', 501)->update(['current_state' => 2]);
        self::assertSame(1, $command->execute(['cart-id' => '701']));
        self::assertStringContainsString('failed', $command->getDisplay());
    }
}
