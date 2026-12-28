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
use PS\Webservice\Service\AdminApi\AdminApiOperation;
use PS\Webservice\Service\AdminApi\ProductImageUploadAdminApiAdapter;
use PS\Webservice\Service\AdminApi\TransportSelector;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\PrestashopConnectorException;
use PS\Webservice\Service\PS\PrestashopService;
use PS\Webservice\Service\PS\Product;

final class ProductUploadImageMigrationTest extends TestCase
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
     * @return array{0: ProductImageUploadAdminApiAdapter, 1: TransportSelector}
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
        return [new ProductImageUploadAdminApiAdapter($client), new TransportSelector($config)];
    }

    /**
     * @return array{0: Product, 1: string, 2: HttpServiceInterface}
     */
    private function makeProduct(
        ProductImageUploadAdminApiAdapter $adapter,
        TransportSelector $selector,
        HttpServiceInterface $legacyHttp,
    ): array {
        $tempFile = tempnam(sys_get_temp_dir(), 'dz155_mig_');
        self::assertIsString($tempFile);
        file_put_contents($tempFile, 'img');

        $product = new class($legacyHttp, $selector, null, $adapter) extends Product {
            public string $stubPath = '';

            protected function downloadProductImage(string $imageUrl): array
            {
                return ['path' => $this->stubPath, 'extension' => 'jpg', 'mimeType' => 'image/jpeg'];
            }
        };
        $product->stubPath = $tempFile;

        return [$product, $tempFile, $legacyHttp];
    }

    public function test_enabled_selector_uploads_via_admin_api_without_legacy_http(): void
    {
        $history = [];
        [$adapter, $selector] = $this->makeAdapter([new Response(201, [], '{"imageId":5}')], $history);
        self::assertTrue($selector->usesAdminApi(AdminApiOperation::ProductImagesUpload));

        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects(self::never())->method('setUrl');
        $http->expects(self::never())->method('invoke');
        $http->expects(self::never())->method('setMultipartData');

        [$product, $tempFile] = $this->makeProduct($adapter, $selector, $http);
        self::assertFileExists($tempFile);
        $before = Product::revisionFor(['product:10']);

        try {
            self::assertTrue($product->uploadProductImage(10, 'https://remote/x.jpg'));
            self::assertFileDoesNotExist($tempFile);
        } finally {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
        }

        $after = Product::revisionFor(['product:10']);
        self::assertNotSame($before, $after);

        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://shop.test/admin-api/products/10/images', (string) $request->getUri());
        self::assertStringStartsWith('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));
        $body = (string) $request->getBody();
        self::assertStringContainsString('name="image"', $body);
        self::assertStringContainsString('filename="product_10.jpg"', $body);
        self::assertStringContainsString('img', $body);
    }

    public function test_422_throws_connector_exception_cleans_file_and_keeps_revision(): void
    {
        $history = [];
        [$adapter, $selector] = $this->makeAdapter([new Response(422, [], '{"message":"bad image"}')], $history);

        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects(self::never())->method('setUrl');
        $http->expects(self::never())->method('invoke');

        [$product, $tempFile] = $this->makeProduct($adapter, $selector, $http);
        $before = Product::revisionFor(['product:10']);

        try {
            $product->uploadProductImage(10, 'https://remote/x.jpg');
            self::fail('Expected PrestashopConnectorException');
        } catch (PrestashopConnectorException $e) {
            self::assertSame(424, $e->getCode());
            self::assertFileDoesNotExist($tempFile);
        } finally {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
        }

        self::assertSame($before, Product::revisionFor(['product:10']));
        self::assertCount(1, $history);
        self::assertSame('POST', $history[0]['request']->getMethod());
    }

    public function test_401_and_403_throw_connector_exception_with_single_request_and_cleanup(): void
    {
        foreach ([401, 403] as $status) {
            Cache::flush();
            $history = [];
            [$adapter, $selector] = $this->makeAdapter([new Response($status, [], 'denied')], $history);

            $http = $this->createMock(HttpServiceInterface::class);
            $http->expects(self::never())->method('setUrl');
            $http->expects(self::never())->method('invoke');

            [$product, $tempFile] = $this->makeProduct($adapter, $selector, $http);
            $before = Product::revisionFor(['product:10']);

            try {
                $product->uploadProductImage(10, 'https://remote/x.jpg');
                self::fail('Expected PrestashopConnectorException for ' . $status);
            } catch (PrestashopConnectorException $e) {
                self::assertSame(424, $e->getCode());
                self::assertFileDoesNotExist($tempFile);
            } finally {
                if (is_file($tempFile)) {
                    @unlink($tempFile);
                }
            }

            self::assertSame($before, Product::revisionFor(['product:10']));
            self::assertCount(1, $history, 'Expected exactly one API request for status ' . $status);
        }
    }

    public function test_legacy_constructor_still_works_and_download_method_exists(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $service = new PrestashopService($http);
        self::assertInstanceOf(PrestashopService::class, $service);

        $product = new Product($http);
        self::assertInstanceOf(Product::class, $product);

        $method = new ReflectionMethod(Product::class, 'downloadProductImage');
        self::assertTrue($method->isProtected());
        self::assertSame(1, $method->getNumberOfParameters());
    }

    public function test_disabled_selector_does_not_choose_admin_api(): void
    {
        $history = [];
        $config = $this->config([]);
        [$adapter, $selector] = $this->makeAdapter([], $history, $config);

        self::assertFalse($selector->usesAdminApi(AdminApiOperation::ProductImagesUpload));
    }
}
