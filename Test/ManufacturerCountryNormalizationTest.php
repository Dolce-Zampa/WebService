<?php
declare(strict_types=1);

use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Entities\ManufactureEntity;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\Brand;

final class ManufacturerCountryNormalizationTest extends TestCase
{
    private Manager $database;
    private ?Manager $previousDatabase = null;
    private ?ConnectionResolverInterface $previousResolver = null;

    protected function setUp(): void
    {
        $this->previousDatabase = (new ReflectionProperty(Manager::class, 'instance'))->getValue();
        $this->previousResolver = Model::getConnectionResolver();
        $this->database = new Manager();
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->database->setAsGlobal();
        $this->database->bootEloquent();
        $schema = $this->database->schema();
        $schema->create('manufacturer', static function ($table): void {
            $table->integer('id_manufacturer')->primary();
            $table->boolean('premium');
        });
        $schema->create('manufacturer_details', static function ($table): void {
            $table->integer('id_manufacturer')->primary();
            $table->string('avatar')->nullable();
        });
        $this->database->table('manufacturer')->insert(['id_manufacturer' => 11, 'premium' => false]);
        $this->database->table('manufacturer_details')->insert(['id_manufacturer' => 11, 'avatar' => '/img/artisan.jpg']);
    }

    protected function tearDown(): void
    {
        $this->previousDatabase?->setAsGlobal();
        if ($this->previousResolver !== null) {
            Model::setConnectionResolver($this->previousResolver);
        } else {
            Model::unsetConnectionResolver();
        }
    }

    public function testPublicListAcceptsPrestaShopManufacturersWithoutAddressFields(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects(self::once())->method('setUrl')
            ->with('/manufacturers?display=full&filter[active]=1');
        $http->expects(self::once())->method('invoke')->with('GET')->willReturnSelf();
        $http->method('failed')->willReturn(false);
        $http->method('toArray')->willReturn(['manufacturers' => [$this->publicManufacturer()]]);

        $manufacturers = (new Brand($http))->brandsList();

        self::assertCount(1, $manufacturers);
        $manufacturer = $manufacturers->first()->toArray();
        self::assertSame(11, $manufacturer['id']);
        self::assertSame('Artigiano', $manufacturer['name']);
        self::assertSame('artigiano', $manufacturer['slug']);
        self::assertSame('/img/artisan.jpg', $manufacturer['image']);
        self::assertNull($manufacturer['firstname']);
        self::assertNull($manufacturer['lastname']);
        self::assertFalse($manufacturer['premium']);
        self::assertArrayNotHasKey('id_country', $manufacturer);
    }

    public function testSuppliedCountryNameStillResolvesToItsId(): void
    {
        $this->database->schema()->create('country_lang', static function ($table): void {
            $table->integer('id_country');
            $table->string('name');
        });
        $this->database->table('country_lang')->insert(['id_country' => 10, 'name' => 'Italia']);

        $manufacturer = $this->normalize(['country' => 'Italia']);

        self::assertSame(10, $manufacturer['id_country']);
    }

    public function testSuppliedCountryIdIsPreserved(): void
    {
        self::assertSame(44, $this->normalize(['id_country' => '44'])['id_country']);
    }

    public function testInvalidSuppliedCountryIdIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Country ID must be a positive integer');
        $this->normalize(['id_country' => 0]);
    }

    public function testExplicitlyEmptyCountryIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Address country is required');
        $this->normalize(['country' => null, 'id_country' => null]);
    }

    private function normalize(array $address): array
    {
        return ManufactureEntity::create(
            array_merge($this->publicManufacturer(), $address),
            new Brand($this->createMock(HttpServiceInterface::class))
        )->toArray();
    }

    private function publicManufacturer(): array
    {
        return ['id' => 11, 'name' => 'Artigiano', 'active' => '1', 'link_rewrite' => 'artigiano'];
    }
}
