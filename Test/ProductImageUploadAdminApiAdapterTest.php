<?php
declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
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
use PS\Webservice\Service\AdminApi\ProductImageUploadAdminApiAdapter;

final class ProductImageUploadAdminApiAdapterTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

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
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        Cache::flush();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    private function config(array $enabledOperations = ['product_images.upload']): AdminApiConfig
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
     * @return array{0: ProductImageUploadAdminApiAdapter, 1: AdminApiClient}
     */
    private function makeAdapter(array $responses, array &$history, ?AdminApiConfig $config = null): array
    {
        $config ??= $this->config();
        $this->primeToken();
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::mapRequest(static function (\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\RequestInterface {
            if (str_starts_with($request->getHeaderLine('Content-Type'), 'multipart/form-data')) {
                return $request->withBody(Utils::streamFor((string) $request->getBody()));
            }
            return $request;
        }));
        $handler->push(Middleware::history($history));
        $http = new Client(['handler' => $handler]);
        $tokenManager = new AccessTokenManager($config, $http);
        $client = new AdminApiClient($config, $http, $tokenManager);
        return [new ProductImageUploadAdminApiAdapter($client), $client];
    }

    private function tempImage(string $content = "\xFF\xD8\xFFjpeg-binary"): string
    {
        $path = tempnam(sys_get_temp_dir(), 'dz155_img_');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;
        return $path;
    }

    public function test_upload_posts_multipart_to_product_images(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([new Response(201, [], '{"imageId":5}')], $history);
        $path = $this->tempImage("\xFF\xD8\xFFhello-image");

        $response = $adapter->upload(10, $path, 'product_10.jpg', 'image/jpeg');

        self::assertInstanceOf(AdminApiResponse::class, $response);
        self::assertSame(201, $response->statusCode());
        self::assertTrue($response->isSuccessful());
        self::assertSame(['imageId' => 5], $response->json());
        self::assertCount(1, $history);

        $request = $history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://shop.test/admin-api/products/10/images', (string) $request->getUri());
        self::assertSame('Bearer tok-1', $request->getHeaderLine('Authorization'));

        $contentType = $request->getHeaderLine('Content-Type');
        self::assertStringStartsWith('multipart/form-data; boundary=', $contentType);
        self::assertNotSame('application/json', $contentType);
        $boundary = substr($contentType, strlen('multipart/form-data; boundary='));
        self::assertNotSame('', $boundary);

        $body = (string) $request->getBody();
        self::assertStringContainsString($boundary, $body);
        self::assertStringContainsString('name="image"', $body);
        self::assertStringContainsString('filename="product_10.jpg"', $body);
        self::assertStringContainsString('Content-Type: image/jpeg', $body);
        self::assertStringContainsString("\xFF\xD8\xFFhello-image", $body);
    }

    public function test_execute_accepts_path_filename_content_type_and_supports_only_upload(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([new Response(201, [], '{"imageId":5}')], $history);
        $path = $this->tempImage('png-binary-data');

        self::assertTrue($adapter->supports(AdminApiOperation::ProductImagesUpload));
        self::assertFalse($adapter->supports(AdminApiOperation::ProductsGet));

        $response = $adapter->execute(AdminApiOperation::ProductImagesUpload, [
            'productId' => 10,
            'path' => $path,
            'filename' => 'product_10.png',
            'contentType' => 'image/png',
        ]);

        self::assertSame(201, $response->statusCode());
        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://shop.test/admin-api/products/10/images', (string) $request->getUri());
        $contentType = $request->getHeaderLine('Content-Type');
        self::assertStringStartsWith('multipart/form-data; boundary=', $contentType);
        $body = (string) $request->getBody();
        self::assertStringContainsString('name="image"', $body);
        self::assertStringContainsString('filename="product_10.png"', $body);
        self::assertStringContainsString('Content-Type: image/png', $body);
        self::assertStringContainsString('png-binary-data', $body);
    }

    public function test_execute_rejects_unsupported_operation(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);
        $path = $this->tempImage();

        try {
            $adapter->execute(AdminApiOperation::ProductsGet, [
                'productId' => 10,
                'path' => $path,
                'filename' => 'product_10.jpg',
            ]);
            self::fail('Expected AdminApiException');
        } catch (AdminApiException $e) {
            self::assertSame('products.get', $e->safeContext()['operation'] ?? null);
        }
        self::assertCount(0, $history);
    }

    public function test_execute_rejects_invalid_product_id(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);
        $path = $this->tempImage();

        $cases = [
            'missing' => [],
            'zero' => ['productId' => 0],
            'negative' => ['productId' => -5],
            'float' => ['productId' => 1.5],
            'string' => ['productId' => 'abc'],
            'bool' => ['productId' => true],
        ];

        foreach ($cases as $label => $extra) {
            try {
                $adapter->execute(AdminApiOperation::ProductImagesUpload, $extra + [
                    'path' => $path,
                    'filename' => 'product_10.jpg',
                ]);
                self::fail('Expected InvalidArgumentException for ' . $label);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('productId', $e->getMessage());
            }
        }
        self::assertCount(0, $history);
    }

    public function test_execute_rejects_missing_file_or_empty_filename(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([], $history);
        $path = $this->tempImage();

        $cases = [
            'missing path' => ['path' => sys_get_temp_dir() . '/dz155-does-not-exist-' . uniqid('', true) . '.jpg', 'filename' => 'product_10.jpg'],
            'empty filename' => ['path' => $path, 'filename' => ''],
            'missing filename' => ['path' => $path],
        ];

        foreach ($cases as $label => $params) {
            try {
                $adapter->execute(AdminApiOperation::ProductImagesUpload, ['productId' => 10] + $params);
                self::fail('Expected InvalidArgumentException for ' . $label);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('image path', $e->getMessage());
            }
        }
        self::assertCount(0, $history);
    }

    public function test_401_on_post_throws_without_retry_or_refresh(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([new Response(401, [], 'unauthorized')], $history);
        $path = $this->tempImage();

        try {
            $adapter->upload(10, $path, 'product_10.jpg', 'image/jpeg');
            self::fail('Expected AdminApiException');
        } catch (AdminApiForbiddenException $e) {
            self::fail('Wrong exception type');
        } catch (AdminApiException $e) {
            self::assertSame(401, $e->safeContext()['status'] ?? null);
            self::assertSame('POST', $e->safeContext()['method'] ?? null);
        }
        self::assertCount(1, $history);
        self::assertSame('POST', $history[0]['request']->getMethod());
    }

    public function test_403_throws_forbidden_without_retry(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([new Response(403, [], 'forbidden')], $history);
        $path = $this->tempImage();

        try {
            $adapter->upload(10, $path, 'product_10.jpg', 'image/jpeg');
            self::fail('Expected AdminApiForbiddenException');
        } catch (AdminApiForbiddenException $e) {
            self::assertSame(403, $e->safeContext()['status'] ?? null);
        }
        self::assertCount(1, $history);
    }

    public function test_404_returns_response_without_throwing(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([new Response(404, [], '')], $history);
        $path = $this->tempImage();

        $response = $adapter->upload(10, $path, 'product_10.jpg', 'image/jpeg');

        self::assertSame(404, $response->statusCode());
        self::assertFalse($response->isSuccessful());
        self::assertTrue($response->failed());
        self::assertCount(1, $history);
    }

    public function test_422_returns_response_without_throwing(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([new Response(422, [], '{"message":"invalid image"}')], $history);
        $path = $this->tempImage();

        $response = $adapter->upload(10, $path, 'product_10.jpg', 'image/jpeg');

        self::assertSame(422, $response->statusCode());
        self::assertFalse($response->isSuccessful());
        self::assertTrue($response->failed());
        self::assertCount(1, $history);
    }

    public function test_upload_keeps_original_file_on_disk(): void
    {
        $history = [];
        [$adapter] = $this->makeAdapter([new Response(201, [], '{"imageId":5}')], $history);
        $path = $this->tempImage('keep-me');

        $adapter->upload(10, $path, 'product_10.jpg', 'image/jpeg');

        self::assertFileExists($path);
        self::assertSame('keep-me', file_get_contents($path));
    }
}
