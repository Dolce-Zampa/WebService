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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\AdminApi\AccessTokenManager;
use PS\Webservice\Service\AdminApi\AdminApiClient;
use PS\Webservice\Service\AdminApi\AdminApiConfig;
use PS\Webservice\Service\AdminApi\AdminApiException;
use PS\Webservice\Service\AdminApi\AdminApiOperation;
use PS\Webservice\Service\AdminApi\AdminApiPaginator;
use PS\Webservice\Service\AdminApi\AdminApiResponse;
use PS\Webservice\Service\AdminApi\ManufacturerAdminApiAdapter;

final class ManufacturerAdminApiAdapterTest extends TestCase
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
            ['id_manufacturer' => 1, 'name' => 'Primo', 'link_rewrite' => 'primo', 'active' => true, 'premium' => false],
            ['id_manufacturer' => 3, 'name' => 'Terzo', 'link_rewrite' => 'terzo', 'active' => true, 'premium' => false],
            ['id_manufacturer' => 4, 'name' => 'Quarto', 'link_rewrite' => 'quarto', 'active' => true, 'premium' => false],
            ['id_manufacturer' => 11, 'name' => 'Undici', 'link_rewrite' => 'undici', 'active' => true, 'premium' => false],
            ['id_manufacturer' => 21, 'name' => 'Senza Slug', 'link_rewrite' => null, 'active' => true, 'premium' => false],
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

    private function config(string $locale = 'it-IT', array $enabledOperations = ['manufacturers.list']): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'manufacturer_read', $locale, null, 30, 5, $enabledOperations);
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
    private function makeAdapter(array $responses, array &$history, ?AdminApiConfig $config = null): array
    {
        $config ??= $this->config();
        $this->primeToken($config);
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($history));
        $http = new Client(['handler' => $handler]);
        $client = new AdminApiClient($config, $http, new AccessTokenManager($config, $http));
        $paginator = new AdminApiPaginator($client);
        return [new ManufacturerAdminApiAdapter($client, $config, $paginator), $config];
    }

    private function listResponse(array $items, int $totalItems): Response
    {
        return new Response(200, [], json_encode(['items' => $items, 'totalItems' => $totalItems]));
    }

    private function detailResponse(array $payload): Response
    {
        return new Response(200, [], json_encode($payload));
    }

    public function test_paginated_list_filters_locally_and_hydrates_only_active_details(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->listResponse([
                ['manufacturerId' => 1, 'enabled' => true, 'name' => 'Primo'],
                ['manufacturerId' => 2, 'enabled' => false, 'name' => 'Inattivo'],
            ], 4),
            $this->listResponse([
                ['manufacturerId' => 3, 'enabled' => true, 'name' => 'Terzo'],
                ['manufacturerId' => 4, 'enabled' => true, 'name' => 'Quarto'],
            ], 4),
            $this->detailResponse([
                'manufacturerId' => 1,
                'enabled' => true,
                'name' => 'Nome API 1',
                'descriptions' => ['it-IT' => 'Descrizione Primo', 'en-US' => 'Description Primo'],
                'shortDescriptions' => ['it-IT' => 'Breve Primo'],
                'metaTitles' => ['it-IT' => 'Meta Titolo Primo'],
                'metaDescriptions' => ['it-IT' => 'Meta Desc Primo'],
                'metaKeywords' => ['it-IT' => 'meta,primo'],
            ]),
            $this->detailResponse([
                'manufacturerId' => 3,
                'enabled' => true,
                'name' => 'Nome API 3',
                'descriptions' => ['it-IT' => 'Descrizione Terzo'],
                'shortDescriptions' => ['it-IT' => 'Breve Terzo'],
                'metaTitles' => ['it-IT' => 'Meta Titolo Terzo'],
                'metaDescriptions' => ['it-IT' => 'Meta Desc Terzo'],
                'metaKeywords' => ['it-IT' => 'meta,terzo'],
            ]),
            $this->detailResponse([
                'manufacturerId' => 4,
                'enabled' => true,
                'name' => 'Nome API 4',
                'descriptions' => ['it-IT' => 'Descrizione Quarto'],
            ]),
        ], $history);

        $manufacturers = $adapter->listManufacturers(['display' => 'full']);

        self::assertSame([
            [
                'id' => 1,
                'name' => 'Primo',
                'active' => true,
                'description' => 'Descrizione Primo',
                'short_description' => 'Breve Primo',
                'meta_title' => 'Meta Titolo Primo',
                'meta_description' => 'Meta Desc Primo',
                'meta_keywords' => 'meta,primo',
                'link_rewrite' => 'primo',
            ],
            [
                'id' => 3,
                'name' => 'Terzo',
                'active' => true,
                'description' => 'Descrizione Terzo',
                'short_description' => 'Breve Terzo',
                'meta_title' => 'Meta Titolo Terzo',
                'meta_description' => 'Meta Desc Terzo',
                'meta_keywords' => 'meta,terzo',
                'link_rewrite' => 'terzo',
            ],
            [
                'id' => 4,
                'name' => 'Quarto',
                'active' => true,
                'description' => 'Descrizione Quarto',
                'short_description' => '',
                'meta_title' => '',
                'meta_description' => '',
                'meta_keywords' => '',
                'link_rewrite' => 'quarto',
            ],
        ], $manufacturers);

        self::assertCount(5, $history);
        self::assertSame('https://shop.test/admin-api/manufacturers?limit=50&offset=0', (string) $history[0]['request']->getUri());
        self::assertSame('https://shop.test/admin-api/manufacturers?limit=50&offset=2', (string) $history[1]['request']->getUri());
        self::assertSame('https://shop.test/admin-api/manufacturers/1', (string) $history[2]['request']->getUri());
        self::assertSame('https://shop.test/admin-api/manufacturers/3', (string) $history[3]['request']->getUri());
        self::assertSame('https://shop.test/admin-api/manufacturers/4', (string) $history[4]['request']->getUri());

        foreach ($history as $entry) {
            self::assertSame('GET', $entry['request']->getMethod());
            self::assertNotSame('/admin-api/manufacturers/2', $entry['request']->getUri()->getPath());
        }
    }

    public function test_localization_uses_configured_locale_and_falls_back_to_any_translation(): void
    {
        $history = [];
        [$itAdapter] = $this->makeAdapter([
            $this->detailResponse([
                'manufacturerId' => 11,
                'enabled' => true,
                'name' => 'Undici',
                'descriptions' => ['en-US' => 'Dogs'],
                'shortDescriptions' => ['en-US' => 'Short Dogs'],
            ]),
        ], $history);

        $fallback = $itAdapter->listManufacturers(['display' => 'full', 'filter[id]' => '11']);

        self::assertCount(1, $fallback);
        self::assertSame('Dogs', $fallback[0]['description']);
        self::assertSame('Short Dogs', $fallback[0]['short_description']);

        $enHistory = [];
        [$enAdapter] = $this->makeAdapter([
            $this->detailResponse([
                'manufacturerId' => 11,
                'enabled' => true,
                'name' => 'Undici',
                'descriptions' => ['en-US' => 'Dogs', 'it-IT' => 'Cani'],
            ]),
        ], $enHistory, $this->config('en-US'));

        $localized = $enAdapter->listManufacturers(['display' => 'full', 'filter[id]' => '11']);

        self::assertCount(1, $localized);
        self::assertSame('Dogs', $localized[0]['description']);
        self::assertSame('undici', $localized[0]['link_rewrite']);
    }

    public function test_filter_by_id_fetches_only_the_detail_and_maps_minimal_payload(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->detailResponse([
                'manufacturerId' => 11,
                'enabled' => true,
                'name' => 'Undici',
            ]),
        ], $history);

        $manufacturers = $adapter->listManufacturers(['display' => 'full', 'filter[id]' => '11']);

        self::assertSame([[
            'id' => 11,
            'name' => 'Undici',
            'active' => true,
            'description' => '',
            'short_description' => '',
            'meta_title' => '',
            'meta_description' => '',
            'meta_keywords' => '',
            'link_rewrite' => 'undici',
        ]], $manufacturers);

        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://shop.test/admin-api/manufacturers/11', (string) $request->getUri());
        self::assertSame('', $request->getUri()->getQuery());
    }

    public function test_filter_by_id_returns_empty_when_manufacturer_is_disabled(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->detailResponse([
                'manufacturerId' => 11,
                'enabled' => false,
                'name' => 'Undici',
            ]),
        ], $history);

        $manufacturers = $adapter->listManufacturers(['display' => 'full', 'filter[id]' => '11']);

        self::assertSame([], $manufacturers);
        self::assertCount(1, $history);
        self::assertSame('https://shop.test/admin-api/manufacturers/11', (string) $history[0]['request']->getUri());
    }

    public function test_filter_by_id_returns_empty_on_404_without_exception(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([new Response(404, [], '')], $history);

        $manufacturers = $adapter->listManufacturers(['display' => 'full', 'filter[id]' => '11']);

        self::assertSame([], $manufacturers);
        self::assertCount(1, $history);
        self::assertSame('https://shop.test/admin-api/manufacturers/11', (string) $history[0]['request']->getUri());
    }

    public function test_404_on_detail_during_list_skips_the_item_without_empty_entities(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->listResponse([
                ['manufacturerId' => 1, 'enabled' => true, 'name' => 'Primo'],
                ['manufacturerId' => 3, 'enabled' => true, 'name' => 'Terzo'],
            ], 2),
            $this->detailResponse([
                'manufacturerId' => 1,
                'enabled' => true,
                'name' => 'Nome API 1',
                'descriptions' => ['it-IT' => 'Descrizione Primo'],
            ]),
            new Response(404, [], ''),
        ], $history);

        $manufacturers = $adapter->listManufacturers(['display' => 'full']);

        self::assertCount(1, $manufacturers);
        self::assertSame(1, $manufacturers[0]['id']);
        self::assertSame('Primo', $manufacturers[0]['name']);
        self::assertSame('Descrizione Primo', $manufacturers[0]['description']);
        self::assertCount(3, $history);
    }

    public function test_500_on_detail_during_list_throws_runtime_exception(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->listResponse([
                ['manufacturerId' => 1, 'enabled' => true, 'name' => 'Primo'],
            ], 1),
            new Response(500, [], 'error'),
        ], $history);

        try {
            $adapter->listManufacturers(['display' => 'full']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to retrieve manufacturer: 500', $e->getMessage());
        }
        self::assertCount(2, $history);
    }

    public function test_incomplete_detail_payload_throws_runtime_exception(): void
    {
        $cases = [
            'missing manufacturerId' => ['enabled' => true, 'name' => 'Undici'],
            'manufacturerId zero' => ['manufacturerId' => 0, 'enabled' => true, 'name' => 'Undici'],
            'empty name' => ['manufacturerId' => 11, 'enabled' => true, 'name' => '   '],
            'missing name' => ['manufacturerId' => 11, 'enabled' => true],
        ];

        foreach ($cases as $label => $payload) {
            Cache::flush();
            $history = [];
            [$adapter] = $this->makeAdapter([$this->detailResponse($payload)], $history);

            try {
                $adapter->listManufacturers(['display' => 'full', 'filter[id]' => '11']);
                self::fail('Expected RuntimeException for ' . $label);
            } catch (\RuntimeException $e) {
                self::assertSame('Incomplete manufacturer payload: 11', $e->getMessage(), $label);
            }
            self::assertCount(1, $history, $label);
        }
    }

    public function test_detail_is_cached_between_list_calls(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->listResponse([
                ['manufacturerId' => 1, 'enabled' => true, 'name' => 'Primo'],
            ], 1),
            $this->detailResponse([
                'manufacturerId' => 1,
                'enabled' => true,
                'name' => 'Nome API 1',
                'descriptions' => ['it-IT' => 'Descrizione Primo'],
            ]),
            $this->listResponse([
                ['manufacturerId' => 1, 'enabled' => true, 'name' => 'Primo'],
            ], 1),
        ], $history);

        $first = $adapter->listManufacturers(['display' => 'full']);
        $second = $adapter->listManufacturers(['display' => 'full']);

        self::assertSame($first, $second);
        self::assertCount(3, $history);

        $listRequests = 0;
        $detailRequests = 0;
        foreach ($history as $entry) {
            $path = $entry['request']->getUri()->getPath();
            if ($path === '/admin-api/manufacturers') {
                $listRequests++;
            }
            if ($path === '/admin-api/manufacturers/1') {
                $detailRequests++;
            }
        }
        self::assertSame(2, $listRequests);
        self::assertSame(1, $detailRequests);
    }

    public function test_supports_and_executes_only_manufacturers_list(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(200, [], '{"items":[],"totalItems":0}'),
        ], $history);

        self::assertTrue($adapter->supports(AdminApiOperation::ManufacturersList));
        self::assertFalse($adapter->supports(AdminApiOperation::ProductsGet));

        $response = $adapter->execute(AdminApiOperation::ManufacturersList, ['query' => ['limit' => 10]]);

        self::assertInstanceOf(AdminApiResponse::class, $response);
        self::assertSame(200, $response->statusCode());
        self::assertSame('{"items":[],"totalItems":0}', $response->body());
        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://shop.test/admin-api/manufacturers?limit=10', (string) $request->getUri());
    }

    public function test_execute_rejects_unsupported_operation(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);

        try {
            $adapter->execute(AdminApiOperation::ProductsGet, ['query' => ['limit' => 10]]);
            self::fail('Expected AdminApiException');
        } catch (AdminApiException $e) {
            self::assertSame('products.get', $e->safeContext()['operation'] ?? null);
        }
        self::assertCount(0, $history);
    }

    public function test_missing_link_rewrite_returns_empty_string_without_throwing(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->detailResponse([
                'manufacturerId' => 21,
                'enabled' => true,
                'name' => 'Senza Slug',
            ]),
        ], $history);

        $manufacturers = $adapter->listManufacturers(['display' => 'full', 'filter[id]' => '21']);

        self::assertCount(1, $manufacturers);
        self::assertSame('', $manufacturers[0]['link_rewrite']);

        $missingHistory = [];
        [$missingAdapter] = $this->makeAdapter([
            $this->detailResponse([
                'manufacturerId' => 31,
                'enabled' => true,
                'name' => 'Senza Riga',
            ]),
        ], $missingHistory);

        $missing = $missingAdapter->listManufacturers(['display' => 'full', 'filter[id]' => '31']);

        self::assertCount(1, $missing);
        self::assertSame('', $missing[0]['link_rewrite']);
    }
}
