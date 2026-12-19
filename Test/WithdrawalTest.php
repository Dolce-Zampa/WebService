<?php

declare(strict_types=1);

use DI\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use Phinx\Db\Adapter\SQLiteAdapter;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Http\Controller\WithdrawalController;
use PS\Webservice\Service\Financial\EmployeeFinancialAuthService;
use PS\Webservice\Service\Withdrawal\WithdrawalCipher;
use PS\Webservice\Service\Withdrawal\WithdrawalException;
use PS\Webservice\Service\Withdrawal\WithdrawalService;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

require_once __DIR__ . '/../resources/migrations/20261218110000_create_online_withdrawals.php';

final class WithdrawalTest extends TestCase
{
    private Manager $manager;
    private WithdrawalService $service;
    private WithdrawalCipher $cipher;
    private WithdrawalController $controller;
    private array $mail = [];
    private bool $mailFails = false;
    private mixed $oldFacades;

    protected function setUp(): void
    {
        $this->oldFacades = Facade::getFacadeApplication();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(['log' => new class { public function error(string $message, array $context = []): void {} }]);
        $this->manager = new Manager();
        $this->manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->manager->setAsGlobal();
        $db = $this->manager->getConnection();
        foreach ([
            'CREATE TABLE customer (id_customer INTEGER PRIMARY KEY, sub TEXT, email TEXT, firstname TEXT, lastname TEXT)',
            'CREATE TABLE orders (id_order INTEGER PRIMARY KEY, id_customer INTEGER, reference TEXT, date_add TEXT, delivery_date TEXT)',
            'CREATE TABLE order_detail (id_order_detail INTEGER PRIMARY KEY, id_order INTEGER, product_id INTEGER, product_name TEXT, product_quantity INTEGER)',
            'CREATE TABLE product (id_product INTEGER PRIMARY KEY, id_manufacturer INTEGER)',
            'CREATE TABLE financial_commission_snapshots (order_id INTEGER, order_item_id INTEGER, artisan_id INTEGER)',
            'CREATE TABLE manufacturer (id_manufacturer INTEGER PRIMARY KEY, sub TEXT, name TEXT, email TEXT)',
            'CREATE TABLE employee (id_employee INTEGER PRIMARY KEY, id_profile INTEGER, email TEXT, passwd TEXT, active INTEGER)',
        ] as $sql) $db->statement($sql);
        $migration = new CreateOnlineWithdrawals('test', 20261218110000);
        $migration->setAdapter(new SQLiteAdapter(['connection' => $db->getPdo()]));
        $migration->up();
        $db->table('customer')->insert([
            ['id_customer' => 1, 'sub' => 'alice', 'email' => 'alice@example.test', 'firstname' => 'Alice', 'lastname' => 'Rossi'],
            ['id_customer' => 2, 'sub' => 'bob', 'email' => 'bob@example.test', 'firstname' => 'Bob', 'lastname' => 'Bianchi'],
        ]);
        $db->table('orders')->insert([
            ['id_order' => 100, 'id_customer' => 1, 'reference' => 'ABCDEF', 'date_add' => '2025-01-01', 'delivery_date' => '0000-00-00 00:00:00'],
            ['id_order' => 200, 'id_customer' => 2, 'reference' => 'OTHER', 'date_add' => '2026-12-01', 'delivery_date' => null],
        ]);
        $db->table('manufacturer')->insert([
            ['id_manufacturer' => 10, 'sub' => 'seller-a', 'name' => 'Artigiana A', 'email' => 'seller-a@example.test'],
            ['id_manufacturer' => 20, 'sub' => 'seller-b', 'name' => 'Artigiana B', 'email' => 'seller-b@example.test'],
        ]);
        $db->table('product')->insert([['id_product' => 1, 'id_manufacturer' => 10], ['id_product' => 2, 'id_manufacturer' => 20]]);
        $db->table('order_detail')->insert([
            ['id_order_detail' => 101, 'id_order' => 100, 'product_id' => 1, 'product_name' => 'Collare su misura Luna', 'product_quantity' => 3],
            ['id_order_detail' => 102, 'id_order' => 100, 'product_id' => 2, 'product_name' => 'Copertina artigianale', 'product_quantity' => 1],
            ['id_order_detail' => 201, 'id_order' => 200, 'product_id' => 2, 'product_name' => 'Bene altro cliente', 'product_quantity' => 1],
        ]);
        $db->table('financial_commission_snapshots')->insert([['order_id' => 100, 'order_item_id' => 101, 'artisan_id' => 10], ['order_id' => 100, 'order_item_id' => 102, 'artisan_id' => 20]]);
        $this->cipher = new WithdrawalCipher('isolated-test-key');
        $this->service = new WithdrawalService($db, $this->cipher, function (string $email, string $kind, array $payload): void {
            if ($this->mailFails) throw new RuntimeException('DO NOT STORE PERSONAL ERROR alice@example.test');
            $this->mail[] = compact('email', 'kind', 'payload');
        }, 'https://shop.example.test', 'support@example.test');
        $this->controller = new WithdrawalController($this->service);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->oldFacades);
    }

    private function body(string $key = 'request-00000001', array $items = [['order_detail_id' => 101, 'quantity' => 1]]): array
    {
        return ['order_id' => 100, 'name' => 'Alice Rossi', 'email' => 'alice@example.test', 'items' => $items, 'idempotency_key' => $key];
    }

    private function order(): object { return $this->service->customerOrder(100, 'alice'); }

    private function request(string $method, ?array $body = null, ?string $sub = 'alice'): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($method, '/')->withAttribute('user_id', $sub)->withParsedBody($body);
    }

    public function test_declaration_is_immutable_idempotent_and_encrypted_with_partial_multi_seller_items(): void
    {
        $body = $this->body(items: [['order_detail_id' => 102, 'quantity' => 1], ['order_detail_id' => 101, 'quantity' => 2]]);
        $first = $this->service->submit($this->order(), $body);
        $again = $this->service->submit($this->order(), $body);
        self::assertTrue($first['created']);
        self::assertFalse($again['created']);
        self::assertSame($first['withdrawal']['id'], $again['withdrawal']['id']);
        self::assertSame($first['withdrawal']['submitted_at'], $again['withdrawal']['submitted_at']);
        self::assertSame('sent', $first['withdrawal']['receipt_status']);
        self::assertCount(2, $first['withdrawal']['items']);
        self::assertSame('unknown', $first['withdrawal']['items'][0]['personalization']);
        self::assertCount(1, $this->mail, 'Only the consumer receipt is synchronous.');
        self::assertSame('receipt', $this->mail[0]['kind']);
        self::assertStringContainsString('Comunico di recedere', $this->mail[0]['payload']['declaration']);
        $row = $this->manager->table('dz_withdrawals')->first();
        self::assertStringNotContainsString('Alice', $row->payload_ciphertext);
        self::assertStringNotContainsString('alice@example.test', $row->payload_ciphertext);
        self::assertSame(1, $this->manager->table('dz_withdrawals')->count());
        self::assertSame(1, $this->service->orderView($this->order())['order']['items'][0]['quantity']);
        $this->service->deliverPending();
        self::assertCount(4, $this->mail);
        self::assertCount(1, array_values(array_filter($this->mail, fn ($mail) => $mail['email'] === 'seller-a@example.test'))[0]['payload']['items']);
    }

    public function test_idempotency_key_conflicts_and_cumulative_quantity_are_rejected(): void
    {
        $this->service->submit($this->order(), $this->body());
        $response = $this->controller->submit($this->request('POST', [...$this->body(), 'name' => 'Different']), new Response());
        self::assertSame(409, $response->getStatusCode());
        $response = $this->controller->submit($this->request('POST', $this->body('request-00000002', [['order_detail_id' => 101, 'quantity' => 3]])), new Response());
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(1, $this->manager->table('dz_withdrawals')->count());
        self::assertSame(201, $this->controller->submit($this->request('POST', $this->body('request-00000003', [['order_detail_id' => 101, 'quantity' => 2]])), new Response())->getStatusCode());
    }

    public function test_access_control_validates_customer_order_lines_and_verified_email(): void
    {
        self::assertSame(401, $this->controller->submit($this->request('POST', $this->body(), null), new Response())->getStatusCode());
        self::assertSame(404, $this->controller->submit($this->request('POST', $this->body(), 'bob'), new Response())->getStatusCode());
        self::assertSame(422, $this->controller->submit($this->request('POST', [...$this->body(), 'email' => 'third-party@example.test']), new Response())->getStatusCode());
        self::assertSame(422, $this->controller->submit($this->request('POST', $this->body(items: [['order_detail_id' => 201, 'quantity' => 1]])), new Response())->getStatusCode());
        self::assertSame(422, $this->controller->submit($this->request('POST', $this->body(items: [['order_detail_id' => 101, 'quantity' => 1], ['order_detail_id' => 101, 'quantity' => 1]])), new Response())->getStatusCode());
        self::assertSame(0, $this->manager->table('dz_withdrawals')->count());
    }

    public function test_guest_response_is_generic_token_is_hashed_expiring_and_scoped(): void
    {
        $response = $this->controller->guestLink($this->request('POST', ['order_reference' => 'ABCDEF', 'email' => 'alice@example.test'], null), new Response());
        $unknown = $this->controller->guestLink($this->request('POST', ['order_reference' => 'missing', 'email' => 'alice@example.test'], null), new Response());
        self::assertSame(202, $response->getStatusCode());
        self::assertSame((string) $response->getBody(), (string) $unknown->getBody());
        self::assertCount(0, $this->mail, 'Public lookup never waits for delivery or reveals existence.');
        $this->service->deliverPending();
        $url = $this->mail[0]['payload']['url'];
        self::assertStringStartsWith('https://shop.example.test/recesso#token=', $url);
        $token = substr($url, strpos($url, '#token=') + 7);
        self::assertSame(hash('sha256', $token), $this->manager->table('dz_withdrawal_tokens')->value('token_hash'));
        self::assertNotSame($token, $this->manager->table('dz_withdrawal_tokens')->value('token_hash'));
        self::assertSame(100, (int) $this->service->guestOrder($token)->id_order);
        $request = $this->request('POST', $this->body(), null)->withHeader('X-Withdrawal-Token', $token);
        self::assertSame(201, $this->controller->submitGuest($request, new Response())->getStatusCode());
        self::assertSame(404, $this->controller->guest($request->withHeader('X-Withdrawal-Token', str_repeat('0', 64)), new Response())->getStatusCode());
        $this->manager->table('dz_withdrawal_tokens')->update(['expires_at' => '2000-01-01 00:00:00']);
        self::assertSame(404, $this->controller->guest($request, new Response())->getStatusCode());
    }

    public function test_guest_links_are_rate_limited_without_public_disclosure(): void
    {
        for ($i = 0; $i < 9; $i++) $this->service->requestGuestLink('ABCDEF', 'alice@example.test', '192.0.2.1');
        self::assertSame(5, $this->manager->table('dz_withdrawal_tokens')->count());
        self::assertSame(5, $this->manager->table('dz_withdrawal_deliveries')->where('kind', 'guest_link')->count());
    }

    public function test_email_failure_keeps_declaration_and_auditable_pending_receipt_then_recovers_original_content(): void
    {
        $this->mailFails = true;
        $result = $this->service->submit($this->order(), $this->body());
        $id = $result['withdrawal']['id'];
        self::assertSame('pending', $result['withdrawal']['receipt_status']);
        self::assertSame(1, $this->manager->table('dz_withdrawals')->count());
        self::assertSame('RuntimeException', $this->manager->table('dz_withdrawal_deliveries')->where('kind', 'receipt')->value('last_error'));
        self::assertSame(1, $this->manager->table('dz_withdrawal_events')->where('type', 'mail_failed')->count());
        $this->mailFails = false;
        $this->manager->table('dz_withdrawal_deliveries')->update(['available_at' => '2000-01-01 00:00:00']);
        $this->service->deliverPending();
        self::assertSame($result['withdrawal']['submitted_at'], array_values(array_filter($this->mail, fn ($mail) => $mail['kind'] === 'receipt'))[0]['payload']['submitted_at']);
        self::assertSame('sent', $this->service->orderView($this->order())['withdrawals'][0]['receipt_status']);
        $this->service->deliverPending();
        self::assertSame(3, count($this->mail));
        self::assertSame($id, $this->service->operations()['withdrawals'][0]['id']);
    }

    public function test_seller_scope_status_events_and_employee_contract_remain_separate(): void
    {
        $body = $this->body(items: [['order_detail_id' => 101, 'quantity' => 1], ['order_detail_id' => 102, 'quantity' => 1]]);
        $result = $this->service->submit($this->order(), $body);
        $id = $result['withdrawal']['id'];
        $this->service->updateOperation($id, ['status' => 'in_progress', 'note' => 'PRIVATE SELLER A'], 'seller-a', 10);
        $this->service->updateOperation($id, ['status' => 'returned'], 'seller-b', 20);
        $a = $this->service->operations(10)['withdrawals'][0];
        $b = $this->service->operations(20)['withdrawals'][0];
        self::assertSame('in_progress', $a['status']);
        self::assertSame('returned', $b['status']);
        self::assertCount(1, $a['items']);
        self::assertStringNotContainsString('PRIVATE SELLER A', json_encode($b));
        self::assertArrayNotHasKey('deliveries', $b);
        self::assertSame('received', $this->service->operations()['withdrawals'][0]['status']);
        $adminRequest = $this->request('PATCH', ['status' => 'refunded', 'refund_reference' => 'stripe_refund_recorded_123'], null)
            ->withAttribute('financial_employee', ['employee_id' => 1, 'profile_id' => 1]);
        self::assertSame(200, $this->controller->adminUpdate($adminRequest, new Response(), ['id' => $id])->getStatusCode());
        self::assertSame(401, $this->controller->adminList($this->request('GET'), new Response())->getStatusCode());
        self::assertSame(422, $this->controller->sellerUpdate($this->request('PATCH', ['status' => 'refunded'], 'seller-a'), new Response(), ['id' => $id])->getStatusCode());
        self::assertSame(404, $this->controller->sellerUpdate($this->request('PATCH', ['status' => 'closed'], 'seller-a'), new Response(), ['id' => str_repeat('0', 32)])->getStatusCode());
    }

    public function test_registered_routes_and_real_employee_middleware_work_without_external_services(): void
    {
        $db = $this->manager->getConnection();
        $db->table('employee')->insert(['id_employee' => 1, 'id_profile' => 1, 'email' => 'admin@example.test', 'passwd' => password_hash('fixture-password', PASSWORD_BCRYPT), 'active' => 1]);
        $employees = new EmployeeFinancialAuthService($this->manager, str_repeat('test-secret', 5), 300, [1]);
        $token = $employees->login(['email' => 'admin@example.test', 'password' => 'fixture-password'])['access_token'];
        $container = new Container();
        $container->set(WithdrawalController::class, $this->controller);
        $container->set(EmployeeFinancialAuthService::class, $employees);
        $app = AppFactory::createFromContainer($container);
        $app->addBodyParsingMiddleware();
        require __DIR__ . '/../routes/api.php';
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/admin/withdrawals')->withHeader('Authorization', 'Bearer ' . $token);
        self::assertSame(200, $app->handle($request)->getStatusCode());
        self::assertSame(401, $app->handle($request->withoutHeader('Authorization'))->getStatusCode());
        $guestRequest = (new ServerRequestFactory())->createServerRequest('POST', '/api/withdrawals/guest-link')->withParsedBody(['order_reference' => 'ABCDEF', 'email' => 'alice@example.test']);
        self::assertSame(202, $app->handle($guestRequest)->getStatusCode());
        self::assertStringContainsString('X-Withdrawal-Token', file_get_contents(__DIR__ . '/../public/index.php'));
        self::assertStringContainsString('RetryWithdrawalMailMessage::class', file_get_contents(__DIR__ . '/../bin/workers/scheduler'));
    }

    public function test_historical_seller_wins_over_catalog_and_legacy_requires_employee_assignment(): void
    {
        $db = $this->manager->getConnection();
        $db->table('product')->where('id_product', 1)->update(['id_manufacturer' => 20]);
        $historical = $this->service->orderView($this->order())['order']['items'][0];
        self::assertSame(10, $historical['seller_id']);
        self::assertSame('order_snapshot', $historical['seller_source']);
        $db->table('financial_commission_snapshots')->delete();
        $result = $this->service->submit($this->order(), $this->body());
        $id = $result['withdrawal']['id'];
        self::assertNull($result['withdrawal']['items'][0]['seller_id']);
        self::assertSame([], $this->service->operations(20)['withdrawals']);
        self::assertSame(0, $db->table('dz_withdrawal_deliveries')->where('kind', 'seller')->count());
        $body = ['seller_id' => 10, 'order_detail_ids' => [101]];
        self::assertSame(401, $this->controller->adminAssign($this->request('POST', $body), new Response(), ['id' => $id])->getStatusCode());
        $request = $this->request('POST', $body, null)->withAttribute('financial_employee', ['employee_id' => 1, 'profile_id' => 1]);
        self::assertSame(200, $this->controller->adminAssign($request, new Response(), ['id' => $id])->getStatusCode());
        self::assertCount(1, $this->service->operations(10)['withdrawals'][0]['items']);
        self::assertSame([], $this->service->operations(20)['withdrawals']);
        self::assertNull($this->service->orderView($this->order())['withdrawals'][0]['items'][0]['seller_id'], 'The original declaration is immutable.');
        self::assertSame(1, $db->table('dz_withdrawal_events')->where('type', 'seller_assigned')->count());
        self::assertSame(1, $db->table('dz_withdrawal_deliveries')->where('kind', 'seller')->count());
        self::assertSame(409, $this->controller->adminAssign($request, new Response(), ['id' => $id])->getStatusCode());
        self::assertSame(1, $db->table('dz_withdrawal_deliveries')->where('kind', 'seller')->count());
        $this->service->deliverPending();
        $notifications = array_values(array_filter($this->mail, fn ($mail) => $mail['kind'] === 'seller'));
        self::assertCount(1, $notifications);
        self::assertSame('seller-a@example.test', $notifications[0]['email']);
        self::assertCount(1, $notifications[0]['payload']['items']);
    }

    public function test_mail_retry_respects_backoff_and_recovers_expired_worker_lease(): void
    {
        $this->mailFails = true;
        $result = $this->service->submit($this->order(), $this->body());
        $db = $this->manager->getConnection();
        $receipt = fn () => $db->table('dz_withdrawal_deliveries')->where('kind', 'receipt');
        $this->mailFails = false;
        $this->service->deliverPending(1, $result['withdrawal']['id'], 'receipt');
        self::assertSame(1, (int) $receipt()->value('attempts'), 'A failed job is not retried before its backoff.');
        $receipt()->update(['status' => 'sending', 'available_at' => '2000-01-01 00:00:00', 'lease_until' => gmdate('Y-m-d H:i:s', time() + 300)]);
        $this->service->deliverPending(1, $result['withdrawal']['id'], 'receipt');
        self::assertCount(0, $this->mail, 'Another active worker owns the delivery.');
        $receipt()->update(['lease_until' => '2000-01-01 00:00:00']);
        $this->service->deliverPending(1, $result['withdrawal']['id'], 'receipt');
        self::assertSame('sent', $receipt()->value('status'));
        self::assertSame(2, (int) $receipt()->value('attempts'));
        self::assertCount(1, $this->mail);
    }

    public function test_operations_pagination_keeps_older_declarations_accessible(): void
    {
        $this->service->submit($this->order(), $this->body());
        $db = $this->manager->getConnection();
        $original = (array) $db->table('dz_withdrawals')->first();
        for ($i = 1; $i <= 50; $i++) {
            $row = $original;
            $row['id'] = str_pad((string) $i, 32, '0', STR_PAD_LEFT);
            $row['idempotency_key'] = hash('sha256', (string) $i);
            $db->table('dz_withdrawals')->insert($row);
        }
        $first = $this->service->operations(null, 1);
        $second = $this->service->operations(null, 2);
        self::assertCount(50, $first['withdrawals']);
        self::assertSame(2, $first['next_page']);
        self::assertCount(1, $second['withdrawals']);
        self::assertNull($second['next_page']);
    }

    public function test_migration_rolls_back_all_feature_tables(): void
    {
        $migration = new CreateOnlineWithdrawals('test', 20261218110000);
        $migration->setAdapter(new SQLiteAdapter(['connection' => $this->manager->getConnection()->getPdo()]));
        $migration->down();
        self::assertFalse($this->manager->getConnection()->getSchemaBuilder()->hasTable('dz_withdrawals'));
        self::assertFalse($this->manager->getConnection()->getSchemaBuilder()->hasTable('dz_withdrawal_tokens'));
        self::assertFalse($this->manager->getConnection()->getSchemaBuilder()->hasTable('dz_withdrawal_deliveries'));
    }
}
