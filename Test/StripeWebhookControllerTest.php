<?php
declare(strict_types=1);

use PS\Webservice\Http\Controller\StripeWebhookController;
use PS\Webservice\Repositories\OrderRepository;
use PS\Webservice\Service\MailerInterface;
use PS\Webservice\Service\MailjetService;
use PS\Webservice\Service\Payments\PaymentGatewayInterface;
use PS\Webservice\Service\Payments\CheckoutSnapshotService;
use PS\Webservice\Service\PS\Order;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;

final class StripeWebhookControllerTest extends TestCase
{
    private \Psr\Log\LoggerInterface $logger;

    protected function setUp(): void
    {
        parent::setUp();
        unset($_ENV['STRIPE_CONNECT_WEBHOOK_SECRET']);

        $cache = $this->getMockBuilder(\Illuminate\Cache\Repository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['has', 'get', 'put', 'forget', 'forever', 'tags'])
            ->getMock();

        $taggedCache = $this->getMockBuilder(\Illuminate\Cache\TaggedCache::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['has', 'get', 'tags'])
            ->getMock();

        $cache->method('tags')
            ->with($this->anything())
            ->willReturn($taggedCache);

        $taggedCache->method('tags')
            ->with($this->anything())
            ->willReturn($taggedCache);

        $this->logger = $this->createMock(\Psr\Log\LoggerInterface::class);

        \Illuminate\Support\Facades\Facade::setFacadeApplication([
            'cache' => $cache,
            'log' => $this->logger,
            'queue-service' => $this->createMock(\PS\Webservice\Service\RedisQueue::class)  
        ]);
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('log');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('cache');

        $this->cache = $cache;
        $this->taggedCache = $taggedCache;
    }

    private function seedCountryData(): void
    {
        $schema = \Illuminate\Database\Capsule\Manager::schema();
        if (!$schema->hasTable('country')) {
            $schema->create('country', function ($table): void {
                $table->integer('id_country')->primary();
                $table->string('iso_code');
            });
        }
        \Illuminate\Database\Capsule\Manager::table('country')->updateOrInsert(['id_country' => 42], ['iso_code' => 'IT']);
    }

    private function buildRequest(string $body, string $sigHeader = ''): ServerRequestInterface
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('__toString')->willReturn($body);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getBody')->willReturn($stream);
        $request->method('getHeaderLine')
            ->with('Stripe-Signature')
            ->willReturn($sigHeader);

