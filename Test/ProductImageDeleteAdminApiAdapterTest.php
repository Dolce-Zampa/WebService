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
use PS\Webservice\Service\AdminApi\AccessTokenManager;
use PS\Webservice\Service\AdminApi\AdminApiClient;
use PS\Webservice\Service\AdminApi\AdminApiConfig;
use PS\Webservice\Service\AdminApi\AdminApiException;
use PS\Webservice\Service\AdminApi\AdminApiForbiddenException;
use PS\Webservice\Service\AdminApi\AdminApiOperation;
use PS\Webservice\Service\AdminApi\AdminApiResponse;
use PS\Webservice\Service\AdminApi\ProductImageDeleteAdminApiAdapter;

final class ProductImageDeleteAdminApiAdapterTest extends TestCase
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

    private function config(array $enabledOperations = ['product_images.delete']): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'product_write', 'it-IT', null, 30, 5, $enabledOperations);
    }

    private function primeToken(): void
    {
        $key = 'ps-admin-api:token:' . hash('sha256', 'https://shop.test|cid|product_write|it-IT|');
        Cache::put($key, [
            'token' => 'tok-1',
            'expiresAt' => time() + 3600,
            'refreshAt' => time() + 3000,
            'scope' => 'product_write',
        ], 3000);
    }

    /**
     * @param array<int, mixed> $responses
     * @param array<int, array<string, mixed>> $history
     * @return array{0: ProductImageDeleteAdminApiAdapter, 1: AdminApiConfig}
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
        return [new ProductImageDeleteAdminApiAdapter($client), $config];
    }

    private function collectionResponse(int ...$imageIds): Response
    {
        return new Response(200, [], json_encode([
            'items' => array_map(static fn (int $id): array => ['imageId' => $id], $imageIds),
        ]));
    }

    public function test_delete_image_verifies_collection_then_deletes_with_bearer_token(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->collectionResponse(5, 6),
            new Response(204, [], ''),
        ], $history);

        self::assertTrue($adapter->deleteImage(10, 5));

        self::assertCount(2, $history);
        $get = $history[0]['request'];
        self::assertSame('GET', $get->getMethod());
        self::assertSame('https://shop.test/admin-api/products/10/images', (string) $get->getUri());
        self::assertSame('Bearer tok-1', $get->getHeaderLine('Authorization'));

        $delete = $history[1]['request'];
        self::assertSame('DELETE', $delete->getMethod());
        self::assertSame('https://shop.test/admin-api/products/images/5', (string) $delete->getUri());
        self::assertSame('Bearer tok-1', $delete->getHeaderLine('Authorization'));
    }

    public function test_plain_list_collection_is_accepted(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(200, [], json_encode([['imageId' => 5], ['imageId' => 6]])),
            new Response(204, [], ''),
        ], $history);

        self::assertTrue($adapter->deleteImage(10, 5));
        self::assertCount(2, $history);
        self::assertSame('DELETE', $history[1]['request']->getMethod());
        self::assertSame('https://shop.test/admin-api/products/images/5', (string) $history[1]['request']->getUri());
    }

    public function test_image_not_in_collection_throws_without_delete(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->collectionResponse(6),
        ], $history);

        try {
            $adapter->deleteImage(10, 5);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Image does not belong to product: 5', $e->getMessage());
        }

        self::assertCount(1, $history);
        self::assertSame('GET', $history[0]['request']->getMethod());
    }

    public function test_collection_404_throws_without_delete(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(404, [], ''),
        ], $history);

        try {
            $adapter->deleteImage(10, 5);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to verify product image: 404', $e->getMessage());
        }

        self::assertCount(1, $history);
        self::assertSame('GET', $history[0]['request']->getMethod());
    }

    public function test_collection_500_throws_without_delete(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(500, [], 'error'),
        ], $history);

        try {
            $adapter->deleteImage(10, 5);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to verify product image: 500', $e->getMessage());
        }

        self::assertCount(1, $history);
        self::assertSame('GET', $history[0]['request']->getMethod());
    }

    public function test_delete_404_throws_with_status(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->collectionResponse(5),
            new Response(404, [], ''),
        ], $history);

        try {
            $adapter->deleteImage(10, 5);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to delete product image: 404', $e->getMessage());
        }
    }

    public function test_delete_500_throws_with_status(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->collectionResponse(5),
            new Response(500, [], 'error'),
        ], $history);

        try {
            $adapter->deleteImage(10, 5);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to delete product image: 500', $e->getMessage());
        }
    }

    public function test_delete_403_throws_forbidden_without_retry(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->collectionResponse(5),
            new Response(403, [], 'forbidden'),
        ], $history);

        try {
            $adapter->deleteImage(10, 5);
            self::fail('Expected AdminApiForbiddenException');
        } catch (AdminApiForbiddenException $e) {
            self::assertSame(403, $e->safeContext()['status'] ?? null);
        }

        self::assertCount(2, $history);
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame('DELETE', $history[1]['request']->getMethod());
    }

    public function test_delete_401_throws_without_retry(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->collectionResponse(5),
            new Response(401, [], 'unauthorized'),
        ], $history);

        try {
            $adapter->deleteImage(10, 5);
            self::fail('Expected AdminApiException');
        } catch (AdminApiForbiddenException $e) {
            self::fail('Wrong exception type');
        } catch (AdminApiException $e) {
            self::assertSame(401, $e->safeContext()['status'] ?? null);
        }

        $deletes = array_values(array_filter(
            $history,
            static fn (array $entry): bool => $entry['request']->getMethod() === 'DELETE'
        ));
        self::assertCount(1, $deletes);
    }

    public function test_delete_422_throws_runtime_exception(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->collectionResponse(5),
            new Response(422, [], 'unprocessable'),
        ], $history);

        $this->expectException(\RuntimeException::class);
        $adapter->deleteImage(10, 5);
    }

    public function test_invalid_ids_throw_without_requests(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);

        foreach ([[0, 5], [-1, 5], [10, 0], [10, -2]] as [$productId, $imageId]) {
            try {
                $adapter->deleteImage($productId, $imageId);
                self::fail("Expected InvalidArgumentException for {$productId}/{$imageId}");
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }

        self::assertCount(0, $history);
    }

    public function test_execute_rejects_invalid_image_id(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);

        $invalidParameters = [
            [],
            ['imageId' => 0],
            ['imageId' => -3],
            ['imageId' => 'abc'],
            ['imageId' => 1.5],
            ['imageId' => true],
            ['imageId' => []],
        ];
        foreach ($invalidParameters as $parameters) {
            try {
                $adapter->execute(AdminApiOperation::ProductImagesDelete, $parameters);
                self::fail('Expected InvalidArgumentException');
            } catch (\InvalidArgumentException $e) {
                self::assertSame('imageId must be a positive integer', $e->getMessage());
            }
        }

        self::assertCount(0, $history);
    }

    public function test_execute_deletes_raw_image_endpoint(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            new Response(204, [], ''),
        ], $history);

        $response = $adapter->execute(AdminApiOperation::ProductImagesDelete, ['imageId' => 5]);

        self::assertInstanceOf(AdminApiResponse::class, $response);
        self::assertTrue($response->isSuccessful());
        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('DELETE', $request->getMethod());
        self::assertSame('https://shop.test/admin-api/products/images/5', (string) $request->getUri());
    }

    public function test_supports_only_product_images_delete(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);

        self::assertTrue($adapter->supports(AdminApiOperation::ProductImagesDelete));
        self::assertFalse($adapter->supports(AdminApiOperation::ProductsGet));
    }

    public function test_execute_unsupported_operation_throws_admin_api_exception(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);

        $this->expectException(AdminApiException::class);
        $adapter->execute(AdminApiOperation::ProductsGet, ['imageId' => 5]);
    }

    public function test_collection_is_not_cached_between_calls(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([
            $this->collectionResponse(5),
            new Response(204, [], ''),
            $this->collectionResponse(5),
            new Response(204, [], ''),
        ], $history);

        self::assertTrue($adapter->deleteImage(10, 5));
        self::assertTrue($adapter->deleteImage(10, 5));

        $gets = array_values(array_filter(
            $history,
            static fn (array $entry): bool => $entry['request']->getMethod() === 'GET'
        ));
        self::assertCount(2, $gets);
        foreach ($gets as $entry) {
            self::assertSame('https://shop.test/admin-api/products/10/images', (string) $entry['request']->getUri());
        }
    }
}
