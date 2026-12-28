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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Entities\ImageEntity;
use PS\Webservice\Domain\Enums\ImageTail;
use PS\Webservice\Service\AdminApi\AccessTokenManager;
use PS\Webservice\Service\AdminApi\AdminApiClient;
use PS\Webservice\Service\AdminApi\AdminApiConfig;
use PS\Webservice\Service\AdminApi\AdminApiException;
use PS\Webservice\Service\AdminApi\AdminApiForbiddenException;
use PS\Webservice\Service\AdminApi\AdminApiOperation;
use PS\Webservice\Service\AdminApi\AdminApiResponse;
use PS\Webservice\Service\AdminApi\ProductImageAdminApiAdapter;
use PS\Webservice\Service\PS\PrestashopServiceInterface;

final class ProductImageAdminApiAdapterTest extends TestCase
{
    protected function setUp(): void
    {
        $app = new Container();
        Facade::clearResolvedInstances();
        $app->instance('cache', new Repository(new ArrayStore()));
        $app->instance('log', new Psr\Log\NullLogger());
        Facade::setFacadeApplication($app);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Cache::flush();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    private function config(array $enabledOperations = ['product_images.list']): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'product_read', 'it-IT', null, 30, 5, $enabledOperations);
    }

    private function primeToken(): void
    {
        $key = 'ps-admin-api:token:' . hash('sha256', 'https://shop.test|cid|product_read|it-IT|');
        Cache::put($key, [
            'token' => 'tok-1',
            'expiresAt' => time() + 3600,
            'refreshAt' => time() + 3000,
            'scope' => 'product_read',
        ], 3000);
    }

    /**
     * @param array<int, mixed> $responses
     * @param array<int, array<string, mixed>> $history
     * @return array{0: ProductImageAdminApiAdapter, 1: AdminApiConfig}
     */
    private function makeAdapter(array $responses, array &$history, ?AdminApiConfig $config = null): array
    {
        $config ??= $this->config();
        $this->primeToken();
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($history));
        $http = new Client(['handler' => $handler]);
        $tokenManager = new AccessTokenManager($config, $http);
        $client = new AdminApiClient($config, $http, $tokenManager);
        return [new ProductImageAdminApiAdapter($client, $config), $config];
    }

    private function collectionPayload(): array
    {
        return [
            [
                'imageId' => 5,
                'imageUrl' => 'https://img/5.jpg',
                'thumbnailUrl' => 'https://img/5-xs.jpg',
                'cover' => true,
                'position' => 1,
                'legends' => ['it-IT' => 'x'],
            ],
            [
                'imageId' => 6,
                'imageUrl' => 'https://img/6.jpg',
                'thumbnailUrl' => 'https://img/6-xs.jpg',
                'cover' => false,
                'position' => 2,
                'legends' => ['it-IT' => 'y'],
            ],
        ];
    }

    private function collectionResponse(?array $payload = null): Response
    {
        return new Response(200, [], json_encode($payload ?? $this->collectionPayload()));
    }

    public function test_get_image_maps_payload_and_calls_expected_endpoint(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([$this->collectionResponse()], $history);

        $image = $adapter->getImage(10, 5, ImageTail::ORIGINAL);

        self::assertSame(['url' => 'https://img/5.jpg', 'id' => '5'], $image);
        self::assertIsString($image['id']);
        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://shop.test/admin-api/products/10/images', (string) $request->getUri());
    }

    public function test_image_tail_matrix_maps_urls_and_logs_null_for_unexposed_tails(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([$this->collectionResponse()], $history);

        $expectedThumbnail = ['url' => 'https://img/5-xs.jpg', 'id' => '5'];
        foreach ([ImageTail::THUMBNAIL, ImageTail::SMALL, ImageTail::CART] as $tail) {
            self::assertSame($expectedThumbnail, $adapter->getImage(10, 5, $tail), $tail->value);
        }

        $expectedOriginal = ['url' => 'https://img/5.jpg', 'id' => '5'];
        foreach ([ImageTail::MEDIUM, ImageTail::LARGE, ImageTail::ORIGINAL] as $tail) {
            self::assertSame($expectedOriginal, $adapter->getImage(10, 5, $tail), $tail->value);
        }

        foreach ([ImageTail::CATEGORY, ImageTail::COVER] as $tail) {
            self::assertNull($adapter->getImage(10, 5, $tail), $tail->value);
        }

        self::assertCount(1, $history);
    }

    public function test_image_entity_to_array_keeps_string_id(): void
    {
        $service = $this->createMock(PrestashopServiceInterface::class);
        $entity = ImageEntity::create(['url' => 'https://img/5.jpg', 'id' => '5'], $service);

        self::assertSame(['url' => 'https://img/5.jpg', 'id' => '5'], $entity->toArray());
    }

    public function test_wrapped_items_payload_is_supported(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(200, [], json_encode(['items' => $this->collectionPayload()])),
        ], $history);

        self::assertSame(
            ['url' => 'https://img/5.jpg', 'id' => '5'],
            $adapter->getImage(10, 5, ImageTail::ORIGINAL)
        );
        self::assertCount(1, $history);
    }

    public function test_collection_is_cached_per_product(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->collectionResponse(),
            $this->collectionResponse(),
        ], $history);

        self::assertSame(['url' => 'https://img/5.jpg', 'id' => '5'], $adapter->getImage(10, 5, ImageTail::ORIGINAL));
        self::assertSame(['url' => 'https://img/6-xs.jpg', 'id' => '6'], $adapter->getImage(10, 6, ImageTail::THUMBNAIL));
        self::assertCount(1, $history);
        self::assertSame('https://shop.test/admin-api/products/10/images', (string) $history[0]['request']->getUri());

        self::assertSame(['url' => 'https://img/5.jpg', 'id' => '5'], $adapter->getImage(20, 5, ImageTail::ORIGINAL));
        self::assertCount(2, $history);
        self::assertSame('https://shop.test/admin-api/products/20/images', (string) $history[1]['request']->getUri());
    }

    public function test_missing_image_returns_null(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([$this->collectionResponse()], $history);

        self::assertNull($adapter->getImage(10, 999, ImageTail::ORIGINAL));
        self::assertCount(1, $history);
    }

    public function test_collection_404_returns_null_without_throwing(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([new Response(404, [], '{"message":"not found"}')], $history);

        self::assertNull($adapter->getImage(10, 5, ImageTail::ORIGINAL));
        self::assertCount(1, $history);
    }

    public function test_collection_500_throws_runtime_exception_with_status(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([new Response(500, [], 'error')], $history);

        try {
            $adapter->getImage(10, 5, ImageTail::ORIGINAL);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to retrieve product images: 500', $e->getMessage());
        }
        self::assertCount(1, $history);
    }

    public function test_collection_403_throws_forbidden_exception(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([new Response(403, [], 'forbidden')], $history);

        $this->expectException(AdminApiForbiddenException::class);
        $adapter->getImage(10, 5, ImageTail::ORIGINAL);
    }

    public function test_malformed_payload_throws_incomplete_payload_exception(): void
    {
        $cases = [
            'object without items' => ['foo' => 'bar'],
            'items not array' => ['items' => 'invalid'],
        ];

        foreach ($cases as $label => $payload) {
            Cache::flush();
            $history = [];
            [$adapter] = $this->makeAdapter([new Response(200, [], json_encode($payload))], $history);

            try {
                $adapter->getImage(10, 5, ImageTail::ORIGINAL);
                self::fail('Expected RuntimeException for ' . $label);
            } catch (\RuntimeException $e) {
                self::assertSame('Incomplete product images payload: 10', $e->getMessage(), $label);
            }
        }
    }

    public function test_missing_or_empty_url_for_requested_tail_returns_null(): void
    {
        $cases = [
            'missing imageUrl' => [
                'item' => [
                    'imageId' => 5,
                    'thumbnailUrl' => 'https://img/5-xs.jpg',
                ],
                'tail' => ImageTail::ORIGINAL,
            ],
            'empty imageUrl' => [
                'item' => [
                    'imageId' => 5,
                    'imageUrl' => '',
                    'thumbnailUrl' => 'https://img/5-xs.jpg',
                ],
                'tail' => ImageTail::ORIGINAL,
            ],
            'whitespace imageUrl' => [
                'item' => [
                    'imageId' => 5,
                    'imageUrl' => '   ',
                ],
                'tail' => ImageTail::LARGE,
            ],
            'missing thumbnailUrl' => [
                'item' => [
                    'imageId' => 5,
                    'imageUrl' => 'https://img/5.jpg',
                ],
                'tail' => ImageTail::THUMBNAIL,
            ],
            'empty thumbnailUrl' => [
                'item' => [
                    'imageId' => 5,
                    'imageUrl' => 'https://img/5.jpg',
                    'thumbnailUrl' => '',
                ],
                'tail' => ImageTail::SMALL,
            ],
        ];

        foreach ($cases as $label => $case) {
            Cache::flush();
            $history = [];
            [$adapter] = $this->makeAdapter([new Response(200, [], json_encode([$case['item']]))], $history);

            self::assertNull($adapter->getImage(10, 5, $case['tail']), $label);
        }
    }

    public function test_supports_only_product_images_list(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);

        self::assertTrue($adapter->supports(AdminApiOperation::ProductImagesList));
        self::assertFalse($adapter->supports(AdminApiOperation::ProductsGet));
    }

    public function test_execute_returns_response_and_calls_expected_endpoint(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([$this->collectionResponse()], $history);

        $response = $adapter->execute(AdminApiOperation::ProductImagesList, ['productId' => 10]);

        self::assertInstanceOf(AdminApiResponse::class, $response);
        self::assertSame(200, $response->statusCode());
        self::assertCount(1, $history);
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame('https://shop.test/admin-api/products/10/images', (string) $history[0]['request']->getUri());
    }

    public function test_execute_rejects_invalid_product_id(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);

        $invalid = [
            [],
            ['productId' => 0],
            ['productId' => -1],
            ['productId' => 'abc'],
            ['productId' => 1.5],
            ['productId' => null],
        ];
        foreach ($invalid as $parameters) {
            try {
                $adapter->execute(AdminApiOperation::ProductImagesList, $parameters);
                self::fail('Expected InvalidArgumentException for ' . json_encode($parameters));
            } catch (\InvalidArgumentException $e) {
                self::assertSame('productId must be a positive integer', $e->getMessage());
            }
        }
        self::assertCount(0, $history);
    }

    public function test_execute_rejects_unsupported_operation(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);

        try {
            $adapter->execute(AdminApiOperation::ProductsGet, ['productId' => 10]);
            self::fail('Expected AdminApiException');
        } catch (AdminApiException $e) {
            self::assertSame('products.get', $e->safeContext()['operation'] ?? null);
        }
        self::assertCount(0, $history);
    }
}
