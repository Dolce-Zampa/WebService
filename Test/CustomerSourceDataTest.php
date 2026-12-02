<?php
declare(strict_types=1);

use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Entities\CustomerEntity;
use PS\Webservice\Domain\Entities\ManufactureEntity;
use PS\Webservice\Domain\Entities\OrderEntity;
use PS\Webservice\Domain\Object\CustomerAddresses;
use PS\Webservice\Repositories\CustomerRepository;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\Customer;

final class CustomerSourceDataTest extends TestCase
{
    private Manager $db;
    private mixed $previousDatabase;
    private mixed $previousResolver;

    protected function setUp(): void
    {
        $this->previousDatabase = (new ReflectionProperty(Manager::class, 'instance'))->getValue();
        $this->previousResolver = Model::getConnectionResolver();
        $this->db = new Manager();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        $schema = $this->db->schema();
        $schema->create('country', function ($t) { $t->integer('id_country'); $t->string('iso_code'); });
        $schema->create('country_lang', function ($t) { $t->integer('id_country'); $t->string('name'); });
        $schema->create('state', function ($t) {
            $t->integer('id_state'); $t->integer('id_country'); $t->string('name'); $t->string('iso_code');
        });
        $schema->create('configuration', function ($t) { $t->string('name'); $t->string('value'); });
        $this->db->table('country')->insert(['id_country' => 42, 'iso_code' => 'FR']);
        $this->db->table('country_lang')->insert(['id_country' => 42, 'name' => 'France']);
        $this->db->table('state')->insert(['id_state' => 88, 'id_country' => 42, 'name' => 'Paris', 'iso_code' => 'PAR']);
        $this->db->table('configuration')->insert(['name' => 'PS_LANG_DEFAULT', 'value' => '6']);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(Manager::class, 'instance'))->setValue(null, $this->previousDatabase);
        if ($this->previousResolver !== null) {
            Model::setConnectionResolver($this->previousResolver);
        } else {
            Model::unsetConnectionResolver();
        }
        parent::tearDown();
    }

    private function profile(): array
    {
        return ['email' => 'buyer@example.test', 'firstname' => 'Ada', 'lastname' => 'Lovelace'];
    }

    private function address(array $overrides = []): array
    {
        return $overrides + ['id_address' => 20, 'country' => 'FR', 'state' => 'PAR',
            'address1' => 'Rue Example 1', 'city' => 'Paris', 'phone_mobile' => '', 'phone' => '123'];
    }

    public function testCountriesNamesRecipientsAndNonEmptyPhonesArePreserved(): void
    {
        foreach (['FR', 'fr', 'France'] as $country) {
            $profile = $this->profile() + ['phone' => '', 'delivery_address' => $this->address(['country' => $country]),
                'invoice_address' => $this->address(['firstname' => 'Grace', 'lastname' => 'Hopper', 'company' => 'Company'])];
            $data = CustomerEntity::create($profile, $this->createMock(Customer::class))->toArray();
            self::assertSame(42, $data['delivery_address']['id_country']);
            self::assertSame(88, $data['delivery_address']['id_state']);
            self::assertSame('123', $data['phone']);
            self::assertSame('123', $data['delivery_address']['phone_mobile']);
            self::assertSame('Grace', $data['invoice_address']['firstname']);
            self::assertSame('Hopper', $data['invoice_address']['lastname']);
            self::assertSame('Company', $data['invoice_address']['company']);
            self::assertSame(20, $data['invoice_address']['id_address']);
        }
    }

    public function testInvalidCountryStateAndInvoiceDataAreRejected(): void
    {
        foreach ([['country' => 'Unknown'], ['id_country' => 0], ['id_country' => '42.5'],
            ['state' => 'Unknown'], ['id_country' => 99, 'id_state' => 88], ['city' => '']] as $invalid) {
            try {
                CustomerEntity::create($this->profile() + ['invoice_address' => $this->address($invalid)], $this->createMock(Customer::class));
                self::fail('Invalid invoice address accepted: ' . json_encode($invalid));
            } catch (InvalidArgumentException $expected) {
                self::assertNotSame('', $expected->getMessage());
            }
        }
    }

    public function testMultipleAddressesRequireSelectionAndSelectionIgnoresListOrder(): void
    {
        $a = $this->address(['id_address' => 20]);
        $b = $this->address(['id_address' => 30]);
        foreach ([[$a, $b], [$b, $a]] as $list) {
            $unselected = CustomerAddresses::fromPayload(['addresses' => $list]);
            self::assertNull($unselected['delivery_address']);
            self::assertNull($unselected['invoice_address']);
            $selected = CustomerAddresses::fromPayload(['addresses' => $list,
                'cart' => ['id_address_delivery' => 30, 'id_address_invoice' => 20]]);
            self::assertSame($b, $selected['delivery_address']);
            self::assertSame($a, $selected['invoice_address']);
            $override = CustomerAddresses::fromPayload(['addresses' => $list,
                'cart' => ['id_address_delivery' => 30]], ['id_address_delivery' => 20]);
            self::assertSame($a, $override['delivery_address']);
        }
        self::assertSame($a, CustomerAddresses::fromPayload(['addresses' => [$a]])['invoice_address']);
    }

    public function testNamedAddressesAndUniqueRoleDefaultsAreUsed(): void
    {
        $delivery = $this->address(['id_address' => 20, 'is_default_delivery' => '1']);
        $invoice = $this->address(['id_address' => 30, 'type' => 'invoice']);
        $selected = CustomerAddresses::fromPayload(['addresses' => [$invoice, $delivery]]);
        self::assertSame($delivery, $selected['delivery_address']);
        self::assertSame($invoice, $selected['invoice_address']);
        $named = CustomerAddresses::fromPayload(['addresses' => ['all' => [$invoice, $delivery], 'delivery' => $delivery, 'invoice' => $invoice]]);
        self::assertSame($delivery, $named['delivery_address']);
        self::assertSame($invoice, $named['invoice_address']);
    }

    public function testForeignAndMalformedAddressSelectionsAreRejected(): void
    {
        foreach ([99, '20.5', -1, []] as $id) {
            try {
                CustomerAddresses::fromPayload(['addresses' => [$this->address()]], ['id_address_delivery' => $id]);
                self::fail('Invalid address selection accepted');
            } catch (InvalidArgumentException $expected) {
                self::assertSame(400, $expected->getCode());
            }
        }
    }

    public function testCustomerServiceLoginMapsSelectedAddressesWithoutAssumingTheFirst(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->method('invoke')->willReturnSelf();
        $http->method('toArray')->willReturn(['data' => ['customer' => $this->profile(),
            'addresses' => [$this->address(['id_address' => 30, 'phone' => '999']), $this->address()],
            'id_address_delivery' => 20, 'id_address_invoice' => 30]]);
        $data = (new Customer($http))->login(['email' => 'buyer@example.test', 'password' => 'secret'])->toArray();
        self::assertSame(20, $data['delivery_address']['id_address']);
        self::assertSame(30, $data['invoice_address']['id_address']);
        self::assertSame('123', $data['phone']);
    }

    public function testAccountCreationRejectsMissingPasswordBeforeWritingAnything(): void
    {
        $customer = CustomerEntity::create($this->profile(), $this->createMock(Customer::class));
        self::assertNull($customer->password);
        // There is deliberately no customer table: the guard must precede all persistence.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('non-empty customer password');
        (new CustomerRepository($this->db))->saveNewCustomer($customer);
    }

    private function order(array $overrides = []): array
    {
        return $overrides + ['id' => 1, 'id_carrier' => 2, 'reference' => 'REF', 'id_cart' => 3,
            'current_state' => 2, 'date_add' => '2026-12-02', 'total_paid_tax_incl' => 10,
            'total_paid_tax_excl' => 8, 'customer' => $this->profile() + ['id_lang' => 4]];
    }

    public function testOrderLanguageUsesOrderThenCartThenCustomerThenShop(): void
    {
        foreach ([['id_lang' => 8, 'cart' => ['id_lang' => 7]], ['cart' => ['id_lang' => 7]], [], ['customer' => $this->profile()]] as $i => $overrides) {
            $data = OrderEntity::create($this->order($overrides), $this->createMock(Customer::class))->toArray();
            self::assertSame([8, 7, 4, 6][$i], $data['id_lang']);
        }
    }

    public function testOrderRejectsInvalidExplicitLanguageInsteadOfReplacingIt(): void
    {
        $this->expectException(InvalidArgumentException::class);
        OrderEntity::create($this->order(['id_lang' => '1.5']), $this->createMock(Customer::class));
    }

    public function testOrderRejectsMissingRequiredFields(): void
    {
        $data = $this->order();
        unset($data['id_cart']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Order id_cart is required');
        OrderEntity::create($data, $this->createMock(Customer::class));
    }

    public function testCheckoutDraftDoesNotRequirePersistedOrderFields(): void
    {
        $data = OrderEntity::create([
            'id_cart' => 3, 'id_carrier' => 2, 'id_lang' => 4, 'customer' => $this->profile(),
        ], $this->createMock(Customer::class))->toArray();
        self::assertNull($data['id']);
        self::assertSame(3, $data['id_cart']);
        self::assertSame(4, $data['id_lang']);
        self::assertSame('buyer@example.test', $data['customer']['email']);
    }

    public function testSellerCountryIsResolvedFromActualData(): void
    {
        $this->db->schema()->create('manufacturer_details', function ($t) { $t->integer('id_manufacturer'); $t->string('avatar')->nullable(); });
        $this->db->schema()->create('manufacturer', function ($t) { $t->integer('id_manufacturer'); $t->boolean('premium'); });
        foreach (['FR', 'France'] as $country) {
            $seller = ManufactureEntity::create(['id' => 1, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
                'premium' => false, 'country' => $country], $this->createMock(Customer::class));
            self::assertSame(42, $seller->id_country);
        }
        $this->expectException(InvalidArgumentException::class);
        ManufactureEntity::create(['country' => 'Unknown'], $this->createMock(Customer::class));
    }

    public function testRemoteAccountCreationRejectsMissingPasswordBeforeHttp(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects(self::never())->method('invoke');
        $service = new Customer($http);
        $customer = CustomerEntity::create($this->profile(), $service);
        foreach (['register', 'createCustomer'] as $method) {
            try {
                $service->$method($customer);
                self::fail('Account creation accepted missing password');
            } catch (InvalidArgumentException $expected) {
                self::assertStringContainsString('password', $expected->getMessage());
            }
        }
    }

    public function testCustomerCreationSendsPayloadAndRetainsBothNamedAddresses(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects(self::once())->method('invoke')->with('POST', self::callback(static fn ($payload) =>
            $payload instanceof \PS\Webservice\Domain\Object\PayloadServiceData
            && $payload->toArray()['password'] === 'Password1@'
        ))->willReturnSelf();
        $http->method('toArray')->willReturn(['data' => ['customer' => $this->profile(),
            'addresses' => ['delivery' => $this->address(), 'invoice' => $this->address(['id_address' => 30])]]]);
        $service = new Customer($http);
        $data = $service->createCustomer(CustomerEntity::create($this->profile() + ['password' => 'Password1@'], $service))->toArray();
        self::assertSame(20, $data['delivery_address']['id_address']);
        self::assertSame(30, $data['invoice_address']['id_address']);
    }

    public function testAddressEndpointUsesRequestedRolesAndKeepsTheCompleteList(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->method('toArray')->willReturn(['data' => ['addresses' => [$this->address(), $this->address(['id_address' => 30])]]]);
        $service = $this->createMock(Customer::class);
        $service->method('getAddresses')->with(7)->willReturn($http);
        $repo = $this->createMock(CustomerRepository::class);
        $repo->method('findUserIdFromSub')->with('customer-sub')->willReturn(7);
        $controller = new \PS\Webservice\Http\Controller\CustomerController($service,
            $this->createMock(\PS\Webservice\Service\Auth\AuthService::class), $repo,
            $this->createMock(\PS\Webservice\Service\PS\Mailer::class), $this->createMock(\PS\Webservice\Service\MailjetService::class));
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/addresses')
            ->withAttribute('user_id', 'customer-sub')
            ->withQueryParams(['id_address_delivery' => '30', 'id_address_invoice' => '20']);
        $response = $controller->getAddresses($request, new \Slim\Psr7\Response(), ['customerId' => 7]);
        $data = json_decode((string) $response->getBody(), true)['data'];
        self::assertCount(2, $data['addresses']);
        self::assertSame(30, $data['delivery_address']['id_address']);
        self::assertSame(20, $data['invoice_address']['id_address']);
    }

    public function testNewAccountsUseTheirLanguageOrTheConfiguredShopLanguage(): void
    {
        $this->db->schema()->create('customer', function ($t) {
            $t->increments('id_customer'); $t->integer('deleted')->default(0); $t->integer('is_guest')->default(0);
            $t->integer('id_lang'); $t->integer('id_gender')->nullable(); $t->integer('active');
            $t->integer('newsletter'); $t->integer('max_payment_days'); $t->integer('id_default_group');
            foreach (['email', 'sub', 'passwd', 'uuid', 'birthday', 'firstname', 'lastname', 'date_add', 'date_upd', 'newsletter_date_add', 'secure_key'] as $field) {
                $t->string($field)->nullable();
            }
        });
        $this->db->schema()->create('customer_group', function ($t) { $t->integer('id_customer'); $t->integer('id_group'); });
        foreach ([4, null] as $i => $language) {
            $profile = array_merge($this->profile(), ['email' => "buyer{$i}@example.test", 'password' => 'Password1@', 'id_lang' => $language]);
            $saved = (new CustomerRepository($this->db))->saveNewCustomer(CustomerEntity::create($profile, $this->createMock(Customer::class)));
            self::assertSame($language ?? 6, $saved->id_lang);
            self::assertTrue(password_verify('Password1@', $saved->passwd));
        }
    }
}
