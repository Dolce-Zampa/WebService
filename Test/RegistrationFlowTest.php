<?php
declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Entities\ManufactureEntity;
use PS\Webservice\Http\Controller\CustomerController;
use PS\Webservice\Http\Controller\Seller\SellerController;
use PS\Webservice\Repositories\CustomerRepository;
use PS\Webservice\Repositories\ManufacturerRepository;
use PS\Webservice\Service\Auth\AuthService;
use PS\Webservice\Service\MailjetService;
use PS\Webservice\Service\PS\Customer;
use PS\Webservice\Service\PS\Mailer;
use PS\Webservice\Service\PS\PrestashopService;
use PS\Webservice\Service\PS\Product;
use PS\Webservice\Service\Promotions\PromotionService;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class RegistrationFlowTest extends TestCase
{
    private Manager $db;
    private CacheRepository $cache;
    private object $cognito;
    private mixed $previousFacade;
    private mixed $previousDatabase;
    private mixed $previousResolver;

    protected function setUp(): void
    {
        $this->previousFacade = Facade::getFacadeApplication();
        $this->previousDatabase = (new ReflectionProperty(Manager::class, 'instance'))->getValue();
        $this->previousResolver = Model::getConnectionResolver();
        $this->db = new Manager();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        $this->createSchema();
        $this->cache = new CacheRepository(new ArrayStore());
        $this->cognito = new class {
            public array $created = [];
            public array $deleted = [];
            public function createUser($email, $password, $confirmation, $attributes): array
            {
                $this->created[] = $email;
                return ['User' => ['Username' => 'sub-' . count($this->created)]];
            }
            public function setUserEmailVerified($email, $verified): void {}
            public function setUserPassword($email, $password, $permanent): void {}
            public function updateUserAttributes($email, $attributes): void {}
            public function deleteUserAsAdmin($username): void { $this->deleted[] = $username; }
        };
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication([
            'cache' => $this->cache, 'log' => new \Psr\Log\NullLogger(),
            'validator' => new Factory(new Translator(new ArrayLoader(), 'en')),
            'aws-cognito-client' => $this->cognito,
            'public-repositories' => new CustomerRepository($this->db),
        ]);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);
        (new ReflectionProperty(Manager::class, 'instance'))->setValue(null, $this->previousDatabase);
        if ($this->previousResolver !== null) Model::setConnectionResolver($this->previousResolver);
        else Model::unsetConnectionResolver();
        parent::tearDown();
    }

    private function createSchema(): void
    {
        $schema = $this->db->schema();
        $schema->create('configuration', function ($t) { $t->string('name'); $t->string('value'); });
        $this->db->table('configuration')->insert(['name' => 'PS_LANG_DEFAULT', 'value' => '6']);
        $schema->create('country', function ($t) { $t->integer('id_country')->primary(); $t->string('iso_code'); });
        $schema->create('country_lang', function ($t) { $t->integer('id_country'); $t->string('name'); });
        $schema->create('state', function ($t) {
            $t->integer('id_state')->primary(); $t->integer('id_country'); $t->string('iso_code'); $t->string('name');
        });
        $this->db->table('country')->insert(['id_country' => 42, 'iso_code' => 'FR']);
        $this->db->table('country_lang')->insert(['id_country' => 42, 'name' => 'France']);
        $this->db->table('state')->insert(['id_state' => 88, 'id_country' => 42, 'iso_code' => 'PAR', 'name' => 'Paris']);
        $schema->create('customer', function ($t) {
            $t->increments('id_customer'); $t->integer('deleted')->default(0); $t->integer('is_guest')->default(0);
            $t->integer('id_lang'); $t->integer('id_gender')->nullable(); $t->integer('active');
            $t->integer('newsletter'); $t->integer('max_payment_days'); $t->integer('id_default_group');
            foreach (['email', 'sub', 'passwd', 'uuid', 'birthday', 'firstname', 'lastname', 'date_add', 'date_upd', 'newsletter_date_add', 'secure_key'] as $field) $t->string($field)->nullable();
        });
        $schema->create('customer_group', function ($t) { $t->integer('id_customer'); $t->integer('id_group'); });
        $schema->create('manufacturer', function ($t) {
            $t->increments('id_manufacturer'); $t->boolean('active'); $t->boolean('premium');
            foreach (['name', 'email', 'uuid', 'link_rewrite', 'sub', 'date_add', 'date_upd'] as $field) $t->string($field);
        });
        $schema->create('manufacturer_details', function ($t) {
            $t->increments('id'); $t->integer('id_manufacturer')->unique();
            foreach (['first_name', 'last_name', 'fiscal_code', 'vat_number', 'address', 'city', 'zip_code', 'country', 'state', 'phone_number', 'avatar'] as $field) $t->string($field)->nullable();
        });
        $schema->create('manufacturer_lang', function ($t) {
            $t->integer('id_manufacturer'); $t->integer('id_lang');
            foreach (['description', 'short_description', 'meta_title', 'meta_description'] as $field) $t->string($field)->nullable();
            $t->unique(['id_manufacturer', 'id_lang']);
        });
        $schema->create('manufacturer_shop', function ($t) { $t->integer('id_manufacturer')->primary(); $t->integer('id_shop'); });
        $schema->create('supplier', function ($t) {
            $t->increments('id_supplier'); $t->string('name'); $t->boolean('active'); $t->string('date_add'); $t->string('date_upd');
        });
        $schema->create('supplier_lang', function ($t) { $t->integer('id_supplier'); $t->integer('id_lang'); $t->unique(['id_supplier', 'id_lang']); });
        $schema->create('supplier_shop', function ($t) { $t->integer('id_supplier')->primary(); $t->integer('id_shop'); });
        $schema->create('address', function ($t) {
            $t->increments('id_address'); $t->integer('id_supplier'); $t->integer('id_country'); $t->integer('id_state');
            foreach (['address1', 'address2', 'city', 'postcode', 'dni', 'phone', 'vat_number', 'iban', 'alias', 'lastname', 'firstname', 'date_add', 'date_upd', 'company', 'other'] as $field) $t->string($field)->nullable();
        });
    }

    public static function languages(): array { return ['submitted' => [4], 'shop default' => [null]]; }

    private function auth(): AuthService
    {
        // Keep the real signup orchestration; only external Cognito is replaced.
        return (new ReflectionClass(AuthService::class))->newInstanceWithoutConstructor();
    }

    #[DataProvider('languages')]
    public function testCustomerRegistrationPersistsAccountAndConsumesVerifiedEmail(?int $language): void
    {
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::once())->method('sendSignUpMail')->with('buyer@example.test', 'Ada Lovelace');
        $controller = new CustomerController($this->createMock(Customer::class), $this->auth(),
            new CustomerRepository($this->db), $mailer, $this->createMock(MailjetService::class));
        $token = str_repeat('a', 64);
        $this->cache->tags(['registration-verification'])->put('token:' . hash('sha256', $token), 'buyer@example.test', 3600);
        $payload = ['email' => 'buyer@example.test', 'firstname' => 'Ada', 'lastname' => 'Lovelace',
            'password' => 'Password1@', 'verification_token' => $token, 'id_lang' => $language];
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/register')->withParsedBody($payload);
        $response = $controller->register($request, new Response(), []);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $saved = $this->db->table('customer')->first();
        self::assertSame($language ?? 6, $saved->id_lang);
        self::assertSame('Ada', $saved->firstname);
        self::assertSame('Lovelace', $saved->lastname);
        self::assertTrue(password_verify('Password1@', $saved->passwd));
        self::assertSame('sub-1', $saved->sub);
        self::assertSame(3, $saved->id_default_group);
        $public = json_decode((string) $response->getBody(), true)['data']['customer'];
        foreach (['passwd', 'secure_key', 'sub'] as $secret) self::assertArrayNotHasKey($secret, $public);
        self::assertSame(400, $controller->register($request, new Response(), [])->getStatusCode());
        self::assertSame(1, $this->db->table('customer')->count());
        self::assertCount(1, $this->cognito->created);
    }

    private function sellerController(): SellerController
    {
        $mailjet = $this->createMock(MailjetService::class);
        $mailjet->method('createNewContact')->willReturn(123);
        return new SellerController($this->auth(), $this->createMock(PrestashopService::class),
            $this->createMock(Mailer::class), new ManufacturerRepository($this->db),
            $this->createMock(Product::class), $mailjet, $this->createMock(PromotionService::class));
    }

    private function sellerPayload(?int $language): array
    {
        return ['email' => 'seller@example.test', 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'shop_name' => 'Atelier Ada', 'password' => 'Password1@', 'country' => 'FR', 'state' => 'PAR',
            'id_lang' => $language, 'address' => 'Rue Example 1', 'city' => 'Paris', 'zip_code' => '75001',
            'phone_number' => '0123456789', 'fiscal_code' => 'FISCAL123', 'vat_number' => 'VAT123'];
    }

    #[DataProvider('languages')]
    public function testSellerRegistrationPersistsCustomerManufacturerSupplierAndAddress(?int $language): void
    {
        // Generated manufacturer and supplier IDs must stay linked even when their sequences differ.
        $this->db->table('manufacturer')->insert(['id_manufacturer' => 41, 'name' => 'Existing shop',
            'email' => 'existing@example.test', 'uuid' => 'existing', 'link_rewrite' => 'existing',
            'sub' => 'existing-sub', 'active' => 0, 'premium' => 0, 'date_add' => '2026-01-01', 'date_upd' => '2026-01-01']);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/seller/register')->withParsedBody($this->sellerPayload($language));
        $response = $this->sellerController()->register($request);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $data = json_decode((string) $response->getBody(), true)['data'];
        self::assertNotNull($data['seller']);
        $manufacturer = $this->db->table('manufacturer')->where('email', 'seller@example.test')->first();
        $customer = $this->db->table('customer')->first();
        self::assertSame($manufacturer->id_manufacturer, $data['seller']['id_manufacturer']);
        self::assertSame('Ada', $customer->firstname);
        self::assertSame('Lovelace', $customer->lastname);
        self::assertSame($language ?? 6, $customer->id_lang);
        self::assertSame(5, $customer->id_default_group);
        self::assertTrue(password_verify('Password1@', $customer->passwd));
        foreach (['manufacturer_lang', 'supplier_lang'] as $table) self::assertSame($language ?? 6, $this->db->table($table)->value('id_lang'));
        $address = $this->db->table('address')->first();
        self::assertSame($manufacturer->id_manufacturer, $address->id_supplier);
        self::assertSame(42, $address->id_country);
        self::assertSame(88, $address->id_state);
        self::assertSame('Rue Example 1', $address->address1);
        self::assertSame('75001', $address->postcode);
        self::assertSame('0123456789', $address->phone);
        self::assertSame('Atelier Ada', $address->company);
        self::assertSame('75001', $this->db->table('manufacturer_details')->where('id_manufacturer', $manufacturer->id_manufacturer)->value('zip_code'));
        self::assertEmpty($this->cognito->deleted);
    }

    public function testDuplicateSellerIsRejectedBeforeCreatingAnotherCognitoAccount(): void
    {
        $controller = $this->sellerController();
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/seller/register')->withParsedBody($this->sellerPayload(4));
        self::assertSame(201, $controller->register($request)->getStatusCode());
        self::assertSame(400, $controller->register($request)->getStatusCode());
        foreach (['customer', 'manufacturer', 'supplier', 'address'] as $table) self::assertSame(1, $this->db->table($table)->count());
        self::assertCount(1, $this->cognito->created);
    }

    public function testCustomerRegistrationRejectsEmptyPasswordBeforeCallingCognito(): void
    {
        $controller = new CustomerController($this->createMock(Customer::class), $this->auth(),
            new CustomerRepository($this->db), $this->createMock(Mailer::class), $this->createMock(MailjetService::class));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/register')->withParsedBody([
            'email' => 'buyer@example.test', 'firstname' => 'Ada', 'lastname' => 'Lovelace', 'password' => '',
        ]);
        try {
            $controller->register($request, new Response(), []);
            self::fail('Empty password accepted');
        } catch (InvalidArgumentException $expected) {
            self::assertSame(400, $expected->getCode());
        }
        self::assertEmpty($this->cognito->created);
        self::assertSame(0, $this->db->table('customer')->count());
    }

    public function testInvalidProvinceRollsBackAllSellerProfileTables(): void
    {
        $payload = $this->sellerPayload(4) + ['name' => 'Atelier Ada', 'uuid' => 'seller-uuid', 'sub' => 'seller-sub', 'premium' => false];
        $payload['state'] = 'Unknown province';
        $seller = ManufactureEntity::create($payload, $this->createMock(PrestashopService::class));
        try {
            (new ManufacturerRepository($this->db))->signupNewManufacturer($seller);
            self::fail('Invalid province accepted');
        } catch (InvalidArgumentException $expected) {
            self::assertStringContainsString('state does not match', $expected->getMessage());
        }
        foreach (['manufacturer', 'manufacturer_details', 'manufacturer_lang', 'manufacturer_shop', 'supplier', 'supplier_lang', 'supplier_shop', 'address'] as $table) {
            self::assertSame(0, $this->db->table($table)->count(), $table);
        }
    }
}
