<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\Payments\StripeConnectService;
use Psr\Log\NullLogger;

final class StripeConnectServiceTest extends TestCase
{
    public function test_protection_fee_is_not_allocated_to_artisans(): void
    {
        $service = new StripeConnectService(new Manager(), null, new \Stripe\StripeClient('sk_test_example'));
        $method = new ReflectionMethod(StripeConnectService::class, 'sellerAllocationsFromCheckoutSnapshot');
        $snapshot = [
            'currency' => 'EUR',
            'totals' => ['grand_total_cents' => 9090, 'shipping_cents' => 690, 'protection_cents' => 400],
            'sellers' => [['manufacturer_id' => 7, 'gross_cents' => 8000, 'commission_basis_points' => 2000]],
        ];
        self::assertSame([['manufacturer_id' => 7, 'amount' => 6400]], $method->invoke($service, $snapshot, 9090, 'EUR'));
    }

    private mixed $previousFacadeApplication;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousFacadeApplication = Facade::getFacadeApplication();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(['log' => new \Psr\Log\NullLogger()]);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacadeApplication);

        parent::tearDown();
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_gift_card_transfers_split_charge_and_platform_funding_idempotently(): void
    {
        $previousFlow = $_ENV['STRIPE_PAYMENT_FLOW'] ?? null;
        $previousEnabled = $_ENV['STRIPE_CONNECT_ENABLED'] ?? null;
        $_ENV['STRIPE_PAYMENT_FLOW'] = 'connect';
        $_ENV['STRIPE_CONNECT_ENABLED'] = 'true';
        try {
            $db = new Manager(new \Illuminate\Container\Container());
            $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
            $db->setAsGlobal();
            $db->bootEloquent();
            $this->createTransferTables($db);
            $db->schema()->create('stripe_checkout_snapshots', function ($table): void {
                $table->string('gift_card_reservation_id');
                $table->unsignedBigInteger('order_id');
                $table->dateTime('gift_card_settled_at')->nullable();
            });
            $reservationId = str_repeat('a', 32);
            $db->table('stripe_checkout_snapshots')->insert(['gift_card_reservation_id' => $reservationId,
                'order_id' => 42, 'gift_card_settled_at' => '2026-11-11 09:00:00']);
            $paymentIntents = new class {
                public function retrieve(string $id, array $params): \Stripe\PaymentIntent
                {
                    return \Stripe\PaymentIntent::constructFrom(['id' => $id, 'status' => 'succeeded',
                        'amount_received' => 2500, 'currency' => 'eur', 'latest_charge' => 'ch_test123']);
                }
            };
            $transfers = new class {
                public array $calls = [];
                public function create(array $params, array $options): \Stripe\Transfer {
                    $this->calls[] = $params;
                    return \Stripe\Transfer::constructFrom(['id' => 'tr_test' . count($this->calls)]);
                }
            };
            $stripe = new class($paymentIntents, $transfers) extends \Stripe\StripeClient {
                public function __construct(private object $intents, private object $transfers) { parent::__construct('sk_test_123'); }
                public function getService($name) {
                    return match ($name) { 'paymentIntents' => $this->intents, 'transfers' => $this->transfers, default => parent::getService($name) };
                }
            };
            $service = new StripeConnectService($db, null, $stripe);
            $snapshot = ['currency' => 'EUR', 'totals' => ['grand_total_cents' => 7500, 'shipping_cents' => 0],
                'sellers' => [['manufacturer_id' => 7, 'gross_cents' => 7500, 'commission_basis_points' => 2000]],
                'gift_card' => ['reservation_id' => $reservationId, 'gift_card_cents' => 5000, 'stripe_cents' => 2500]];
            $service->createTransfersForOrder(42, 'pi_test123', 'dz_cart_42', new DateTimeImmutable(), $snapshot);
            $service->createTransfersForOrder(42, 'pi_test123', 'dz_cart_42', new DateTimeImmutable(), $snapshot);
            $rows = $db->table('stripe_connect_transfers')->orderBy('amount')->get()->all();
            self::assertCount(2, $rows);
            self::assertSame(2000, (int) $rows[0]->amount);
            self::assertSame('ch_test123', $rows[0]->stripe_charge_id);
            self::assertSame(4000, (int) $rows[1]->amount);
            self::assertNull($rows[1]->stripe_charge_id);

            $fullReservation = str_repeat('c', 32);
            $db->table('stripe_checkout_snapshots')->insert(['gift_card_reservation_id' => $fullReservation,
                'order_id' => 43, 'gift_card_settled_at' => '2026-11-11 09:00:00']);
            $snapshot['gift_card'] = ['reservation_id' => $fullReservation, 'gift_card_cents' => 7500, 'stripe_cents' => 0];
            $service->createTransfersForOrder(43, 'gc_' . $fullReservation, 'dz_cart_43', new DateTimeImmutable(), $snapshot);
            $full = $db->table('stripe_connect_transfers')->where('order_id', 43)->get()->all();
            self::assertCount(1, $full);
            self::assertSame(6000, (int) $full[0]->amount);
            self::assertNull($full[0]->stripe_charge_id);

            $coveredReservation = str_repeat('d', 32);
            $db->table('stripe_checkout_snapshots')->insert(['gift_card_reservation_id' => $coveredReservation,
                'order_id' => 44, 'gift_card_settled_at' => '2026-11-11 09:00:00']);
            $snapshot['gift_card'] = ['reservation_id' => $coveredReservation, 'gift_card_cents' => 7470,
                'stripe_cents' => 0, 'platform_cents' => 30];
            $service->createTransfersForOrder(44, 'gc_' . $coveredReservation, 'dz_cart_44', new DateTimeImmutable(), $snapshot);
            $service->createTransfersForOrder(44, 'gc_' . $coveredReservation, 'dz_cart_44', new DateTimeImmutable(), $snapshot);
            $covered = $db->table('stripe_connect_transfers')->where('order_id', 44)->get()->all();
            self::assertCount(1, $covered);
            self::assertSame(6000, (int) $covered[0]->amount);
            self::assertNull($covered[0]->stripe_charge_id);
            $now = gmdate('Y-m-d H:i:s');
            $db->table('stripe_connect_accounts')->insert(['manufacturer_id' => 7, 'stripe_account_id' => 'acct_test123',
                'account_type' => 'express', 'country' => 'IT', 'details_submitted' => false, 'charges_enabled' => false,
                'payouts_enabled' => false, 'transfers_enabled' => false, 'created_at' => $now, 'updated_at' => $now]);
            $account = \Stripe\Account::constructFrom(['id' => 'acct_test123', 'type' => 'express', 'country' => 'IT',
                'details_submitted' => true, 'charges_enabled' => true, 'payouts_enabled' => true,
                'capabilities' => ['transfers' => 'active'], 'requirements' => ['currently_due' => []]]);
            self::assertSame(4, $service->handleAccountUpdated($account, new DateTimeImmutable()));
            $byAmount = [];
            foreach ($transfers->calls as $call) $byAmount[$call['amount']] = $call;
            self::assertSame('ch_test123', $byAmount[2000]['source_transaction']);
            self::assertArrayNotHasKey('source_transaction', $byAmount[4000]);
            self::assertArrayNotHasKey('source_transaction', $byAmount[6000]);
        } finally {
            $this->restoreEnvironment('STRIPE_PAYMENT_FLOW', $previousFlow);
            $this->restoreEnvironment('STRIPE_CONNECT_ENABLED', $previousEnabled);
        }
    }

    public function test_creates_one_express_account_per_manufacturer(): void
    {
        $db = new Manager();
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->bootEloquent();
        $db->schema()->create('stripe_connect_accounts', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('manufacturer_id')->unique();
            $table->string('stripe_account_id')->unique();
            $table->string('account_type');
            $table->string('country', 2);
            $table->boolean('details_submitted');
            $table->boolean('charges_enabled');
            $table->boolean('payouts_enabled');
            $table->boolean('transfers_enabled');
            $table->text('requirements_due')->nullable();
            $table->dateTime('last_synced_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });

        $accounts = new class {
            public int $createCalls = 0;
            public int $loginLinkCalls = 0;
            public array $createParams = [];
            public array $createOptions = [];
            public ?string $loginLinkAccountId = null;

            public function create(array $params, array $options): \Stripe\Account
            {
                ++$this->createCalls;
                $this->createParams = $params;
                $this->createOptions = $options;
                return $this->account();
            }

            public function retrieve(string $id, array $params): \Stripe\Account
            {
                return $this->account();
            }

            public function createLoginLink(string $accountId, array $params): \Stripe\LoginLink
            {
                ++$this->loginLinkCalls;
                $this->loginLinkAccountId = $accountId;
                return \Stripe\LoginLink::constructFrom([
                    'url' => 'https://connect.stripe.com/express/acct_manufacturer_7/login-token',
                ]);
            }

            private function account(): \Stripe\Account
            {
                return \Stripe\Account::constructFrom([
                    'id' => 'acct_manufacturer_7',
                    'type' => 'express',
                    'country' => 'IT',
                    'details_submitted' => false,
                    'charges_enabled' => false,
                    'payouts_enabled' => false,
                    'capabilities' => ['transfers' => 'inactive'],
                    'requirements' => ['currently_due' => ['external_account']],
                ]);
            }
        };
        $stripe = new class($accounts) extends \Stripe\StripeClient {
            public function __construct(private object $accounts)
            {
                parent::__construct('sk_test_123');
            }

            public function getService($name)
            {
                return $name === 'accounts' ? $this->accounts : parent::getService($name);
            }
        };

        $service = new StripeConnectService($db, null, $stripe);
        $first = $service->createAccount(7, 'seller@example.test');
        $second = $service->createAccount(7, 'seller@example.test');

        self::assertTrue($first['created']);
        self::assertFalse($second['created']);
        self::assertSame(1, $accounts->createCalls);
        self::assertSame('express', $accounts->createParams['type']);
        self::assertSame([
            'card_payments' => ['requested' => true],
            'transfers' => ['requested' => true],
        ], $accounts->createParams['capabilities']);
        self::assertSame('7', $accounts->createParams['metadata']['manufacturer_id']);
        self::assertSame('connect:account:v2:manufacturer:7', $accounts->createOptions['idempotency_key']);

        self::assertSame([
            'dashboard_url' => 'https://connect.stripe.com/express/acct_manufacturer_7/login-token',
        ], $service->createDashboardLoginLink(7));
        self::assertSame(1, $accounts->loginLinkCalls);
        self::assertSame('acct_manufacturer_7', $accounts->loginLinkAccountId);
    }

    public function test_keeps_an_unregistered_seller_payout_pending_then_transfers_it_when_connect_becomes_ready(): void
    {
        $previousFlow = $_ENV['STRIPE_PAYMENT_FLOW'] ?? null;
        $previousEnabled = $_ENV['STRIPE_CONNECT_ENABLED'] ?? null;
        $_ENV['STRIPE_PAYMENT_FLOW'] = 'connect';
        $_ENV['STRIPE_CONNECT_ENABLED'] = 'true';

        try {
            $db = new Manager();
            $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
            $db->bootEloquent();
            $this->createTransferTables($db);
            $db->table('manufacturer_details')->insert(['id_manufacturer' => 7, 'commission' => '20.00']);
            // The catalog product has been reassigned after Checkout. The
            // frozen checkout snapshot still names seller 7, who must receive
            // the allocation for this already-paid basket.
            $db->table('product')->insert(['id_product' => 10, 'id_manufacturer' => 99]);
            $db->table('orders')->insert(['id_order' => 42, 'total_shipping_tax_incl' => '6.10']);
            $db->table('order_detail')->insert(['id_order' => 42, 'product_id' => 10, 'total_price_tax_incl' => '45.00']);

            $accounts = new class {
                public bool $ready = false;

                public function create(array $params, array $options): \Stripe\Account
                {
                    return $this->account();
                }

                public function retrieve(string $id, array $params): \Stripe\Account
                {
                    return $this->account();
                }

                public function account(): \Stripe\Account
                {
                    return \Stripe\Account::constructFrom([
                        'id' => 'acct_manufacturer_7',
                        'type' => 'express',
                        'country' => 'IT',
                        'details_submitted' => $this->ready,
                        'charges_enabled' => $this->ready,
                        'payouts_enabled' => $this->ready,
                        'capabilities' => ['transfers' => $this->ready ? 'active' : 'inactive'],
                        'requirements' => ['currently_due' => $this->ready ? [] : ['external_account']],
                    ]);
                }
            };
            $paymentIntents = new class {
                public function retrieve(string $id, array $params): \Stripe\PaymentIntent
                {
                    return \Stripe\PaymentIntent::constructFrom([
                        'id' => $id,
                        'currency' => 'eur',
                        'amount_received' => 6610,
                        'latest_charge' => 'ch_order_42',
                    ]);
                }
            };
            $transfers = new class {
                public int $createCalls = 0;
                /** @var array<string, mixed> */
                public array $lastParams = [];

                public function create(array $params, array $options): \Stripe\Transfer
                {
                    ++$this->createCalls;
                    $this->lastParams = $params;
                    return \Stripe\Transfer::constructFrom(['id' => 'tr_pending_42']);
                }
            };
            $stripe = new class($accounts, $paymentIntents, $transfers) extends \Stripe\StripeClient {
                public function __construct(private object $accounts, private object $paymentIntents, private object $transfers)
                {
                    parent::__construct('sk_test_123');
                }

                public function getService($name)
                {
                    return match ($name) {
                        'accounts' => $this->accounts,
                        'paymentIntents' => $this->paymentIntents,
                        'transfers' => $this->transfers,
                        default => parent::getService($name),
                    };
                }
            };

            $service = new StripeConnectService($db, null, $stripe);
            $service->createTransfersForOrder(42, 'pi_order42', 'dz_cart_42', new DateTimeImmutable('2026-10-19 10:00:00 UTC'), [
                'currency' => 'EUR',
                'totals' => ['shipping_cents' => 610, 'grand_total_cents' => 6610],
                'sellers' => [['manufacturer_id' => 7, 'gross_cents' => 6000, 'commission_basis_points' => 2000]],
            ]);

            $pending = $db->table('stripe_connect_transfers')->first();
            self::assertSame('pending', $pending->status);
            self::assertNull($pending->stripe_account_id);
            self::assertSame('seller_account_not_ready', $pending->failure_code);
            self::assertSame(7, (int) $pending->manufacturer_id);
            self::assertSame(4800, $pending->amount);
            self::assertSame(0, $transfers->createCalls);

            $service->createAccount(7, 'seller@example.test');
            $accounts->ready = true;
            self::assertSame(1, $service->handleAccountUpdated($accounts->account(), new DateTimeImmutable('2026-10-19 10:05:00 UTC')));

            $settled = $db->table('stripe_connect_transfers')->first();
            self::assertSame('paid', $settled->status);
            self::assertSame('acct_manufacturer_7', $settled->stripe_account_id);
            self::assertSame('tr_pending_42', $settled->stripe_transfer_id);
            self::assertNull($settled->failure_code);
            self::assertSame(1, $transfers->createCalls);
            self::assertSame(4800, $transfers->lastParams['amount']);

            self::assertSame(0, $service->handleAccountUpdated($accounts->account(), new DateTimeImmutable('2026-10-19 10:06:00 UTC')));
            self::assertSame(1, $transfers->createCalls);
        } finally {
            $this->restoreEnvironment('STRIPE_PAYMENT_FLOW', $previousFlow);
            $this->restoreEnvironment('STRIPE_CONNECT_ENABLED', $previousEnabled);
        }
    }

    public function test_persists_then_retries_allocation_when_the_order_becomes_readable(): void
    {
        $previousFlow = $_ENV['STRIPE_PAYMENT_FLOW'] ?? null;
        $previousEnabled = $_ENV['STRIPE_CONNECT_ENABLED'] ?? null;
        $_ENV['STRIPE_PAYMENT_FLOW'] = 'connect';
        $_ENV['STRIPE_CONNECT_ENABLED'] = 'true';

        try {
            $db = new Manager();
            $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
            $db->bootEloquent();
            $this->createTransferTables($db);
            $db->table('manufacturer_details')->insert(['id_manufacturer' => 7, 'commission' => '20.00']);
            $db->table('product')->insert(['id_product' => 10, 'id_manufacturer' => 7]);

            $paymentIntents = new class {
                public function retrieve(string $id, array $params): \Stripe\PaymentIntent
                {
                    return \Stripe\PaymentIntent::constructFrom([
                        'id' => $id,
                        'currency' => 'eur',
                        'amount_received' => 8080,
                        'latest_charge' => 'ch_order_83',
                    ]);
                }
            };
            $stripe = new class($paymentIntents) extends \Stripe\StripeClient {
                public function __construct(private object $paymentIntents)
                {
                    parent::__construct('sk_test_123');
                }

                public function getService($name)
                {
                    return $name === 'paymentIntents' ? $this->paymentIntents : parent::getService($name);
                }
            };
            $service = new StripeConnectService($db, null, $stripe);
            $occurredAt = new DateTimeImmutable('2026-10-22 11:32:12 UTC');
            $service->enqueueTransferAllocation(713, 'pi_order83', 'dz_cart_713', $occurredAt);

            // The first attempt sees a delayed PrestaShop write and leaves a
            // durable job instead of losing the seller allocation.
            self::assertFalse($service->processTransferAllocation('pi_order83'));
            $queued = $db->table('stripe_connect_transfer_jobs')->first();
            self::assertSame('pending', $queued->status);
            self::assertSame('order_not_available', $queued->last_error);
            self::assertSame(1, (int) $queued->attempt_count);

            $db->table('orders')->insert([
                'id_order' => 83,
                'id_cart' => 713,
                'total_shipping_tax_incl' => '0.000000',
            ]);
            $db->table('order_detail')->insert([
                'id_order' => 83,
                'product_id' => 10,
                'total_price_tax_incl' => '80.800000',
            ]);

            self::assertTrue($service->processTransferAllocation('pi_order83'));
            $completed = $db->table('stripe_connect_transfer_jobs')->first();
            self::assertSame('completed', $completed->status);
            self::assertSame(83, (int) $completed->order_id);

            $transfer = $db->table('stripe_connect_transfers')->first();
            self::assertSame(83, (int) $transfer->order_id);
            self::assertSame('pi_order83', $transfer->stripe_payment_intent_id);
            self::assertSame(6464, (int) $transfer->amount);
            self::assertSame('pending', $transfer->status);
        } finally {
            $this->restoreEnvironment('STRIPE_PAYMENT_FLOW', $previousFlow);
            $this->restoreEnvironment('STRIPE_CONNECT_ENABLED', $previousEnabled);
        }
    }

    public function test_marks_an_unresolved_allocation_for_manual_review_after_five_attempts(): void
    {
        $previousFlow = $_ENV['STRIPE_PAYMENT_FLOW'] ?? null;
        $previousEnabled = $_ENV['STRIPE_CONNECT_ENABLED'] ?? null;
        $_ENV['STRIPE_PAYMENT_FLOW'] = 'connect';
        $_ENV['STRIPE_CONNECT_ENABLED'] = 'true';

        try {
            $db = new Manager();
            $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
            $db->bootEloquent();
            $this->createTransferTables($db);
            $service = new StripeConnectService($db, null, new \Stripe\StripeClient('sk_test_123'));
            $service->enqueueTransferAllocation(713, 'pi_missingorder', 'dz_cart_713', new DateTimeImmutable('2026-10-22 11:32:12 UTC'));

            for ($attempt = 1; $attempt <= 5; ++$attempt) {
                self::assertFalse($service->processTransferAllocation('pi_missingorder'));
            }

            $job = $db->table('stripe_connect_transfer_jobs')->first();
            self::assertSame('manual_review', $job->status);
            self::assertSame(5, (int) $job->attempt_count);

            // A regular scheduler run leaves terminal jobs alone; an operator
            // may still use the explicit recovery command to force a retry.
            self::assertFalse($service->processTransferAllocation('pi_missingorder'));
            self::assertSame(5, (int) $db->table('stripe_connect_transfer_jobs')->value('attempt_count'));
        } finally {
            $this->restoreEnvironment('STRIPE_PAYMENT_FLOW', $previousFlow);
            $this->restoreEnvironment('STRIPE_CONNECT_ENABLED', $previousEnabled);
        }
    }

    public function test_prorates_successful_customer_refunds_and_reverses_only_paid_seller_transfers(): void
    {
        $previousFlow = $_ENV['STRIPE_PAYMENT_FLOW'] ?? null;
        $previousEnabled = $_ENV['STRIPE_CONNECT_ENABLED'] ?? null;
        $_ENV['STRIPE_PAYMENT_FLOW'] = 'connect';
        $_ENV['STRIPE_CONNECT_ENABLED'] = 'true';

        try {
            $db = new Manager();
            $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
            $db->bootEloquent();
            $this->createTransferTables($db);
            $this->paidTransfer($db, 11, 7, 4800, 'tr_seller_7');
            $this->paidTransfer($db, 11, 8, 3200, 'tr_seller_8');

            $transfers = new class {
                /** @var list<array{transfer:string, amount:int, key:string}> */
                public array $reversals = [];

                public function createReversal(string $transferId, array $params, array $options): \Stripe\TransferReversal
                {
                    $this->reversals[] = [
                        'transfer' => $transferId,
                        'amount' => $params['amount'],
                        'key' => $options['idempotency_key'],
                    ];
                    return \Stripe\TransferReversal::constructFrom(['id' => 'trr_' . count($this->reversals)]);
                }
            };
            $service = new StripeConnectService($db, null, $this->recoveryStripeClient($transfers));
            $occurredAt = new DateTimeImmutable('2026-10-22 10:00:00 UTC');

            // A €50 refund on a €100 payment recovers 50% of each seller's
            // net transfer (€24 and €16); the remaining €10 is the platform
            // share and is not charged to either seller.
            $service->reconcileRefund('pi_recovery_11', 're_partial_11', 5000, 'EUR', 'available', $occurredAt);
            self::assertSame([
                ['transfer' => 'tr_seller_7', 'amount' => 2400, 'key' => $this->reversalKey('refund', 're_partial_11', 1)],
                ['transfer' => 'tr_seller_8', 'amount' => 1600, 'key' => $this->reversalKey('refund', 're_partial_11', 2)],
            ], $transfers->reversals);
            self::assertSame(['reversed', 'reversed'], $db->table('stripe_connect_transfer_reversals')->orderBy('id')->pluck('status')->all());

            // Stripe may retry the same event. The stored case id makes the
            // allocation and Transfer reversals exactly once.
            $service->reconcileRefund('pi_recovery_11', 're_partial_11', 5000, 'EUR', 'available', $occurredAt);
            self::assertCount(2, $transfers->reversals);

            // A second €50 refund reaches the original paid total, so only
            // the remaining seller amount is recovered.
            $service->reconcileRefund('pi_recovery_11', 're_remaining_11', 5000, 'EUR', 'available', $occurredAt);
            self::assertSame([2400, 1600, 2400, 1600], array_column($transfers->reversals, 'amount'));
        } finally {
            $this->restoreEnvironment('STRIPE_PAYMENT_FLOW', $previousFlow);
            $this->restoreEnvironment('STRIPE_CONNECT_ENABLED', $previousEnabled);
        }
    }

    public function test_cancels_unpaid_seller_transfer_and_records_dispute_for_manual_review(): void
    {
        $previousFlow = $_ENV['STRIPE_PAYMENT_FLOW'] ?? null;
        $previousEnabled = $_ENV['STRIPE_CONNECT_ENABLED'] ?? null;
        $_ENV['STRIPE_PAYMENT_FLOW'] = 'connect';
        $_ENV['STRIPE_CONNECT_ENABLED'] = 'true';

        try {
            $db = new Manager();
            $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
            $db->bootEloquent();
            $this->createTransferTables($db);
            $this->pendingTransfer($db, 11, 7, 4800);
            $this->paidTransfer($db, 11, 8, 3200, 'tr_seller_8');

            $transfers = new class {
                public int $reverseCalls = 0;

                public function createReversal(string $transferId, array $params, array $options): \Stripe\TransferReversal
                {
                    ++$this->reverseCalls;
                    return \Stripe\TransferReversal::constructFrom(['id' => 'trr_unexpected']);
                }
            };
            $service = new StripeConnectService($db, null, $this->recoveryStripeClient($transfers));
            $service->reconcileRefund('pi_recovery_11', 're_full_11', 10000, 'EUR', 'available', new DateTimeImmutable('2026-10-22 10:00:00 UTC'));

            $pending = $db->table('stripe_connect_transfers')->where('manufacturer_id', 7)->first();
            self::assertSame('cancelled', $pending->status);
            self::assertSame(0, $pending->amount);
            self::assertSame('refunded_before_transfer', $pending->failure_code);
            self::assertSame(1, $transfers->reverseCalls);

            $service->registerDispute('ch_recovery_11', 'dp_11', 2500, 'EUR');
            $disputes = $db->table('stripe_connect_transfer_reversals')->where('kind', 'dispute')->orderBy('stripe_connect_transfer_id')->get();
            self::assertSame(['pending_review', 'pending_review'], $disputes->pluck('status')->all());
            self::assertSame([1200, 800], $disputes->pluck('amount')->all());
            self::assertSame(1, $transfers->reverseCalls, 'A dispute must not automatically reverse a seller transfer.');
        } finally {
            $this->restoreEnvironment('STRIPE_PAYMENT_FLOW', $previousFlow);
            $this->restoreEnvironment('STRIPE_CONNECT_ENABLED', $previousEnabled);
        }
    }

    public function test_keeps_a_failed_transfer_reversal_for_explicit_recovery(): void
    {
        $previousFlow = $_ENV['STRIPE_PAYMENT_FLOW'] ?? null;
        $previousEnabled = $_ENV['STRIPE_CONNECT_ENABLED'] ?? null;
        $_ENV['STRIPE_PAYMENT_FLOW'] = 'connect';
        $_ENV['STRIPE_CONNECT_ENABLED'] = 'true';

        try {
            $db = new Manager();
            $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
            $db->bootEloquent();
            $this->createTransferTables($db);
            $this->paidTransfer($db, 11, 7, 4800, 'tr_seller_7');

            $transfers = new class {
                public bool $insufficientBalance = true;
                public int $calls = 0;

                public function createReversal(string $transferId, array $params, array $options): \Stripe\TransferReversal
                {
                    ++$this->calls;
                    if ($this->insufficientBalance) {
                        throw new \RuntimeException('Seller balance is insufficient for the reversal.');
                    }
                    return \Stripe\TransferReversal::constructFrom(['id' => 'trr_recovered']);
                }
            };
            $service = new StripeConnectService($db, null, $this->recoveryStripeClient($transfers));
            $service->reconcileRefund('pi_recovery_11', 're_recovery_11', 10000, 'EUR', 'available', new DateTimeImmutable('2026-10-22 10:00:00 UTC'));

            self::assertSame('recovery_required', $db->table('stripe_connect_transfer_reversals')->value('status'));
            self::assertSame(1, $transfers->calls);

            $transfers->insufficientBalance = false;
            self::assertSame(1, $service->retryPendingRefundReversals());
            self::assertSame('reversed', $db->table('stripe_connect_transfer_reversals')->value('status'));
            self::assertSame(2, $transfers->calls);
        } finally {
            $this->restoreEnvironment('STRIPE_PAYMENT_FLOW', $previousFlow);
            $this->restoreEnvironment('STRIPE_CONNECT_ENABLED', $previousEnabled);
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_manual_supplement_is_previewed_then_transferred_once_and_rejects_refunds(): void
    {
        $_ENV['STRIPE_PAYMENT_FLOW'] = 'connect';
        $_ENV['STRIPE_CONNECT_ENABLED'] = 'true';
        $db = new Manager(new \Illuminate\Container\Container());
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->setAsGlobal();
        $db->bootEloquent();
        $this->createTransferTables($db);
        $this->paidTransfer($db, 42, 7, 4400, 'tr_original');
        $db->table('stripe_connect_accounts')->insert([
            'manufacturer_id' => 7, 'stripe_account_id' => 'acct_seller_7', 'account_type' => 'express',
            'country' => 'IT', 'details_submitted' => true, 'charges_enabled' => true, 'payouts_enabled' => true,
            'transfers_enabled' => true, 'created_at' => '2026-10-22 09:00:00', 'updated_at' => '2026-10-22 09:00:00',
        ]);
        $intents = new class {
            public function retrieve(string $id, array $params): \Stripe\PaymentIntent
            {
                $paypal = $id === 'pi_paypal';
                return \Stripe\PaymentIntent::constructFrom(['id' => $id, 'status' => 'succeeded', 'currency' => 'eur',
                    'amount_received' => $paypal ? 500 : 1000, 'latest_charge' => ['id' => $paypal ? 'py_paypal' : 'ch_supplement', 'object' => 'charge',
                        'status' => 'succeeded', 'amount_captured' => $paypal ? 500 : 1000, 'amount_refunded' => $id === 'pi_refunded' ? 100 : 0,
                        'payment_method_details' => ['type' => match ($id) {
                            'pi_paypal' => 'paypal', 'pi_scalapay' => 'scalapay', 'pi_klarna' => 'klarna',
                            'pi_sepa' => 'sepa_debit', default => 'card',
                        }], 'transfer_data' => null]]);
            }
        };
        $accounts = new class {
            public function retrieve(string $id, array $params): \Stripe\Account
            {
                return \Stripe\Account::constructFrom(['id' => $id, 'type' => 'express', 'country' => 'IT',
                    'details_submitted' => true, 'charges_enabled' => true, 'payouts_enabled' => true,
                    'capabilities' => ['transfers' => 'active'], 'requirements' => ['currently_due' => []]]);
            }
        };
        $transfers = new class {
            public array $calls = [];
            public bool $fail = false;
            public function create(array $params, array $options): \Stripe\Transfer
            {
                $this->calls[] = [$params, $options];
                if ($this->fail) throw new \RuntimeException('Timeout contacting Stripe');
                return \Stripe\Transfer::constructFrom(['id' => count($this->calls) === 1 ? 'tr_supplement' : 'tr_paypal']);
            }
            public function retrieve(string $id, array $params): \Stripe\Transfer
            {
                return \Stripe\Transfer::constructFrom(['id' => $id]);
            }
        };
        $stripe = new class($intents, $transfers, $accounts) extends \Stripe\StripeClient {
            public function __construct(private object $intents, private object $transfers, private object $accounts) { parent::__construct('sk_test_123'); }
            public function getService($name) {
                return match ($name) { 'paymentIntents' => $this->intents, 'transfers' => $this->transfers, 'accounts' => $this->accounts, default => parent::getService($name) };
            }
        };
        $service = new StripeConnectService($db, null, $stripe);
        self::assertSame('preview', $service->manualSupplementTransfer(42, 7, 'pi_extra', 1000, 800, false)['status']);
        self::assertCount(0, $transfers->calls);
        self::assertSame('tr_supplement', $service->manualSupplementTransfer(42, 7, 'pi_extra', 1000, 800, true)['transfer_id']);
        self::assertSame('paid', $service->manualSupplementTransfer(42, 7, 'pi_extra', 1000, 800, true)['status']);
        self::assertCount(1, $transfers->calls);
        self::assertSame('ch_supplement', $transfers->calls[0][0]['source_transaction']);
        self::assertSame('acct_seller_7', $transfers->calls[0][0]['destination']);
        self::assertSame(800, $transfers->calls[0][0]['amount']);
        self::assertSame('paid', $db->table('stripe_connect_transfers')->where('stripe_payment_intent_id', 'pi_extra')->value('status'));
        try {
            $service->manualSupplementTransfer(42, 7, 'pi_extra', 1000, 900, true);
            self::fail('A completed supplement cannot be changed.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('dati diversi', $exception->getMessage());
        }
        try {
            $service->manualSupplementTransfer(42, 7, 'pi_refunded', 1000, 800, true);
            self::fail('Refunded payment must be rejected.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('non rimborsato', $exception->getMessage());
        }
        self::assertCount(1, $transfers->calls);
        self::assertSame('preview', $service->manualSupplementTransfer(42, 7, 'pi_paypal', 500, 400, false)['status']);
        self::assertSame('tr_paypal', $service->manualSupplementTransfer(42, 7, 'pi_paypal', 500, 400, true)['transfer_id']);
        self::assertSame('py_paypal', $transfers->calls[1][0]['source_transaction']);
        self::assertSame(400, $transfers->calls[1][0]['amount']);
        self::assertSame('paid', $service->manualSupplementTransfer(42, 7, 'pi_paypal', 500, 400, true)['status']);
        foreach (['pi_scalapay', 'pi_klarna', 'pi_sepa'] as $paymentIntent) {
            self::assertSame('preview', $service->manualSupplementTransfer(42, 7, $paymentIntent, 1000, 800, false)['status']);
        }
        self::assertSame('tr_paypal', $service->manualSupplementTransfer(42, 7, 'pi_scalapay', 1000, 800, true)['transfer_id']);
        self::assertSame('ch_supplement', $transfers->calls[2][0]['source_transaction']);
        self::assertCount(3, $transfers->calls);
        $transfers->fail = true;
        try {
            $service->manualSupplementTransfer(42, 7, 'pi_timeout', 1000, 800, true);
            self::fail('A Stripe timeout must be surfaced.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Timeout contacting Stripe', $exception->getMessage());
        }
        self::assertSame('manual_review', $db->table('stripe_connect_transfers')->where('stripe_payment_intent_id', 'pi_timeout')->value('status'));
        try {
            $service->manualSupplementTransfer(42, 7, 'pi_timeout', 1000, 800, true);
            self::fail('An ambiguous transfer must not be sent again.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('manual_review', $exception->getMessage());
        }
        self::assertCount(4, $transfers->calls);
    }

    /**
     * @dataProvider manualPaymentFlows
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_manual_payment_can_be_split_between_sellers_without_repeating_legacy_transfers(bool $initial, bool $legacy): void
    {
        [$service, $db, $transfers] = $this->manualTransferFixture($initial);
        $prefix = $initial ? 'connect:manual-initial:' : 'connect:manual-supplement:';
        $rootKey = $prefix . hash('sha256', 'pi_manual');
        if ($legacy) {
            $db->table('stripe_connect_transfers')->insert([
                'order_id' => 42, 'manufacturer_id' => 4, 'stripe_account_id' => 'acct_seller_4',
                'stripe_payment_intent_id' => 'pi_manual', 'stripe_charge_id' => 'ch_manual', 'stripe_transfer_id' => 'tr_legacy',
                'transfer_group' => $initial ? 'manual_pi_manual' : 'dz_cart_11', 'idempotency_key' => $rootKey,
                'amount' => 9500, 'original_amount' => 9500, 'currency' => 'EUR', 'status' => 'paid',
                'created_at' => '2026-12-04 09:00:00', 'updated_at' => '2026-12-04 09:00:00',
            ]);
        }
        $method = $initial ? 'manualInitialTransfer' : 'manualSupplementTransfer';
        self::assertSame($legacy ? 'paid' : 'preview', $service->$method(42, 4, 'pi_manual', 20000, 9500, false)['status']);
        self::assertCount(0, $transfers->calls);
        $first = $service->$method(42, 4, 'pi_manual', 20000, 9500, true);
        self::assertSame($legacy ? 'tr_legacy' : 'tr_manual_1', $first['transfer_id']);
        self::assertSame($rootKey, $db->table('stripe_connect_transfers')->where('stripe_payment_intent_id', 'pi_manual')->value('idempotency_key'));
        $preview = $service->$method(42, 7, 'pi_manual', 20000, 5500, false);
        self::assertSame(15000, $preview['allocated_cents']);
        self::assertSame(5000, $preview['remaining_cents']);
        self::assertSame('preview', $preview['status']);
        $second = $service->$method(42, 7, 'pi_manual', 20000, 5500, true);
        self::assertSame('paid', $second['status']);
        self::assertSame(5000, $second['remaining_cents']);
        self::assertCount($legacy ? 1 : 2, $transfers->calls);
        $last = $transfers->calls[count($transfers->calls) - 1];
        self::assertSame('ch_manual', $last[0]['source_transaction']);
        self::assertSame('acct_seller_7', $last[0]['destination']);
        self::assertSame(5500, $last[0]['amount']);
        self::assertSame($prefix . hash('sha256', 'pi_manual:7'), $last[1]['idempotency_key']);
        self::assertSame($first['transfer_id'], $service->$method(42, 4, 'pi_manual', 20000, 9500, true)['transfer_id']);
        self::assertSame($second['transfer_id'], $service->$method(42, 7, 'pi_manual', 20000, 5500, true)['transfer_id']);
        self::assertCount($legacy ? 1 : 2, $transfers->calls);
        self::assertSame(2, $db->table('stripe_connect_transfers')->where('stripe_payment_intent_id', 'pi_manual')->count());
        try {
            $service->$method(42, 4, 'pi_manual', 20000, 9600, true);
            self::fail('An existing seller allocation must remain immutable.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('dati diversi', $exception->getMessage());
        }
        self::assertCount($legacy ? 1 : 2, $transfers->calls);
    }

    public static function manualPaymentFlows(): array
    {
        return ['initial' => [true, false], 'legacy initial' => [true, true],
            'supplement' => [false, false], 'legacy supplement' => [false, true]];
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_manual_supplement_keeps_the_group_already_assigned_to_its_charge(): void
    {
        [$service, $db, $transfers, $intents] = $this->manualTransferFixture(false);
        $intents->transferGroup = 'supplement_charge_group';

        $first = $service->manualSupplementTransfer(42, 4, 'pi_manual', 20000, 9500, true);
        $second = $service->manualSupplementTransfer(42, 7, 'pi_manual', 20000, 5500, true);

        self::assertSame('supplement_charge_group', $first['transfer_group']);
        self::assertSame('supplement_charge_group', $second['transfer_group']);
        self::assertCount(2, $transfers->calls);
        foreach ($transfers->calls as [$params]) {
            self::assertSame('supplement_charge_group', $params['transfer_group']);
            self::assertSame('ch_manual', $params['source_transaction']);
        }
        self::assertSame(['dz_cart_11'], $db->table('stripe_connect_transfers')
            ->where('stripe_payment_intent_id', '!=', 'pi_manual')->distinct()->pluck('transfer_group')->all());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_ungrouped_supplement_reuses_the_group_reserved_by_a_competing_seller(): void
    {
        [$service, $db, $transfers, $intents] = $this->manualTransferFixture(false);
        $db->table('stripe_connect_transfers')->where('manufacturer_id', 7)->update(['transfer_group' => 'dz_cart_12']);
        $intents->beforeRetrieve = static function () use ($service): void {
            $service->manualSupplementTransfer(42, 7, 'pi_manual', 20000, 5500, true);
        };

        $result = $service->manualSupplementTransfer(42, 4, 'pi_manual', 20000, 9500, true);

        self::assertSame('dz_cart_12', $result['transfer_group']);
        self::assertCount(2, $transfers->calls);
        self::assertSame(['dz_cart_12', 'dz_cart_12'], array_map(static fn (array $call): string => $call[0]['transfer_group'], $transfers->calls));
        self::assertSame(['dz_cart_12'], $db->table('stripe_connect_transfers')
            ->where('stripe_payment_intent_id', 'pi_manual')->distinct()->pluck('transfer_group')->all());
    }

    /**
     * @dataProvider manualPaymentKinds
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_manual_seller_allocations_cannot_exceed_payment_or_switch_order_or_flow(bool $initial): void
    {
        [$service, $db, $transfers] = $this->manualTransferFixture($initial);
        $method = $initial ? 'manualInitialTransfer' : 'manualSupplementTransfer';
        $service->$method(42, 4, 'pi_manual', 20000, 9500, true);
        foreach ([false, true] as $execute) {
            try {
                $service->$method(42, 7, 'pi_manual', 20000, 11000, $execute);
                self::fail('Combined seller allocations must not exceed the payment.');
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString('supera il totale', $exception->getMessage());
            }
        }
        try {
            $service->$method(43, 7, 'pi_manual', 20000, 5500, true);
            self::fail('One payment cannot be associated with another order.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('ordine', $exception->getMessage());
        }
        $otherMethod = $initial ? 'manualSupplementTransfer' : 'manualInitialTransfer';
        try {
            $service->$otherMethod(42, 7, 'pi_manual', 20000, 5500, true);
            self::fail('Manual payment flows cannot be mixed.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('altro flusso', $exception->getMessage());
        }
        self::assertCount(1, $transfers->calls);
        $result = $service->$method(42, 7, 'pi_manual', 20000, 10500, true);
        self::assertSame(0, $result['remaining_cents']);
        self::assertSame(20000, $result['allocated_cents']);
        self::assertCount(2, $transfers->calls);
    }

    public static function manualPaymentKinds(): array
    {
        return ['initial' => [true], 'supplement' => [false]];
    }

    /**
     * @dataProvider manualPaymentKinds
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_ambiguous_manual_transfer_reserves_its_original_share_and_is_not_repeated(bool $initial): void
    {
        [$service, $db, $transfers] = $this->manualTransferFixture($initial);
        $method = $initial ? 'manualInitialTransfer' : 'manualSupplementTransfer';
        $transfers->fail = true;
        try {
            $service->$method(42, 4, 'pi_manual', 20000, 9500, true);
            self::fail('A Stripe timeout must be surfaced.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Timeout contacting Stripe', $exception->getMessage());
        }
        self::assertSame('manual_review', $db->table('stripe_connect_transfers')->where('stripe_payment_intent_id', 'pi_manual')->value('status'));
        $transfers->fail = false;
        try {
            $service->$method(42, 4, 'pi_manual', 20000, 9500, true);
            self::fail('An ambiguous allocation must not be sent again.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('manual_review', $exception->getMessage());
        }
        // A reversal/reduction of amount must not silently release its original reservation.
        $db->table('stripe_connect_transfers')->where('stripe_payment_intent_id', 'pi_manual')->update(['amount' => 4000]);
        try {
            $service->$method(42, 7, 'pi_manual', 20000, 11000, true);
            self::fail('Ambiguous original amounts still count toward the payment limit.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('supera il totale', $exception->getMessage());
        }
        self::assertCount(1, $transfers->calls);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_manual_capacity_is_rechecked_when_another_seller_claims_during_stripe_lookup(): void
    {
        [$service, $db, $transfers, $intents] = $this->manualTransferFixture(true);
        $service->manualInitialTransfer(42, 4, 'pi_manual', 20000, 9500, true);
        $intents->beforeRetrieve = static function () use ($service): void {
            $service->manualInitialTransfer(42, 9, 'pi_manual', 20000, 10500, true);
        };
        try {
            $service->manualInitialTransfer(42, 7, 'pi_manual', 20000, 5500, true);
            self::fail('Execution must recheck reservations made after its initial read.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('supera il totale', $exception->getMessage());
        }
        self::assertCount(2, $transfers->calls);
        self::assertSame(20000, (int) $db->table('stripe_connect_transfers')->where('stripe_payment_intent_id', 'pi_manual')->sum('original_amount'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_first_manual_claim_is_reused_if_another_seller_registers_first(): void
    {
        [$service, $db, $transfers, $intents] = $this->manualTransferFixture(true);
        $intents->beforeRetrieve = static function () use ($service): void {
            $service->manualInitialTransfer(42, 7, 'pi_manual', 20000, 5500, true);
        };
        $result = $service->manualInitialTransfer(42, 4, 'pi_manual', 20000, 9500, true);
        self::assertSame('paid', $result['status']);
        self::assertSame(5000, $result['remaining_cents']);
        self::assertCount(2, $transfers->calls);
        self::assertSame('connect:manual-initial:' . hash('sha256', 'pi_manual'), $transfers->calls[0][1]['idempotency_key']);
        self::assertSame('connect:manual-initial:' . hash('sha256', 'pi_manual:4'), $transfers->calls[1][1]['idempotency_key']);
        self::assertSame(2, $db->table('stripe_connect_transfers')->where('stripe_payment_intent_id', 'pi_manual')->count());
    }

    /**
     * @dataProvider manualPaymentKinds
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_manual_split_still_rejects_an_automatic_checkout_allocation(bool $initial): void
    {
        [$service, $db, $transfers] = $this->manualTransferFixture($initial);
        $this->paidTransfer($db, 42, 12, 1000, 'tr_checkout');
        $db->table('stripe_connect_transfers')->where('manufacturer_id', 12)->update([
            'stripe_payment_intent_id' => 'pi_manual',
            'idempotency_key' => 'connect:transfer:' . hash('sha256', 'pi_manual:12'),
        ]);
        $method = $initial ? 'manualInitialTransfer' : 'manualSupplementTransfer';
        try {
            $service->$method(42, 4, 'pi_manual', 20000, 9500, true);
            self::fail('An automatic allocation must not be mixed with manual seller shares.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('altro flusso', $exception->getMessage());
        }
        self::assertCount(0, $transfers->calls);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_manual_initial_requires_explicit_shares_for_a_multi_seller_order(): void
    {
        [$service, $db, $transfers] = $this->manualTransferFixture(true);
        $db->table('product')->insert([['id_product' => 1, 'id_manufacturer' => 4], ['id_product' => 2, 'id_manufacturer' => 7]]);
        $db->table('order_detail')->insert([['id_order' => 42, 'product_id' => 1, 'total_price_tax_incl' => 100],
            ['id_order' => 42, 'product_id' => 2, 'total_price_tax_incl' => 100]]);
        try {
            $service->manualInitialTransfer(42, 4, 'pi_manual', 20000, null, false);
            self::fail('The automatic calculation must not allocate the whole order to one seller.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('--seller-cents', $exception->getMessage());
        }
        self::assertCount(0, $transfers->calls);
    }

    private function manualTransferFixture(bool $initial): array
    {
        $_ENV['STRIPE_PAYMENT_FLOW'] = 'connect';
        $_ENV['STRIPE_CONNECT_ENABLED'] = 'true';
        $db = new Manager(new \Illuminate\Container\Container());
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->setAsGlobal();
        $db->bootEloquent();
        $this->createTransferTables($db);
        $db->table('orders')->insert([['id_order' => 42, 'total_shipping_tax_incl' => 0], ['id_order' => 43, 'total_shipping_tax_incl' => 0]]);
        foreach ([4, 7, 9] as $sellerId) {
            $db->table('stripe_connect_accounts')->insert([
                'manufacturer_id' => $sellerId, 'stripe_account_id' => 'acct_seller_' . $sellerId, 'account_type' => 'express',
                'country' => 'IT', 'details_submitted' => true, 'charges_enabled' => true, 'payouts_enabled' => true,
                'transfers_enabled' => true, 'created_at' => '2026-12-04 09:00:00', 'updated_at' => '2026-12-04 09:00:00',
            ]);
            if (!$initial) $this->paidTransfer($db, 42, $sellerId, 1000, 'tr_original_' . $sellerId);
        }
        $intents = new class {
            public ?\Closure $beforeRetrieve = null;
            public ?string $transferGroup = null;
            public function retrieve(string $id, array $params): \Stripe\PaymentIntent
            {
                $callback = $this->beforeRetrieve;
                $this->beforeRetrieve = null;
                if ($callback !== null) $callback();
                return \Stripe\PaymentIntent::constructFrom(['id' => $id, 'status' => 'succeeded', 'currency' => 'eur',
                    'amount_received' => 20000, 'latest_charge' => ['id' => 'ch_manual', 'object' => 'charge',
                        'status' => 'succeeded', 'amount_captured' => 20000, 'amount_refunded' => 0,
                        'transfer_data' => null, 'transfer_group' => $this->transferGroup]]);
            }
        };
        $accounts = new class {
            public function retrieve(string $id, array $params): \Stripe\Account
            {
                return \Stripe\Account::constructFrom(['id' => $id, 'type' => 'express', 'country' => 'IT',
                    'details_submitted' => true, 'charges_enabled' => true, 'payouts_enabled' => true,
                    'capabilities' => ['transfers' => 'active'], 'requirements' => ['currently_due' => []]]);
            }
        };
        $transfers = new class {
            public array $calls = [];
            public bool $fail = false;
            public function create(array $params, array $options): \Stripe\Transfer
            {
                $this->calls[] = [$params, $options];
                if ($this->fail) throw new \RuntimeException('Timeout contacting Stripe');
                return \Stripe\Transfer::constructFrom(['id' => 'tr_manual_' . count($this->calls)]);
            }
            public function retrieve(string $id, array $params): \Stripe\Transfer
            {
                return \Stripe\Transfer::constructFrom(['id' => $id]);
            }
        };
        $stripe = new class($intents, $transfers, $accounts) extends \Stripe\StripeClient {
            public function __construct(private object $intents, private object $transfers, private object $accounts) { parent::__construct('sk_test_123'); }
            public function getService($name) {
                return match ($name) { 'paymentIntents' => $this->intents, 'transfers' => $this->transfers, 'accounts' => $this->accounts, default => parent::getService($name) };
            }
        };
        return [new StripeConnectService($db, null, $stripe), $db, $transfers, $intents];
    }

    private function createTransferTables(Manager $db): void
    {
        foreach (['orders', 'order_detail', 'product', 'manufacturer_details', 'stripe_connect_transfer_jobs', 'stripe_connect_transfer_reversals', 'stripe_connect_transfers', 'stripe_connect_accounts'] as $table) {
            $db->schema()->dropIfExists($table);
        }
        $db->schema()->create('stripe_connect_accounts', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('manufacturer_id')->unique();
            $table->string('stripe_account_id')->unique();
            $table->string('account_type');
            $table->string('country', 2);
            $table->boolean('details_submitted');
            $table->boolean('charges_enabled');
            $table->boolean('payouts_enabled');
            $table->boolean('transfers_enabled');
            $table->text('requirements_due')->nullable();
            $table->dateTime('last_synced_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });
        $db->schema()->create('stripe_connect_transfers', function ($table): void {
            $table->increments('id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedInteger('manufacturer_id');
            $table->string('stripe_account_id')->nullable();
            $table->string('stripe_payment_intent_id');
            $table->string('stripe_charge_id')->nullable();
            $table->string('stripe_transfer_id')->nullable();
            $table->string('transfer_group');
            $table->string('idempotency_key')->unique();
            $table->unsignedInteger('amount');
            $table->unsignedInteger('original_amount');
            $table->string('currency', 3);
            $table->string('status');
            $table->string('failure_code')->nullable();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->dateTime('last_attempted_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });
        $db->schema()->create('stripe_connect_transfer_reversals', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('stripe_connect_transfer_id');
            $table->string('kind');
            $table->string('provider_case_id');
            $table->string('stripe_transfer_reversal_id')->nullable();
            $table->unsignedInteger('source_amount');
            $table->unsignedInteger('amount');
            $table->string('currency', 3);
            $table->string('status');
            $table->string('failure_code')->nullable();
            $table->string('idempotency_key')->unique();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->unique(['stripe_connect_transfer_id', 'kind', 'provider_case_id']);
        });
        $db->schema()->create('stripe_connect_transfer_jobs', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('cart_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('stripe_payment_intent_id')->unique();
            $table->string('transfer_group');
            $table->dateTime('occurred_at');
            $table->text('allocation_snapshot')->nullable();
            $table->string('status');
            $table->unsignedInteger('attempt_count');
            $table->string('last_error')->nullable();
            $table->dateTime('next_attempt_at');
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });
        $db->schema()->create('manufacturer_details', function ($table): void {
            $table->unsignedInteger('id_manufacturer')->primary();
            $table->string('commission');
        });
        $db->schema()->create('product', function ($table): void {
            $table->unsignedInteger('id_product')->primary();
            $table->unsignedInteger('id_manufacturer');
        });
        $db->schema()->create('order_detail', function ($table): void {
            $table->unsignedBigInteger('id_order');
            $table->unsignedInteger('product_id');
            $table->decimal('total_price_tax_incl', 20, 6);
        });
        $db->schema()->create('orders', function ($table): void {
            $table->unsignedBigInteger('id_order')->primary();
            $table->unsignedInteger('id_cart')->nullable();
            $table->decimal('total_shipping_tax_incl', 20, 6);
        });
    }

    private function restoreEnvironment(string $key, mixed $value): void
    {
        if ($value === null) {
            unset($_ENV[$key]);
            return;
        }
        $_ENV[$key] = $value;
    }

    private function paidTransfer(Manager $db, int $orderId, int $sellerId, int $amount, string $stripeTransferId): void
    {
        $this->transfer($db, $orderId, $sellerId, $amount, 'paid', $stripeTransferId);
    }

    private function pendingTransfer(Manager $db, int $orderId, int $sellerId, int $amount): void
    {
        $this->transfer($db, $orderId, $sellerId, $amount, 'pending', null);
    }

    private function transfer(Manager $db, int $orderId, int $sellerId, int $amount, string $status, ?string $stripeTransferId): void
    {
        $db->table('stripe_connect_transfers')->insert([
            'order_id' => $orderId,
            'manufacturer_id' => $sellerId,
            'stripe_account_id' => 'acct_seller_' . $sellerId,
            'stripe_payment_intent_id' => 'pi_recovery_11',
            'stripe_charge_id' => 'ch_recovery_11',
            'stripe_transfer_id' => $stripeTransferId,
            'transfer_group' => 'dz_cart_11',
            'idempotency_key' => 'transfer-' . $sellerId,
            'amount' => $amount,
            'original_amount' => $amount,
            'currency' => 'EUR',
            'status' => $status,
            'failure_code' => null,
            'created_at' => '2026-10-22 09:00:00',
            'updated_at' => '2026-10-22 09:00:00',
        ]);
    }

    private function recoveryStripeClient(object $transfers): \Stripe\StripeClient
    {
        $paymentIntents = new class {
            public function retrieve(string $id, array $params): \Stripe\PaymentIntent
            {
                return \Stripe\PaymentIntent::constructFrom([
                    'id' => $id,
                    'currency' => 'eur',
                    'amount_received' => 10000,
                ]);
            }
        };

        return new class($paymentIntents, $transfers) extends \Stripe\StripeClient {
            public function __construct(private object $paymentIntents, private object $transfers)
            {
                parent::__construct('sk_test_123');
            }

            public function getService($name)
            {
                return match ($name) {
                    'paymentIntents' => $this->paymentIntents,
                    'transfers' => $this->transfers,
                    default => parent::getService($name),
                };
            }
        };
    }

    private function reversalKey(string $kind, string $caseId, int $transferId): string
    {
        return 'connect:' . $kind . '-reversal:' . hash('sha256', $caseId . ':' . $transferId);
    }
}
