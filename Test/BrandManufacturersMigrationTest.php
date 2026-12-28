<?php
declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Entities\ManufactureEntity;
use PS\Webservice\Service\AdminApi\AccessTokenManager;
use PS\Webservice\Service\AdminApi\AdminApiClient;
use PS\Webservice\Service\AdminApi\AdminApiConfig;
use PS\Webservice\Service\AdminApi\AdminApiOperation;
use PS\Webservice\Service\AdminApi\AdminApiPaginator;
use PS\Webservice\Service\AdminApi\ManufacturerAdminApiAdapter;
use PS\Webservice\Service\AdminApi\TransportSelector;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\Brand;

final class BrandManufacturersMigrationTest extends TestCase
{
    private DB $database;
    private ?DB $previousDatabase = null;
    private ?ConnectionResolverInterface $previousResolver = null;

    protected function setUp(): void
    {
        parent::setUp();

        $app = new Container();
        Facade::clearResolvedInstances();
        $app->instance('cache', new Repository(new ArrayStore()));
        $app->instance('log', new Psr\Log\NullLogger());
        Facade::setFacadeApplication($app);
        Cache::flush();

        $previous = (new ReflectionProperty(DB::class, 'instance'))->getValue();
        $this->previousDatabase = $previous instanceof DB ? $previous : null;
        $this->previousResolver = Model::getConnectionResolver();

        $this->database = new DB();
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'fy8ie_']);
        $this->database->setAsGlobal();
        $this->database->bootEloquent();
        $schema = $this->database->schema();

        $schema->create('manufacturer', function ($table): void {
            $table->unsignedInteger('id_manufacturer')->primary();
            $table->string('name');
            $table->string('link_rewrite')->nullable();
            $table->boolean('active');
            $table->boolean('premium')->default(false);
        });
        $schema->create('manufacturer_details', function ($table): void {
            $table->unsignedInteger('id_manufacturer')->primary();
            $table->string('avatar')->nullable();
        });

        DB::table('manufacturer')->insert([
            ['id_manufacturer' => 11, 'name' => 'Primo', 'link_rewrite' => 'primo', 'active' => true, 'premium' => true],
        ]);
        DB::table('manufacturer_details')->insert([
            ['id_manufacturer' => 11, 'avatar' => '/img/primo.jpg'],
        ]);
    }

    protected function tearDown(): void
    {
        Cache::flush();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        $this->database->getConnection()->disconnect();
        $this->previousDatabase?->setAsGlobal();
        if ($this->previousResolver !== null) {
            Model::setConnectionResolver($this->previousResolver);
        } else {
            Model::unsetConnectionResolver();
        }

        parent::tearDown();
    }

    private function config(array $enabledOperations): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'manufacturer_read', 'it-IT', null, 30, 5, $enabledOperations);
    }

    private function primeToken(AdminApiConfig $config): void
    {
        $key = 'ps-admin-api:token:' . hash(
            'sha256',
            $config->baseUrl() . '|' . $config->clientId() . '|' . $config->scope() . '|' . $config->locale() . '|' . ($config->shopId() ?? '')
        );
        Cache::put($key, [
            'token' => 'tok-1',
            'expiresAt' => time() + 3600,
            'refreshAt' => time() + 3000,
            'scope' => 'manufacturer_read',
        ], 3000);
    }

    /**
     * @param array<int, mixed> $responses
     * @param array<int, array<string, mixed>> $history
     * @return array{0: ManufacturerAdminApiAdapter, 1: AdminApiConfig}
     */
    private function makeAdapter(array $responses, array &$history, AdminApiConfig $config): array
    {
        $this->primeToken($config);
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($history));
        $http = new Client(['handler' => $handler]);
        $client = new AdminApiClient($config, $http, new AccessTokenManager($config, $http));
        $paginator = new AdminApiPaginator($client);
        return [new ManufacturerAdminApiAdapter($client, $config, $paginator), $config];
    }

    public function test_enabled_selector_uses_admin_api_and_hydrates_manufacture_entity(): void
    {
        $history = [];
        $config = $this->config(['manufacturers.list']);
        [$adapter, $config] = $this->makeAdapter([
            new Response(200, [], json_encode([
                'items' => [
                    ['manufacturerId' => 11, 'enabled' => true, 'name' => 'Primo'],
                ],
                'totalItems' => 1,
            ])),
            new Response(200, [], json_encode([
                'manufacturerId' => 11,
                'enabled' => true,
                'name' => 'Primo',
                'descriptions' => ['it-IT' => 'Descrizione Primo'],
                'shortDescriptions' => ['it-IT' => 'Breve Primo'],
                'metaTitles' => ['it-IT' => 'Titolo SEO'],
                'metaDescriptions' => ['it-IT' => 'Descrizione SEO'],
                'metaKeywords' => ['it-IT' => 'primo,artigiano'],
            ])),
        ], $history, $config);

        $selector = new TransportSelector($config);
        self::assertTrue($selector->usesAdminApi(AdminApiOperation::ManufacturersList));

        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects(self::never())->method('setUrl');
        $http->expects(self::never())->method('invoke');

        $manufacturers = (new Brand($http, $selector, null, $adapter))->brandsList(['display' => 'full']);

        self::assertInstanceOf(Collection::class, $manufacturers);
        self::assertCount(1, $manufacturers);
        $entity = $manufacturers->first();
        self::assertInstanceOf(ManufactureEntity::class, $entity);

        $data = $entity->toArray();
        self::assertSame(11, $data['id']);
        self::assertSame('Primo', $data['name']);
        self::assertTrue($data['active']);
        self::assertSame('primo', $data['link_rewrite']);
        self::assertSame('primo', $data['slug']);
        self::assertSame('/img/primo.jpg', $data['image']);
        self::assertTrue($data['premium']);
        self::assertSame('https://primodolcezampa.com', $data['link_domain']);
        self::assertSame('Descrizione Primo', $data['description']);
        self::assertSame('Breve Primo', $data['short_description']);
        self::assertSame('Titolo SEO', $data['meta_title']);
        self::assertSame('Descrizione SEO', $data['meta_description']);
        self::assertSame('primo,artigiano', $data['meta_keywords']);

        self::assertCount(2, $history);
        self::assertSame('https://shop.test/admin-api/manufacturers?limit=50&offset=0', (string) $history[0]['request']->getUri());
        self::assertSame('https://shop.test/admin-api/manufacturers/11', (string) $history[1]['request']->getUri());
    }

    public function test_disabled_selector_uses_legacy_http_and_never_admin_api(): void
    {
        $history = [];
        $config = $this->config([]);
        [$adapter, $config] = $this->makeAdapter([], $history, $config);

        $selector = new TransportSelector($config);
        self::assertFalse($selector->usesAdminApi(AdminApiOperation::ManufacturersList));

        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects(self::once())->method('setUrl')
            ->with('/manufacturers?display=full&filter[active]=1');
        $http->expects(self::once())->method('invoke')->with('GET')->willReturnSelf();
        $http->method('failed')->willReturn(false);
        $http->method('toArray')->willReturn([
            'manufacturers' => [
                ['id' => '11', 'name' => 'Primo', 'active' => '1', 'link_rewrite' => 'primo'],
            ],
        ]);

        $manufacturers = (new Brand($http, $selector, null, $adapter))->brandsList(['display' => 'full']);

        self::assertCount(1, $manufacturers);
        $entity = $manufacturers->first();
        self::assertInstanceOf(ManufactureEntity::class, $entity);
        $data = $entity->toArray();
        self::assertSame(11, $entity->getId());
        self::assertSame('Primo', $data['name']);
        self::assertSame('primo', $data['slug']);
        self::assertTrue($data['premium']);
        self::assertCount(0, $history);
    }

    public function test_construction_without_new_arguments_stays_legacy(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects(self::once())->method('setUrl')
            ->with('/manufacturers?display=full&filter[active]=1');
        $http->expects(self::once())->method('invoke')->with('GET')->willReturnSelf();
        $http->method('failed')->willReturn(false);
        $http->method('toArray')->willReturn([
            'manufacturers' => [
                ['id' => '11', 'name' => 'Primo', 'active' => '1', 'link_rewrite' => 'primo'],
            ],
        ]);

        $manufacturers = (new Brand($http))->brandsList();

        self::assertCount(1, $manufacturers);
        $entity = $manufacturers->first();
        self::assertInstanceOf(ManufactureEntity::class, $entity);
        self::assertSame(11, $entity->getId());
        self::assertSame('Primo', $entity->toArray()['name']);
    }
}