        return $request;
    }

    private function buildController(?Order $orderService = null): StripeWebhookController
    {
        return new StripeWebhookController(
            $orderService ?? $this->createMock(Order::class),
            $this->createMock(MailjetService::class),
            $this->createMock(PaymentGatewayInterface::class),
            $this->createMock(MailerInterface::class),
            $this->createMock(OrderRepository::class)
        );
    }

    /** Build a controller with a stubbed Stripe event so constructEvent is bypassed. */
    private function buildControllerWithEvent(
        \Stripe\Event $event,
        ?Order $orderService = null,
        ?\Throwable $ledgerFailure = null,
    ): StripeWebhookController
    {
        $service = $orderService ?? $this->createMock(Order::class);
        $mailjet = $this->createMock(MailjetService::class);
        $stripe = $this->createMock(PaymentGatewayInterface::class);
        $mailer = $this->createMock(MailerInterface::class);
        $orderRepo = $this->createMock(OrderRepository::class);

        return new class($service, $mailjet, $stripe, $mailer, $orderRepo, $event, $ledgerFailure) extends StripeWebhookController {
            private \Stripe\Event $stubbedEvent;
            private ?\Throwable $ledgerFailure;
            /** @var array<string, int> */
            private array $confirmedCheckoutSessions = [];

            public function __construct(
                Order $orderService,
                MailjetService $mailjetService,
                PaymentGatewayInterface $stripeService,
                MailerInterface $mailer,
                OrderRepository $orderRepository,
                \Stripe\Event $event,
                ?\Throwable $ledgerFailure,
            ) {
                parent::__construct($orderService, $mailjetService, $stripeService, $mailer, $orderRepository);
                $this->stubbedEvent = $event;
                $this->ledgerFailure = $ledgerFailure;
            }

            protected function getFromCache(string $key): mixed
            {
                return ['orderSession' => [
                    'id_customer' => 7,
                    'id_guest' => null,
                    'customer' => [
                        'email' => 'john.doe@example.com',
                        'firstname' => 'Mario',
                        'lastname' => 'Rossi',
                        'phone' => '3319843630',
                        'delivery_address' => ['address1' => 'Via Roma 1', 'city' => 'Roma', 'postcode' => '00100'],
                    ],
                ]];
            }

            protected function constructStripeEvent(string $payload, string $sigHeader, string $secret): \Stripe\Event
            {
                return $this->stubbedEvent;
            }

            protected function isBankTransferCheckoutSession(\Stripe\StripeObject $session): bool
            {
                return ($session->toArray()['metadata']['test_bank_transfer'] ?? null) === 'true';
            }

            protected function sendBankTransferInstructions(\Stripe\StripeObject $session, int $cartId): void {}

            public function useEvent(\Stripe\Event $event): void
            {
                $this->stubbedEvent = $event;
            }

            protected function withCheckoutConfirmationLock(string $checkoutSessionId, callable $callback): mixed
            {
                return $callback();
            }

            protected function checkoutConfirmationIsRecorded(string $checkoutSessionId): bool
            {
                return array_key_exists($checkoutSessionId, $this->confirmedCheckoutSessions);
            }

            protected function recordCheckoutConfirmation(string $checkoutSessionId, int $cartId): void
            {
                $this->confirmedCheckoutSessions[$checkoutSessionId] = $cartId;
            }

            protected function recordFinancialWebhook(\Stripe\Event $event): void
            {
                if ($this->ledgerFailure !== null) {
                    throw $this->ledgerFailure;
                }
            }
        };
    }

    // ---------------------------------------------------------------------------
    // handleWebhook error paths
    // ---------------------------------------------------------------------------

    public function test_returns_500_when_webhook_secret_not_configured(): void
    {
        unset($_ENV['STRIPE_WEBHOOK_SECRET']);

        $controller = $this->buildController();
        $request = $this->buildRequest('{}', 'some-sig');

        $result = $controller->handleWebhook($request, $this->createMock(ResponseInterface::class), []);

        $this->assertSame(500, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertArrayHasKey('error', $body['data']);
    }

    public function test_returns_400_on_invalid_relative_signature(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test123';

        $controller = $this->buildController();
        $request = $this->buildRequest('{}', 'invalid-signature');

        $result = $controller->handleWebhook($request, $this->createMock(ResponseInterface::class), []);

        $this->assertSame(400, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertArrayHasKey('error', $body['data']);
    }

    public function test_platform_and_connect_signing_secrets_are_both_verified(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_platform';
        $_ENV['STRIPE_CONNECT_WEBHOOK_SECRET'] = 'whsec_connect';
        $controller = $this->buildController();
        $payload = json_encode(['id' => 'evt_test', 'type' => 'unhandled.event', 'account' => 'acct_test', 'data' => ['object' => []]], JSON_THROW_ON_ERROR);
        $timestamp = time();
        foreach (['whsec_platform', 'whsec_connect'] as $secret) {
            $signature = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
            self::assertSame(200, $controller->handleWebhook($this->buildRequest($payload, $signature), $this->createMock(ResponseInterface::class), [])->getStatusCode());
        }
        $signature = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, 'whsec_wrong');
        self::assertSame(400, $controller->handleWebhook($this->buildRequest($payload, $signature), $this->createMock(ResponseInterface::class), [])->getStatusCode());
        $stale = $timestamp - 301;
        $signature = 't=' . $stale . ',v1=' . hash_hmac('sha256', $stale . '.' . $payload, 'whsec_connect');
        self::assertSame(400, $controller->handleWebhook($this->buildRequest($payload, $signature), $this->createMock(ResponseInterface::class), [])->getStatusCode());
    }

    public function test_connect_secret_can_be_configured_independently(): void
    {
        unset($_ENV['STRIPE_WEBHOOK_SECRET']);
        $_ENV['STRIPE_CONNECT_WEBHOOK_SECRET'] = 'whsec_connect';
        $payload = json_encode(['id' => 'evt_test', 'type' => 'unhandled.event', 'data' => ['object' => []]], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, 'whsec_connect');
        self::assertSame(200, $this->buildController()->handleWebhook($this->buildRequest($payload, $signature), $this->createMock(ResponseInterface::class), [])->getStatusCode());
    }

    public function test_connected_account_payments_do_not_enter_platform_checkout_or_ledger(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test';
        foreach (['checkout.session.completed', 'payment_intent.succeeded', 'charge.updated', 'refund.created'] as $type) {
            $event = \Stripe\Event::constructFrom(['id' => 'evt_connect', 'type' => $type, 'account' => 'acct_test', 'data' => ['object' => []]]);
            $controller = $this->buildControllerWithEvent($event, null, new RuntimeException('The platform ledger must not be called.'));
            self::assertSame(200, $controller->handleWebhook($this->buildRequest('{}', 'sig'), $this->createMock(ResponseInterface::class), [])->getStatusCode());
        }
    }

    public function test_connected_payout_still_reaches_the_financial_handler(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test';
        $event = \Stripe\Event::constructFrom(['id' => 'evt_payout', 'type' => 'payout.paid', 'account' => 'acct_test', 'data' => ['object' => []]]);
        $controller = $this->buildControllerWithEvent($event, null, new RuntimeException('Expected payout routing.'));
        self::assertSame(500, $controller->handleWebhook($this->buildRequest('{}', 'sig'), $this->createMock(ResponseInterface::class), [])->getStatusCode());
    }

    public function test_returns_400_on_invalid_payload(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test123';

        $controller = $this->buildController();
        // Empty payload with empty signature triggers UnexpectedValueException
        $request = $this->buildRequest('', '');

        $result = $controller->handleWebhook($request, $this->createMock(ResponseInterface::class), []);

        // Stripe throws UnexpectedValueException for empty/malformed payload
        $this->assertSame(400, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertArrayHasKey('error', $body['data']);
    }

    public function test_returns_200_for_unhandled_event_types(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test123';

        $event = \Stripe\Event::constructFrom(['id' => 'evt_1', 'type' => 'payment_intent.created', 'data' => ['object' => []]]);
        $controller = $this->buildControllerWithEvent($event);
        $request = $this->buildRequest('{}', 'sig');

        $result = $controller->handleWebhook($request, $this->createMock(ResponseInterface::class), []);

        $this->assertSame(200, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertTrue($body['data']['received']);
    }

    public function test_handle_checkout_session_expired_accepts_array_from_cache(): void
    {
        $orderService = $this->createMock(Order::class);
        $paymentService = $this->createMock(PaymentGatewayInterface::class);
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->never())->method('sendRecoveryCartExpired');

        $cachedSession = [
            'orderSession' => [
                'cart_id' => 456,
                'id_customer' => null,
                'id_guest' => 196,
                'id_carrier' => 15,
                'customer' => [
                    'email' => 'john.doe@example.com',
                    'firstname' => 'John',
                    'lastname' => 'Doe',
                    'phone' => '3319843630',
                    'newsletter' => false,
                    'delivery_address' => null,
                    'invoice_address' => null,
                ],
            ],
            'cart' => ['products' => []],
        ];

        $controller = new class($orderService, $this->createMock(MailjetService::class), $paymentService, $mailer, $cachedSession) extends StripeWebhookController {
            protected array $tags = [];
            private array $cachedSession;

            public function __construct(Order $orderService, MailjetService $mailjetService, PaymentGatewayInterface $stripeService, MailerInterface $mailer, array $cachedSession)
            {
                parent::__construct($orderService, $mailjetService, $stripeService, $mailer);
                $this->cachedSession = $cachedSession;
            }

            public function tags(array $tags): self
            {
                $this->tags = $tags;
                return $this;
            }

            protected function getFromCache(string $key): mixed
            {
                return $this->cachedSession;
            }

            protected function setToCache(mixed $key, mixed $value, ?int $ttl = null): void
            {
                // Intentionally no-op for the regression test.
            }
        };

        $session = \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_test_expired_array_cache',
            'metadata' => [
                'cart_id' => '456',
                'id_carrier' => '15',
                'id_guest' => '196',
                'recovery_attempt' => true,
                'customer_email' => 'john.doe@example.com',
            ],
        ]);

        $controller->handleCheckoutSessionExpired($session);
        $this->addToAssertionCount(1);
    }

    public function test_handle_checkout_session_expired_returns_200_when_cache_is_missing(): void
    {
        $orderService = $this->createMock(Order::class);
        $paymentService = $this->createMock(PaymentGatewayInterface::class);
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->never())->method('sendRecoveryCartExpired');

        $controller = new class($orderService, $this->createMock(MailjetService::class), $paymentService, $mailer) extends StripeWebhookController {
            protected array $tags = [];

            public function tags(array $tags): self
            {
                $this->tags = $tags;
                return $this;
            }

            protected function getFromCache(string $key): mixed
            {
                return null;
            }
        };

        $session = \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_test_expired_missing_cache',
            'metadata' => [
                'cart_id' => '456',
                'id_carrier' => '15',
                'id_guest' => '196',
                'recovery_attempt' => false,
                'customer_email' => 'john.doe@example.com',
            ],
        ]);

        $controller->handleCheckoutSessionExpired($session);
        $this->addToAssertionCount(1);
    }

    // ---------------------------------------------------------------------------
    // handleCheckoutSessionCompleted – happy path
    // ---------------------------------------------------------------------------

    public function test_confirms_order_on_checkout_session_completed(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test123';
        putenv('MAILJET_CLIENTI_LIST_ID');
        unset($_ENV['MAILJET_CLIENTI_LIST_ID'], $_SERVER['MAILJET_CLIENTI_LIST_ID']);

        $orderService = $this->createMock(Order::class);
        $orderService->expects($this->once())->method('confirmSessionOrder');

        $session = \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_test_1',
            'amount_total' => 5000,
            'currency' => 'eur',
            'payment_status' => 'paid',
            'metadata' => [
                'cart_id' => '42',
                'id_customer' => '7',
                'id_carrier' => '3',
                'customer_email' => 'john.doe@example.com',
                'customer' => json_encode(['email' => 'john.doe@example.com', 'firstname' => 'Mario', 'lastname' => 'Rossi']),
            ],
        ]);

        $event = \Stripe\Event::constructFrom([
            'id' => 'evt_1',
            'type' => 'checkout.session.completed',
            'data' => ['object' => $session->toArray()],
        ]);

        $controller = $this->buildControllerWithEvent($event, $orderService);
        $request = $this->buildRequest('{}', 'sig');

        $result = $controller->handleWebhook($request, $this->createMock(ResponseInterface::class), []);

        $this->assertSame(200, $result->getStatusCode());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('snapshotCarrierCases')]
    public function test_checkout_snapshot_drives_confirmation_when_stripe_metadata_is_stale(int $carrierId, bool $virtual): void
    {
        $previousAppKey = getenv('APP_KEY');
        putenv('APP_KEY=webhook-snapshot-test-key');
        $_ENV['APP_KEY'] = 'webhook-snapshot-test-key';
        try {
            $db = new \Illuminate\Database\Capsule\Manager();
            $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
            $db->bootEloquent();
            $db->setAsGlobal();
            $this->seedCountryData();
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
                $table->dateTime('created_at');
                $table->dateTime('updated_at');
            });
            $db->table('manufacturer_details')->insert(['id_manufacturer' => 7, 'commission' => '20.00']);

            $orderService = $this->createMock(Order::class);
            $checkout = \PS\Webservice\Domain\Object\OrderSession::create([
                'cart_id' => 42, 'id_customer' => 7, 'id_carrier' => $carrierId, 'is_virtual' => $virtual, 'payment_module' => 'webserviceapi',
                'customer' => \PS\Webservice\Domain\Entities\CustomerEntity::create([
                    'email' => 'buyer@example.test', 'firstname' => 'Buyer', 'lastname' => 'Snapshot',
                    'delivery_address' => ['address1' => 'Via Roma 1', 'city' => 'Roma', 'postcode' => '00100', 'country' => 'IT'],
                ], $orderService),
            ], $orderService);
            $checkout->addCartLineItem(['id_product' => 10, 'id_manufacturer' => 7, 'name' => 'Collare', 'price_wt' => '50.00', 'quantity' => 1]);
            $snapshotService = new CheckoutSnapshotService($db);
            $snapshot = $snapshotService->create($checkout, [
                'currency_iso' => 'EUR', 'is_virtual' => $virtual,
                'products' => [['id_product' => 10, 'id_manufacturer' => 7, 'name' => 'Collare', 'price_wt' => '50.00', 'quantity' => 1]],
                'totals' => ['shipping_tax_incl' => '0.00'],
            ]);

            $orderService->expects($this->once())->method('confirmSessionOrder')->with(
                42, 7, null, $carrierId, null, 'buyer@example.test', 'Buyer', 'Snapshot',
                $this->isType('object'), 50.0, 'Online payment', $snapshot['id'],
            );
            $controller = new class(
                $orderService,
                $this->createMock(MailjetService::class),
                $this->createMock(PaymentGatewayInterface::class),
                $this->createMock(MailerInterface::class),
                null,
                null,
                null,
                null,
                null,
                $snapshotService,
            ) extends StripeWebhookController {
                protected function withCheckoutConfirmationLock(string $checkoutSessionId, callable $callback): mixed
                {
                    return $callback();
                }
            };
            $controller->handleCheckoutSessionCompleted(\Stripe\Checkout\Session::constructFrom([
                'id' => 'cs_snapshot_confirmation', 'amount_total' => 5000, 'currency' => 'eur', 'payment_status' => 'paid',
                // These metadata values are deliberately wrong. The session is
                // bound to the snapshot and confirmation must use the latter.
                'metadata' => [
                    'checkout_snapshot_id' => $snapshot['id'], 'cart_id' => '999', 'id_customer' => '99',
                    'id_carrier' => '99', 'coupon_code' => 'WRONG', 'payment_module' => 'wrong_module',
                ],
            ]));
        } finally {
            if ($previousAppKey === false) {
                putenv('APP_KEY');
                unset($_ENV['APP_KEY']);
            } else {
                putenv('APP_KEY=' . $previousAppKey);
                $_ENV['APP_KEY'] = $previousAppKey;
            }
        }
    }

    public static function snapshotCarrierCases(): array
    {
        return ['physical' => [3, false], 'virtual' => [0, true]];
    }

    public function test_logs_ledger_failure_without_retrying_a_confirmed_checkout(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test123';
        putenv('MAILJET_CLIENTI_LIST_ID');
        unset($_ENV['MAILJET_CLIENTI_LIST_ID'], $_SERVER['MAILJET_CLIENTI_LIST_ID']);

        $orderService = $this->createMock(Order::class);
        $orderService->expects($this->once())->method('confirmSessionOrder');

        $ledgerFailure = new \RuntimeException('Financial ledger migration is not available.');
        $this->logger
            ->expects($this->once())
            ->method('critical')
            ->with(
                'Stripe webhook: financial ledger recording failed after checkout confirmation.',
                $this->callback(static function (array $context) use ($ledgerFailure): bool {
                    return $context['event_type'] === 'checkout.session.completed'
                        && $context['event_id'] === 'evt_ledger_failure'
                        && $context['exception'] === $ledgerFailure;
                }),
            );

        $session = \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_ledger_failure',
            'amount_total' => 5000,
            'currency' => 'eur',
            'payment_status' => 'paid',
            'metadata' => [
                'cart_id' => '42',
                'id_customer' => '7',
                'id_carrier' => '3',
                'customer_email' => 'john.doe@example.com',
                'customer' => json_encode(['email' => 'john.doe@example.com', 'firstname' => 'Mario', 'lastname' => 'Rossi']),
            ],
        ]);

        $event = \Stripe\Event::constructFrom([
            'id' => 'evt_ledger_failure',
            'type' => 'checkout.session.completed',
            'data' => ['object' => $session->toArray()],
        ]);

        $controller = $this->buildControllerWithEvent($event, $orderService, $ledgerFailure);
        $result = $controller->handleWebhook(
            $this->buildRequest('{}', 'sig'),
            $this->createMock(ResponseInterface::class),
            [],
        );

        $this->assertSame(200, $result->getStatusCode());
    }

    public function test_completed_but_unpaid_checkout_does_not_confirm_an_order(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test123';

        $orderService = $this->createMock(Order::class);
        $orderService->expects($this->never())->method('confirmSessionOrder');
        $session = \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_unpaid_1',
            'amount_total' => 5000,
            'currency' => 'eur',
            'payment_status' => 'unpaid',
            'metadata' => [
                'cart_id' => '42',
                'id_customer' => '7',
                'id_carrier' => '3',
            ],
        ]);
        $event = \Stripe\Event::constructFrom([
            'id' => 'evt_unpaid_1',
            'type' => 'checkout.session.completed',
            'data' => ['object' => $session->toArray()],
        ]);

        $result = $this->buildControllerWithEvent($event, $orderService)->handleWebhook(
            $this->buildRequest('{}', 'sig'),
            $this->createMock(ResponseInterface::class),
            [],
        );

        self::assertSame(200, $result->getStatusCode());
    }

    public function test_async_payment_success_confirms_once_after_an_unpaid_completion(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test123';
        putenv('MAILJET_CLIENTI_LIST_ID');
        unset($_ENV['MAILJET_CLIENTI_LIST_ID'], $_SERVER['MAILJET_CLIENTI_LIST_ID']);

        $orderService = $this->createMock(Order::class);
        $orderService->expects($this->once())->method('confirmSessionOrder');
        $unpaidSession = \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_async_1',
            'amount_total' => 5000,
            'currency' => 'eur',
            'payment_status' => 'unpaid',
            'metadata' => [
                'cart_id' => '42',
                'id_customer' => '7',
                'id_carrier' => '3',
                'customer_email' => 'john.doe@example.com',
            ],
        ]);
        $paidSession = \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_async_1',
            'payment_intent' => 'pi_test123',
            'amount_total' => 5000,
            'currency' => 'eur',
            'payment_status' => 'paid',
            'metadata' => [
                'cart_id' => '42',
                'id_customer' => '7',
                'id_carrier' => '3',
                'customer_email' => 'john.doe@example.com',
            ],
        ]);
        $controller = $this->buildControllerWithEvent(\Stripe\Event::constructFrom([
            'id' => 'evt_async_completed_1',
            'type' => 'checkout.session.completed',
            'data' => ['object' => $unpaidSession->toArray()],
        ]), $orderService);

        $controller->handleWebhook($this->buildRequest('{}', 'sig'), $this->createMock(ResponseInterface::class), []);
        $controller->useEvent(\Stripe\Event::constructFrom([
            'id' => 'evt_async_success_1',
            'type' => 'checkout.session.async_payment_succeeded',
            'data' => ['object' => $paidSession->toArray()],
        ]));
        $result = $controller->handleWebhook($this->buildRequest('{}', 'sig'), $this->createMock(ResponseInterface::class), []);

        self::assertSame(200, $result->getStatusCode());
    }

    public function test_bank_transfer_creates_pending_order_and_settles_it_once_paid(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test123';
        $orderService = $this->createMock(Order::class);
        $orderService->expects($this->once())->method('confirmSessionOrder')->with(
            42, 7, null, 3, null, 'john.doe@example.com', 'Mario', 'Rossi',
            $this->isType('object'), 50.0, 'Bonifico bancario (Stripe)', null, true,
        );
        $orderService->expects($this->once())->method('settleStripeBankTransfer')->with(42, 'pi_test123');
        $session = [
            'id' => 'cs_bank_transfer', 'payment_intent' => 'pi_test123',
            'amount_total' => 5000, 'currency' => 'eur', 'payment_status' => 'unpaid',
            'metadata' => ['cart_id' => '42', 'id_customer' => '7', 'id_carrier' => '3', 'test_bank_transfer' => 'true'],
        ];
        $controller = $this->buildControllerWithEvent(\Stripe\Event::constructFrom([
            'id' => 'evt_bank_pending', 'type' => 'checkout.session.completed', 'data' => ['object' => $session],
        ]), $orderService);
        self::assertSame(200, $controller->handleWebhook($this->buildRequest('{}', 'sig'), $this->createMock(ResponseInterface::class), [])->getStatusCode());
        $session['payment_status'] = 'paid';
        $controller->useEvent(\Stripe\Event::constructFrom([
            'id' => 'evt_bank_paid', 'type' => 'checkout.session.async_payment_succeeded', 'data' => ['object' => $session],
        ]));
        self::assertSame(200, $controller->handleWebhook($this->buildRequest('{}', 'sig'), $this->createMock(ResponseInterface::class), [])->getStatusCode());
    }

    public function test_unpaid_checkout_uses_selected_payment_method_not_available_methods(): void
    {
        $controller = new class(
            $this->createMock(Order::class), $this->createMock(MailjetService::class),
            $this->createMock(PaymentGatewayInterface::class), $this->createMock(MailerInterface::class),
        ) extends StripeWebhookController {
            public array $intentData = [];
            public function isBank(\Stripe\StripeObject $session): bool { return $this->isBankTransferCheckoutSession($session); }
            protected function retrieveCheckoutPaymentIntent(string $intentId): \Stripe\PaymentIntent
            {
                return \Stripe\PaymentIntent::constructFrom($this->intentData);
            }
        };
        $session = \Stripe\Checkout\Session::constructFrom([
            'payment_intent' => 'pi_test123', 'payment_method_types' => ['card', 'customer_balance'],
        ]);
        $controller->intentData = ['payment_method' => ['type' => 'card']];
        self::assertFalse($controller->isBank($session));
        $controller->intentData = ['payment_method' => ['type' => 'customer_balance']];
        self::assertTrue($controller->isBank($session));
        $controller->intentData = ['next_action' => ['type' => 'display_bank_transfer_instructions']];
        self::assertTrue($controller->isBank($session));
    }

    public function test_bank_transfer_email_uses_details_from_stripe(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->once())->method('sendStripeBankTransferInstructions')->with(
            'buyer@example.test', 'Mario', [
                'amount' => '95,10 EUR', 'beneficiary' => 'Beneficiario Stripe',
                'iban' => 'IE00TEST123', 'bic' => 'TESTBIC', 'reference' => 'REF123',
            ],
        );
        $controller = new class(
            $this->createMock(Order::class), $this->createMock(MailjetService::class),
            $this->createMock(PaymentGatewayInterface::class), $mailer,
        ) extends StripeWebhookController {
            public function sendInstructions(\Stripe\StripeObject $session): void { $this->sendBankTransferInstructions($session, 42); }
            protected function withCheckoutConfirmationLock(string $id, callable $callback): mixed { return $callback(); }
            protected function retrieveCheckoutPaymentIntent(string $id): \Stripe\PaymentIntent
            {
                return \Stripe\PaymentIntent::constructFrom([
                    'status' => 'requires_action', 'next_action' => ['display_bank_transfer_instructions' => [
                        'amount_remaining' => 9510, 'currency' => 'eur', 'reference' => 'REF123',
                        'financial_addresses' => [['type' => 'iban', 'iban' => [
                            'iban' => 'IE00TEST123', 'bic' => 'TESTBIC', 'account_holder_name' => 'Beneficiario Stripe',
                        ]]],
                    ]],
                ]);
            }
            protected function getCheckoutCustomer(int $cartId, ?int $customerId, ?int $guestId, ?\Stripe\StripeObject $stripeSession = null): object
            {
                return (object) ['email' => 'buyer@example.test', 'firstname' => 'Mario'];
            }
        };
        $controller->sendInstructions(\Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_test', 'payment_intent' => 'pi_test', 'metadata' => ['id_customer' => '7'],
        ]));
    }

    public function test_instruction_email_retries_after_failure_and_skips_already_paid(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $attempts = 0;
        $mailer->expects($this->exactly(2))->method('sendStripeBankTransferInstructions')
            ->willReturnCallback(function () use (&$attempts): void {
                if (++$attempts === 1) {
                    throw new \RuntimeException('mail unavailable');
                }
            });
        $this->cache->expects($this->once())->method('put');
        $controller = new class(
            $this->createMock(Order::class), $this->createMock(MailjetService::class),
            $this->createMock(PaymentGatewayInterface::class), $mailer,
        ) extends StripeWebhookController {
            public bool $paid = false;
            public function sendInstructions(\Stripe\StripeObject $session): void { $this->sendBankTransferInstructions($session, 42); }
            protected function withCheckoutConfirmationLock(string $id, callable $callback): mixed { return $callback(); }
            protected function retrieveCheckoutPaymentIntent(string $id): \Stripe\PaymentIntent
            {
                return \Stripe\PaymentIntent::constructFrom([
                    'status' => $this->paid ? 'succeeded' : 'requires_action',
                    'next_action' => ['display_bank_transfer_instructions' => [
                        'amount_remaining' => 9510, 'currency' => 'eur',
                        'financial_addresses' => [['type' => 'iban', 'iban' => [
                            'iban' => 'IE00TEST123', 'account_holder_name' => 'Beneficiario Stripe',
                        ]]],
                    ]],
                ]);
            }
            protected function getCheckoutCustomer(int $cartId, ?int $customerId, ?int $guestId, ?\Stripe\StripeObject $stripeSession = null): object
            {
                return (object) ['email' => 'buyer@example.test', 'firstname' => 'Mario'];
            }
        };
        $session = \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_retry', 'payment_intent' => 'pi_test', 'metadata' => ['id_customer' => '7'],
        ]);
        try {
            $controller->sendInstructions($session);
            self::fail('The first mail attempt must fail.');
        } catch (\RuntimeException $e) {
            self::assertSame('mail unavailable', $e->getMessage());
        }
        $controller->sendInstructions($session);
        $controller->paid = true;
        $controller->sendInstructions($session);
    }

    public function test_replayed_paid_checkout_does_not_confirm_a_second_order(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test123';
        putenv('MAILJET_CLIENTI_LIST_ID');
        unset($_ENV['MAILJET_CLIENTI_LIST_ID'], $_SERVER['MAILJET_CLIENTI_LIST_ID']);

        $orderService = $this->createMock(Order::class);
        $orderService->expects($this->once())->method('confirmSessionOrder');
        $session = \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_replayed_1',
            'amount_total' => 5000,
            'currency' => 'eur',
            'payment_status' => 'paid',
            'metadata' => [
                'cart_id' => '42',
                'id_customer' => '7',
                'id_carrier' => '3',
                'customer_email' => 'john.doe@example.com',
            ],
        ]);
        $event = \Stripe\Event::constructFrom([
            'id' => 'evt_replayed_1',
            'type' => 'checkout.session.completed',
            'data' => ['object' => $session->toArray()],
        ]);
        $controller = $this->buildControllerWithEvent($event, $orderService);

        $controller->handleWebhook($this->buildRequest('{}', 'sig'), $this->createMock(ResponseInterface::class), []);
        $result = $controller->handleWebhook($this->buildRequest('{}', 'sig'), $this->createMock(ResponseInterface::class), []);

        self::assertSame(200, $result->getStatusCode());
    }

    // ---------------------------------------------------------------------------
    // handleCheckoutSessionCompleted – validation failures
    // ---------------------------------------------------------------------------

    public function test_returns_200_when_cart_id_missing_from_metadata(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test123';

        $orderService = $this->createMock(Order::class);
        $orderService->expects($this->never())->method('confirmSessionOrder');

        $session = \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_test_2',
            'amount_total' => 5000,
            'metadata' => [
                'customer_email' => 'john.doe@example.com',
                'customer' => json_encode(['email' => 'john.doe@example.com', 'firstname' => 'X', 'lastname' => 'Y']),
            ],
            'customer_details' => ['email' => 'john.doe@example.com', 'name' => 'X', ],
        ]);

        $event = \Stripe\Event::constructFrom([
            'id' => 'evt_2',
            'type' => 'checkout.session.completed',
            'data' => ['object' => $session->toArray()],
        ]);

        $controller = $this->buildControllerWithEvent($event, $orderService);
        $request = $this->buildRequest('{}', 'sig');

        // Missing cart_id – handler returns early; overall response is 200 (no retry needed)
        $result = $controller->handleWebhook($request, $this->createMock(ResponseInterface::class), []);

        $this->assertSame(200, $result->getStatusCode());
    }

    public function test_checkout_without_carrier_metadata_is_rejected(): void
    {
        $orderService = $this->createMock(Order::class);
        $orderService->expects($this->never())->method('confirmSessionOrder');
        $controller = $this->controllerWithCheckoutCache($orderService, null);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing id_carrier in Stripe session metadata');
        $controller->handleCheckoutSessionCompleted(\Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_test_missing_carrier',
            'amount_total' => 5000,
            'currency' => 'eur',
            'payment_status' => 'paid',
            'metadata' => ['cart_id' => '42'],
        ]));
    }

    public function test_returns_500_when_amount_total_is_zero(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test123';

        $orderService = $this->createMock(Order::class);
        $orderService->expects($this->never())->method('confirmSessionOrder');

        $session = \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_test_4',
            'amount_total' => 0,
            'currency' => 'eur',
            'payment_status' => 'paid',
            'metadata' => [
                'cart_id' => '42',
                'id_carrier' => '3',
                'customer_email' => 'john.doe@example.com',
                'customer' => json_encode(['email' => 'john.doe@example.com', 'firstname' => 'X', 'lastname' => 'Y']),
            ],
        ]);

        $event = \Stripe\Event::constructFrom([
            'id' => 'evt_4',
            'type' => 'checkout.session.completed',
            'data' => ['object' => $session->toArray()],
        ]);

        $controller = $this->buildControllerWithEvent($event, $orderService);
        $request = $this->buildRequest('{}', 'sig');

        $result = $controller->handleWebhook($request, $this->createMock(ResponseInterface::class), []);

        $this->assertSame(500, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertArrayHasKey('error', $body['data']);
    }

    public function test_returns_500_when_currency_is_not_eur(): void
    {
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test123';

        $orderService = $this->createMock(Order::class);
        $orderService->expects($this->never())->method('confirmSessionOrder');

        $session = \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_test_5',
            'amount_total' => 5000,
            'currency' => 'jpy',
            'payment_status' => 'paid',
            'metadata' => [
                'cart_id' => '42',
                'id_carrier' => '3',
                'customer' => json_encode(['email' => 'john.doe@example.com', 'firstname' => 'X', 'lastname' => 'Y']),
            ],
        ]);

        $event = \Stripe\Event::constructFrom([
            'id' => 'evt_5',
            'type' => 'checkout.session.completed',
            'data' => ['object' => $session->toArray()],
        ]);

        $controller = $this->buildControllerWithEvent($event, $orderService);
        $request = $this->buildRequest('{}', 'sig');

        $result = $controller->handleWebhook($request, $this->createMock(ResponseInterface::class), []);

        $this->assertSame(500, $result->getStatusCode());
        $body = json_decode((string) $result->getBody(), true);
        $this->assertArrayHasKey('error', $body['data']);
    }

    public function test_guest_checkout_confirms_without_a_registered_customer(): void
    {
        $customer = [
            'email' => 'guest@example.com', 'firstname' => 'Stefano', 'lastname' => 'Galmarini',
            'phone' => '3312345678', 'newsletter' => false,
            'delivery_address' => ['address1' => 'Via Consegna 1', 'city' => 'Arcisate', 'postcode' => '21051', 'country' => 'IT'],
        ];
        $orderService = $this->createMock(Order::class);
        $orderService->expects($this->once())->method('confirmSessionOrder')->with(
            621, null, 359, 15, null, 'guest@example.com', 'Stefano', 'Galmarini',
            $this->callback(function ($details) use ($customer): bool {
                return $details->delivery_address['address1'] === $customer['delivery_address']['address1']
                    && $details->delivery_address['country'] === 'IT'
                    && $details->phone === '3312345678'
                    && $details->payment_module === 'webserviceapi'
                    && $details->create_account === true
                    && $details->newsletter === true;
            }), 104.0
        );
        $controller = $this->controllerWithCheckoutCache($orderService, ['orderSession' => [
            'id_customer' => null, 'id_guest' => 359, 'customer' => $customer,
        ]]);
        $controller->handleCheckoutSessionCompleted(\Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_test_guest', 'amount_total' => 10400, 'currency' => 'eur',
            'payment_status' => 'paid',
            'metadata' => [
                'cart_id' => '621',
                'id_guest' => '359',
                'id_carrier' => '15',
                'customer_email' => 'guest@example.com',
                'payment_module' => 'webserviceapi',
                'create_account' => 'true',
                'newsletter' => 'true',
            ],
            'customer_details' => ['address' => ['line1' => 'Different billing address']],
            'shipping_details' => ['address' => [
                'line1' => 'Via Consegna 1',
                'city' => 'Arcisate',
                'postal_code' => '21051',
                'country' => 'IT',
            ]],
        ]));
    }

    public function test_invalid_stripe_shipping_address_is_rejected(): void
    {
        $orderService = $this->createMock(Order::class);
        $orderService->expects($this->never())->method('confirmSessionOrder');
        $controller = $this->controllerWithCheckoutCache($orderService, ['orderSession' => [
            'id_customer' => null,
            'id_guest' => 359,
            'customer' => [
                'email' => 'guest@example.com',
                'firstname' => 'Stefano',
                'lastname' => 'Galmarini',
                'delivery_address' => ['address1' => 'Via Consegna 1', 'city' => 'Arcisate', 'postcode' => '21051'],
            ],
        ]]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Incomplete Stripe delivery address data.');
        $controller->handleCheckoutSessionCompleted(\Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_test_invalid_address',
            'amount_total' => 10400,
            'currency' => 'eur',
            'payment_status' => 'paid',
            'metadata' => ['cart_id' => '621', 'id_guest' => '359', 'id_carrier' => '15'],
            'shipping_details' => ['address' => ['line1' => 'Via Consegna 1']],
        ]));
    }

    public function test_guest_checkout_accepts_the_cached_order_session_object(): void
    {
        $this->seedCountryData();
        $orderService = $this->createMock(Order::class);
        $customer = \PS\Webservice\Domain\Entities\CustomerEntity::create([
            'email' => 'guest@example.com', 'firstname' => 'Stefano', 'lastname' => 'Galmarini',
            'phone' => '3312345678', 'newsletter' => false,
            'delivery_address' => ['address1' => 'Via Consegna 1', 'city' => 'Arcisate', 'postcode' => '21051', 'country' => 'IT'],
        ], $orderService);
        $cached = \PS\Webservice\Domain\Object\OrderSession::create([
            'cart_id' => 621, 'id_customer' => null, 'id_guest' => 359,
            'id_carrier' => 15, 'customer' => $customer,
        ], $orderService);
        $orderService->expects($this->exactly(2))->method('confirmSessionOrder')->with(
            621, null, 359, 15, null, 'guest@example.com', 'Stefano', 'Galmarini',
            $this->callback(fn ($details) => $details->delivery_address['address1'] === 'Via Consegna 1'), 104.0
        );
        foreach ([$cached, ['orderSession' => $cached, 'cart' => []]] as $cacheEntry) {
            $this->controllerWithCheckoutCache($orderService, $cacheEntry)
                ->handleCheckoutSessionCompleted($this->guestSession());
        }
    }

    public function test_missing_guest_checkout_cache_keeps_event_retryable(): void
    {
        $orderService = $this->createMock(Order::class);
        $orderService->expects($this->never())->method('confirmSessionOrder');
        $controller = $this->controllerWithCheckoutCache($orderService, null);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing checkout customer data for cart 621');
        $controller->handleCheckoutSessionCompleted($this->guestSession());
    }

    public function test_checkout_cache_for_another_guest_is_rejected(): void
    {
        $orderService = $this->createMock(Order::class);
        $orderService->expects($this->never())->method('confirmSessionOrder');
        $controller = $this->controllerWithCheckoutCache($orderService, [
            'id_guest' => 360, 'customer' => [],
        ]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Checkout customer identity mismatch');
        $controller->handleCheckoutSessionCompleted($this->guestSession());
    }

    private function guestSession(): \Stripe\Checkout\Session
    {
        return \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_test_guest', 'amount_total' => 10400, 'currency' => 'eur',
            'payment_status' => 'paid',
            'metadata' => ['cart_id' => '621', 'id_guest' => '359', 'id_carrier' => '15'],
        ]);
    }

    private function controllerWithCheckoutCache(Order $orderService, mixed $cached): StripeWebhookController
    {
        return new class($orderService, $this->createMock(MailjetService::class),
            $this->createMock(PaymentGatewayInterface::class), $this->createMock(MailerInterface::class), $cached
        ) extends StripeWebhookController {
            public function __construct(Order $order, MailjetService $mailjet, PaymentGatewayInterface $stripe, MailerInterface $mailer, private mixed $cached)
            {
                parent::__construct($order, $mailjet, $stripe, $mailer);
            }

            protected function getFromCache(string $key): mixed
            {
                return $this->cached;
            }

            protected function withCheckoutConfirmationLock(string $checkoutSessionId, callable $callback): mixed
            {
                return $callback();
            }

            protected function checkoutConfirmationIsRecorded(string $checkoutSessionId): bool
            {
                return false;
            }

            protected function recordCheckoutConfirmation(string $checkoutSessionId, int $cartId): void
            {
            }
        };
    }

}
