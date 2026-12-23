<?php

declare(strict_types=1);

use DI\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Commands\Scheduler\AppScheduleProvider;
use PS\Webservice\Commands\Scheduler\SendOrderDelayMailMessage;
use PS\Webservice\Commands\Scheduler\SendOrderDelayMailMessageHandler;
use PS\Webservice\Commands\SendOrderDelayMailCommand;
use PS\Webservice\Repositories\OrderDelayNotificationRepository;
use PS\Webservice\Service\MailerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

require_once __DIR__ . '/../resources/migrations/20261222100000_create_order_delay_mail_logs.php';

final class OrderDelayMailTest extends TestCase
{
    private Manager $db;
    private OrderDelayNotificationRepository $orders;
    private DateTimeImmutable $now;
    private ?Manager $previousGlobalDatabase;
    private mixed $previousFacadeApplication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousGlobalDatabase = (new ReflectionProperty(Manager::class, 'instance'))->getValue();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $this->db = new Manager();
        // Exercise all joins, subqueries and claims with a real PrestaShop-style prefix.
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'ps_']);
        $this->db->setAsGlobal();
        $schema = $this->db->schema();
        $schema->create('orders', function ($t): void {
            $t->integer('id_order')->primary(); $t->integer('id_customer')->default(1); $t->string('reference');
            $t->string('date_add')->default('2026-12-01 15:00:00'); $t->integer('current_state')->default(2);
            $t->boolean('valid')->default(true); $t->integer('id_lang')->default(6); $t->integer('id_shop')->default(1);
        });
        $schema->create('customer', function ($t): void {
            $t->integer('id_customer')->primary(); $t->string('email'); $t->string('firstname');
        });
        $schema->create('order_state', function ($t): void {
            $t->integer('id_order_state')->primary(); $t->boolean('paid')->default(true);
            $t->boolean('shipped')->default(false); $t->boolean('delivery')->default(false);
        });
        $schema->create('order_history', function ($t): void { $t->integer('id_order'); $t->integer('id_order_state'); });
        $schema->create('configuration', function ($t): void {
            $t->string('name'); $t->string('value'); $t->integer('id_shop')->nullable();
        });
        $schema->create('product', function ($t): void { $t->integer('id_product')->primary(); $t->boolean('is_virtual')->default(false); });
        $schema->create('product_lang', function ($t): void {
            $t->integer('id_product'); $t->integer('id_lang')->default(6); $t->integer('id_shop')->default(1); $t->string('available_now');
        });
        $schema->create('order_detail', function ($t): void {
            $t->increments('id_order_detail'); $t->integer('id_order'); $t->integer('product_id'); $t->string('product_name');
            $t->integer('product_quantity')->default(1); $t->integer('product_quantity_refunded')->default(0); $t->integer('product_quantity_return')->default(0);
        });
        $previousEnv = $_ENV['PS_TABLE_PREFIX'] ?? null;
        $previousServer = $_SERVER['PS_TABLE_PREFIX'] ?? null;
        $_ENV['PS_TABLE_PREFIX'] = $_SERVER['PS_TABLE_PREFIX'] = 'ps_';
        try {
            $migration = new CreateOrderDelayMailLogs('testing', 20261222100000);
            $migration->setAdapter(new \Phinx\Db\Adapter\SQLiteAdapter(['connection' => $this->db->getConnection()->getPdo()]));
            $migration->change();
        } finally {
            if ($previousEnv === null) unset($_ENV['PS_TABLE_PREFIX']);
            else $_ENV['PS_TABLE_PREFIX'] = $previousEnv;
            if ($previousServer === null) unset($_SERVER['PS_TABLE_PREFIX']);
            else $_SERVER['PS_TABLE_PREFIX'] = $previousServer;
        }
        $this->db->table('customer')->insert(['id_customer' => 1, 'email' => 'cliente@example.test', 'firstname' => 'Giulia']);
        foreach ([2, 4, 5, 6, 7, 10] as $id) {
            $this->db->table('order_state')->insert(['id_order_state' => $id, 'paid' => $id !== 10, 'shipped' => $id === 4, 'delivery' => $id === 5]);
        }
        foreach (['PS_OS_CANCELED' => 6, 'PS_OS_REFUND' => 7] as $name => $id) {
            $this->db->table('configuration')->insert(['name' => $name, 'value' => (string) $id]);
        }
        $this->orders = new OrderDelayNotificationRepository($this->db);
        $this->now = new DateTimeImmutable('2026-12-22 09:00:00 Europe/Rome');
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(['log' => new NullLogger()]);
    }

    protected function tearDown(): void
    {
        // Keep later tests' Capsule queries on the same database as Eloquent.
        (new ReflectionProperty(Manager::class, 'instance'))->setValue(null, $this->previousGlobalDatabase);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacadeApplication);
        parent::tearDown();
    }

    public function test_groups_late_products_in_one_notice_and_does_not_send_it_again(): void
    {
        $this->order(1);
        $this->product(1, 11, 'Collare', '3 giorni');
        $this->product(1, 12, 'Cappotto', '5-7 giorni');
        $this->product(1, 13, 'Guinzaglio', '50 giorni');
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('sendOrderDelayMail')->with('cliente@example.test', 'Giulia', 'REF-1', ['Collare', 'Cappotto']);
        self::assertSame(0, $this->runCommand($mailer)->getStatusCode());
        self::assertSame(0, $this->runCommand($mailer)->getStatusCode());
        self::assertSame('sent', $this->db->table('order_delay_mail_logs')->value('status'));
    }

    public function test_reads_changed_production_times_from_the_product_without_order_snapshots(): void
    {
        $this->order(1);
        $this->product(1, 11, 'Collare', '50 giorni');
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('sendOrderDelayMail');
        $this->runCommand($mailer);
        self::assertSame(0, $this->db->table('order_delay_mail_logs')->count());
        $this->db->table('product_lang')->update(['available_now' => '3 giorni']);
        $this->runCommand($mailer);
        self::assertSame('sent', $this->db->table('order_delay_mail_logs')->value('status'));
    }

    public function test_excludes_shipped_delivered_cancelled_refunded_unpaid_invalid_and_previously_shipped_orders(): void
    {
        foreach ([1 => 4, 2 => 5, 3 => 6, 4 => 7, 5 => 10, 6 => 2, 7 => 2] as $id => $state) {
            $this->order($id, ['current_state' => $state, 'valid' => $id !== 6]);
            $this->product($id, $id, 'Collare', '1 giorno');
        }
        $this->db->table('order_history')->insert(['id_order' => 7, 'id_order_state' => 4]);
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('sendOrderDelayMail');
        $this->runCommand($mailer);
        self::assertSame(0, $this->db->table('order_delay_mail_logs')->count());
    }

    public function test_excludes_unknown_times_virtual_refunded_returned_and_deleted_products(): void
    {
        $this->order(1);
        foreach ([1 => '', 2 => '5 giorni', 3 => '5 giorni', 4 => '5 giorni', 5 => '5 giorni'] as $id => $days) {
            $this->product(1, $id, 'Articolo', $days);
        }
        $this->db->table('product')->where('id_product', 2)->update(['is_virtual' => 1]);
        $this->db->table('order_detail')->where('product_id', 3)->update(['product_quantity_refunded' => 1]);
        $this->db->table('order_detail')->where('product_id', 4)->update(['product_quantity_return' => 1]);
        $this->db->table('product')->where('id_product', 5)->delete();
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('sendOrderDelayMail');
        $this->runCommand($mailer);
    }

    public function test_dry_run_does_not_send_or_write_and_uses_the_orders_language_and_shop(): void
    {
        $this->order(1);
        $this->product(1, 11, 'Collare', '50 giorni');
        $this->db->table('product_lang')->insert([
            ['id_product' => 11, 'id_shop' => 2, 'id_lang' => 6, 'available_now' => '1 giorno'],
            ['id_product' => 11, 'id_shop' => 1, 'id_lang' => 1, 'available_now' => '1 giorno'],
        ]);
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('sendOrderDelayMail');
        self::assertStringContainsString('simulati: 0', $this->runCommand($mailer, ['--dry-run' => true])->getDisplay());
        $this->db->table('product_lang')->where('id_lang', 6)->where('id_shop', 1)->update(['available_now' => '3 giorni']);
        self::assertStringContainsString('[DRY-RUN] Ordine #1: 1 prodotti', $this->runCommand($mailer, ['--dry-run' => true])->getDisplay());
        self::assertSame(0, $this->db->table('order_delay_mail_logs')->count());
    }

    public function test_batch_limit_does_not_let_not_yet_late_orders_starve_later_orders(): void
    {
        foreach ([1 => '50 giorni', 2 => '1 giorno', 3 => '1 giorno'] as $id => $days) {
            $this->order($id);
            $this->product($id, $id, 'Articolo', $days);
        }
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::exactly(2))->method('sendOrderDelayMail');
        $this->runCommand($mailer, ['--limit' => 1]);
        self::assertSame([2], $this->db->table('order_delay_mail_logs')->pluck('id_order')->all());
        $this->runCommand($mailer, ['--limit' => 1]);
        self::assertSame([2, 3], $this->db->table('order_delay_mail_logs')->orderBy('id_order')->pluck('id_order')->all());
    }

    public function test_failed_sends_are_retried_and_not_recorded_as_success(): void
    {
        $this->order(1);
        $this->product(1, 11, 'Collare', '1 giorno');
        $mailer = $this->createMock(MailerInterface::class);
        $attempt = 0;
        $mailer->expects(self::exactly(2))->method('sendOrderDelayMail')->willReturnCallback(static function () use (&$attempt): void {
            if (++$attempt === 1) throw new RuntimeException('Do not persist recipient@example.test');
        });
        self::assertSame(1, $this->runCommand($mailer)->getStatusCode());
        $log = $this->db->table('order_delay_mail_logs')->first();
        self::assertNull($log->sent_at);
        self::assertSame('RuntimeException', $log->failure_code);
        self::assertSame(0, $this->runCommand($mailer)->getStatusCode());
        self::assertSame(2, $this->db->table('order_delay_mail_logs')->value('attempts'));
    }

    public function test_concurrent_claim_is_skipped_and_stale_claim_cannot_overwrite_a_new_attempt(): void
    {
        $token = $this->orders->claim(1, $this->now);
        self::assertNotNull($token);
        self::assertNull($this->orders->claim(1, $this->now));
        $newToken = $this->orders->claim(1, $this->now->modify('+16 minutes'));
        self::assertNotNull($newToken);
        $this->orders->finish(1, $token, 'sent', $this->now);
        self::assertSame('sending', $this->db->table('order_delay_mail_logs')->value('status'));
        $this->orders->finish(1, $newToken, 'sent', $this->now->modify('+16 minutes'));
        self::assertNull($this->orders->claim(1, $this->now->modify('+1 day')));
    }

    public function test_rechecks_shipment_status_after_claim_before_sending(): void
    {
        $this->order(1);
        $this->product(1, 11, 'Collare', '1 giorno');
        $changed = false;
        $this->db->getConnection()->beforeExecuting(function ($sql) use (&$changed): void {
            if (!$changed && str_starts_with($sql, 'update "ps_order_delay_mail_logs"')) {
                $changed = true;
                $this->db->table('orders')->where('id_order', 1)->update(['current_state' => 4]);
            }
        });
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('sendOrderDelayMail');
        $this->runCommand($mailer);
        self::assertTrue($changed);
        self::assertSame('pending', $this->db->table('order_delay_mail_logs')->value('status'));
    }

    public function test_extended_product_deadline_after_claim_prevents_the_notice(): void
    {
        $this->order(1);
        $this->product(1, 11, 'Collare', '1 giorno');
        $changed = false;
        $this->db->getConnection()->beforeExecuting(function ($sql) use (&$changed): void {
            if (!$changed && str_starts_with($sql, 'update "ps_order_delay_mail_logs"')) {
                $changed = true;
                $this->db->table('product_lang')->update(['available_now' => '50 giorni']);
            }
        });
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('sendOrderDelayMail');
        $this->runCommand($mailer);
        self::assertTrue($changed);
        self::assertSame('pending', $this->db->table('order_delay_mail_logs')->value('status'));
    }

    public function test_missing_email_and_invalid_limits_do_not_send(): void
    {
        $this->order(1);
        $this->product(1, 11, 'Collare', '1 giorno');
        $this->db->table('customer')->update(['email' => '']);
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('sendOrderDelayMail');
        $this->runCommand($mailer);
        foreach (['0', '-1', '1.5', 'invalid'] as $limit) {
            self::assertSame(2, $this->runCommand($mailer, ['--limit' => $limit])->getStatusCode());
        }
        self::assertSame(0, $this->db->table('order_delay_mail_logs')->count());
    }

    public function test_scheduler_runs_at_nine_in_rome_in_summer_and_winter_and_is_disabled_by_default(): void
    {
        $messages = array_filter((new AppScheduleProvider())->getSchedule()->getRecurringMessages(), static fn ($message): bool => (string) $message->getProvider() === SendOrderDelayMailMessage::class);
        self::assertCount(1, $messages);
        $trigger = reset($messages)->getTrigger();
        self::assertSame('2026-07-01 07:00', $trigger->getNextRunDate(new DateTimeImmutable('2026-07-01 00:00 UTC'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i'));
        self::assertSame('2026-12-22 08:00', $trigger->getNextRunDate(new DateTimeImmutable('2026-12-22 00:00 UTC'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i'));
        $this->order(1);
        $this->product(1, 11, 'Collare', '1 giorno');
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('sendOrderDelayMail');
        $capsule = $this->db;
        $container = new Container();
        require __DIR__ . '/../config/di/repositories-di.php';
        require __DIR__ . '/../config/di/commands-di.php';
        require __DIR__ . '/../config/di/scheduler-di.php';
        $container->set(MailerInterface::class, $mailer);
        $container->get(SendOrderDelayMailMessageHandler::class)(new SendOrderDelayMailMessage());
        self::assertSame(0, $this->db->table('order_delay_mail_logs')->count());
    }

    private function order(int $id, array $values = []): void
    {
        $this->db->table('orders')->insert($values + ['id_order' => $id, 'reference' => 'REF-' . $id]);
    }

    private function product(int $orderId, int $productId, string $name, string $days): void
    {
        $this->db->table('product')->insert(['id_product' => $productId]);
        $this->db->table('product_lang')->insert(['id_product' => $productId, 'available_now' => $days]);
        $this->db->table('order_detail')->insert(['id_order' => $orderId, 'product_id' => $productId, 'product_name' => $name]);
    }

    private function runCommand(MailerInterface $mailer, array $options = []): CommandTester
    {
        $tester = new CommandTester(new SendOrderDelayMailCommand($this->orders, $mailer, fn () => $this->now));
        $tester->execute($options);
        return $tester;
    }
}
