<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Entities\CustomerEntity;
use PS\Webservice\Domain\Entities\OrderEntity;
use PS\Webservice\Domain\Models\PS\Configuration;
use PS\Webservice\Domain\Models\PS\State;
use PS\Webservice\Service\PS\PrestashopServiceInterface;

final class CustomerEntityDataTest extends TestCase
{
    private PrestashopServiceInterface $service;
    private mixed $previousDatabase;
    private mixed $previousResolver;

    protected function setUp(): void
    {
        $this->service = $this->createMock(PrestashopServiceInterface::class);
        $this->previousDatabase = (new ReflectionProperty(\Illuminate\Database\Capsule\Manager::class, 'instance'))->getValue();
        $this->previousResolver = \Illuminate\Database\Eloquent\Model::getConnectionResolver();
        $database = new \Illuminate\Database\Capsule\Manager();
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $database->setAsGlobal();
        $database->bootEloquent();
        $schema = $database->schema();
        $schema->create('state', function ($t) {
            $t->integer('id_state')->primary(); $t->integer('id_country');
            $t->string('name'); $t->string('iso_code');
        });
        $database->table('state')->insert([
            ['id_state' => 7, 'id_country' => 44, 'name' => 'London', 'iso_code' => 'LDN'],
            ['id_state' => 9, 'id_country' => 826, 'name' => 'Oxford', 'iso_code' => 'OXF'],
        ]);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(\Illuminate\Database\Capsule\Manager::class, 'instance'))->setValue(null, $this->previousDatabase);
        if ($this->previousResolver !== null) {
            \Illuminate\Database\Eloquent\Model::setConnectionResolver($this->previousResolver);
        } else {
            \Illuminate\Database\Eloquent\Model::unsetConnectionResolver();
        }
        parent::tearDown();
    }

    public function testCustomerAddressesAndOptionalPasswordUseSourceData(): void
    {
        $customer = CustomerEntity::create([
            'email' => 'customer@example.com',
            'firstname' => 'Ada',
            'lastname' => 'Lovelace',
            'phone' => '111',
            'id_lang' => 3,
            'delivery_address' => [
                'alias' => 'delivery',
                'address1' => 'Main Street 1',
                'city' => 'London',
                'postcode' => 'N1',
                'id_country' => 44,
                'id_state' => 7,
                'phone_mobile' => '222',
            ],
            'invoice_address' => [
                'alias' => 'invoice',
                'address1' => 'Other Street 2',
                'city' => 'Oxford',
                'postcode' => 'OX1',
                'id_country' => 826,
                'id_state' => 9,
            ],
        ], $this->service)->toArray();

        self::assertNull($customer['password']);
        self::assertSame(3, $customer['id_lang']);
        self::assertSame(44, $customer['delivery_address']['id_country']);
        self::assertSame(7, $customer['delivery_address']['id_state']);
        self::assertSame('222', $customer['delivery_address']['phone_mobile']);
        self::assertSame(826, $customer['invoice_address']['id_country']);
        self::assertSame('Other Street 2', $customer['invoice_address']['address1']);
    }

    public function testOrderUsesCustomerLanguageAndPhoneWhenOrderValuesAreAbsent(): void
    {
        $address = [
            'address1' => 'Main Street 1',
            'city' => 'London',
            'postcode' => 'N1',
            'id_country' => 44,
        ];
        $order = OrderEntity::create([
            'id' => 1,
            'id_carrier' => 2,
            'id_guest' => 3,
            'id_customer' => 4,
            'reference' => 'ORDER1',
            'id_cart' => 5,
            'current_state' => 2,
            'date_add' => '2026-01-01',
            'total_paid_tax_incl' => 10,
            'total_paid_tax_excl' => 8,
            'tracking' => ['number' => 'BRT123', 'url' => 'https://carrier.example/track/BRT123'],
            'customer' => [
                'email' => 'customer@example.com',
                'firstname' => 'Ada',
                'lastname' => 'Lovelace',
                'phone_mobile' => '222',
                'id_lang' => 3,
            ],
            'delivery_address' => $address,
            'invoice_address' => $address,
        ], $this->service)->toArray();

        self::assertSame(3, $order['id_lang']);
        self::assertSame(['number' => 'BRT123', 'url' => 'https://carrier.example/track/BRT123'], $order['tracking']);
        self::assertSame('222', $order['customer']['phone']);
        self::assertSame(44, $order['customer']['delivery_address']['id_country']);
        self::assertSame(44, $order['customer']['invoice_address']['id_country']);
    }

    public function testOrderUsesTheConfigurationModelWhenLanguageIsNotProvided(): void
    {
        $schema = \Illuminate\Database\Capsule\Manager::schema();
        if (!$schema->hasTable('configuration')) {
            $schema->create('configuration', function ($table) {
                $table->increments('id_configuration');
                $table->string('name')->unique();
                $table->string('value');
            });
        }
        Configuration::query()->updateOrCreate(['name' => 'PS_LANG_DEFAULT'], ['value' => '6']);

        $previousApplication = \Illuminate\Support\Facades\Facade::getFacadeApplication();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);

        try {
            $order = OrderEntity::create([
                'id' => 1,
                'id_carrier' => 2,
                'id_guest' => 3,
                'id_customer' => 4,
                'reference' => 'ORDER1',
                'id_cart' => 5,
                'current_state' => 2,
                'date_add' => '2026-01-01',
                'total_paid_tax_incl' => 10,
                'total_paid_tax_excl' => 8,
                'customer' => [
                    'email' => 'customer@example.com',
                    'firstname' => 'Ada',
                    'lastname' => 'Lovelace',
                ],
            ], $this->service)->toArray();

            self::assertSame(6, $order['id_lang']);
        } finally {
            \Illuminate\Support\Facades\Facade::clearResolvedInstances();
            \Illuminate\Support\Facades\Facade::setFacadeApplication($previousApplication);
        }
    }

    public function testCustomerAddressResolvesTheSubmittedProvinceInsteadOfUsingVarese(): void
    {
        $schema = \Illuminate\Database\Capsule\Manager::schema();
        if (!$schema->hasTable('state')) {
            $schema->create('state', function ($table) {
                $table->integer('id_state')->primary();
                $table->integer('id_country');
                $table->string('name');
                $table->string('iso_code', 10);
            });
        }

        $state = State::query()->find(99999) ?? new State();
        $state->id_state = 99999;
        $state->id_country = 10;
        $state->name = 'Milano';
        $state->iso_code = 'MI';
        $state->save();

        $customer = CustomerEntity::create([
            'email' => 'customer@example.com',
            'firstname' => 'Ada',
            'lastname' => 'Lovelace',
            'delivery_address' => [
                'address1' => 'Via Roma 1',
                'city' => 'Milano',
                'postcode' => '20100',
                'id_country' => 10,
                'state' => 'MI',
            ],
        ], $this->service)->toArray();

        self::assertSame(99999, $customer['delivery_address']['id_state']);
    }

    public function testAddressWithoutCountryIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Address country is required');

        CustomerEntity::create([
            'email' => 'customer@example.com',
            'firstname' => 'Ada',
            'lastname' => 'Lovelace',
            'delivery_address' => [
                'address1' => 'Main Street 1',
                'city' => 'London',
                'postcode' => 'N1',
            ],
        ], $this->service);
    }
}
