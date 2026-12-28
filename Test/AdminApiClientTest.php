<?php
declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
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
use PS\Webservice\Service\AdminApi\AdminApiConfigurationException;
use PS\Webservice\Service\AdminApi\AdminApiException;
use PS\Webservice\Service\AdminApi\AdminApiForbiddenException;
use PS\Webservice\Service\AdminApi\AdminApiResponse;

final class AdminApiClientTest extends TestCase
{
    protected function setUp(): void
    {
        $app = new Container();
        Facade::clearResolvedInstances();
        $app->instance('cache', new Repository(new ArrayStore()));
        $app->instance('log', new Psr\Log\NullLogger());
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    private function config(array $enabledOperations = ['products.get'], int $timeout = 30, int $connectTimeout = 5): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'category_read', 'it-IT', null, $timeout, $connectTimeout, $enabledOperations);
    }

    private function tokenResponse(string $token = 'tok-1'): Response
    {
        return new Response(200, [], json_encode(['access_token' => $token, 'expires_in' => 3600, 'scope' => 'category_read']));
    }

    /**
     * @param array<int, mixed> $responses
     * @param array<int, array<string, mixed>> $history
     * @return array{0: AdminApiClient, 1: Client}
     */
    private function makeClient(array $responses, array &$history, ?AdminApiConfig $config = null): array
    {
        $config ??= $this->config();
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($history));
        $http = new Client(['handler' => $handler]);
        $tokenManager = new AccessTokenManager($config, $http);
        return [new AdminApiClient($config, $http, $tokenManager), $http];
    }

    /** @param array<int, array<string, mixed>> $history @return list<array<string, mixed>> */
    private function apiHistory(array $history): array
    {
        return array_values(array_filter($history, static fn (array $entry): bool => $entry['request']->getMethod() !== 'POST'
            || !str_ends_with($entry['request']->getUri()->getPath(), '/admin-api/access_token')));
    }

    /** @param array<int, array<string, mixed>> $history @return list<array<string, mixed>> */
    private function tokenHistory(array $history): array
    {
        return array_values(array_filter($history, static fn (array $entry): bool => str_ends_with($entry['request']->getUri()->getPath(), '/admin-api/access_token')));
    }

    public function test_get_200_returns_response_with_headers_and_options(): void
    {
        $history = [];
        [$client] = $this->makeClient([
            $this->tokenResponse(),
            new Response(200, ['X-Test' => ['yes']], '{"id":1}'),
        ], $history, $this->config(timeout: 12, connectTimeout: 4));

        $response = $client->send('GET', '/products/1');

        self::assertInstanceOf(AdminApiResponse::class, $response);
        self::assertSame(200, $response->statusCode());
        self::assertSame('{"id":1}', $response->body());
        self::assertTrue($response->isSuccessful());
        self::assertFalse($response->failed());

        $api = $this->apiHistory($history);
        self::assertCount(1, $api);
        $request = $api[0]['request'];
        self::assertSame('https://shop.test/admin-api/products/1', (string) $request->getUri());
        self::assertSame('Bearer tok-1', $request->getHeaderLine('Authorization'));
        self::assertSame('application/json', $request->getHeaderLine('Accept'));

        $options = $api[0]['options'];
        self::assertFalse($options['allow_redirects']);
        self::assertSame(12, $options['timeout']);
        self::assertSame(4, $options['connect_timeout']);
    }

    public function test_404_returns_response_without_throwing(): void
    {
        $history = [];
        [$client] = $this->makeClient([$this->tokenResponse(), new Response(404, [], '')], $history);

        $response = $client->send('GET', '/products/999');

        self::assertSame(404, $response->statusCode());
        self::assertTrue($response->failed());
        self::assertFalse($response->isSuccessful());
    }

    public function test_500_returns_response_without_retry(): void
    {
        $history = [];
        [$client] = $this->makeClient([$this->tokenResponse(), new Response(500, [], 'error')], $history);

        $response = $client->send('GET', '/products/1');

        self::assertSame(500, $response->statusCode());
        self::assertTrue($response->failed());
        self::assertCount(1, $this->apiHistory($history));
        self::assertCount(1, $this->tokenHistory($history));
    }

    public function test_403_throws_forbidden_without_refresh_or_retry(): void
    {
        $history = [];
        [$client] = $this->makeClient([$this->tokenResponse(), new Response(403, [], 'forbidden')], $history);

        try {
            $client->send('GET', '/products/1?secret=x');
            self::fail('Expected AdminApiForbiddenException');
        } catch (AdminApiForbiddenException $e) {
            self::assertSame(403, $e->safeContext()['status'] ?? null);
            self::assertSame('/products/1', $e->safeContext()['path'] ?? null);
            self::assertCount(1, $this->apiHistory($history));
            self::assertCount(1, $this->tokenHistory($history));
        }
    }

    public function test_401_on_write_methods_throws_without_retry(): void
    {
        foreach (['POST', 'DELETE', 'PUT', 'PATCH'] as $method) {
            Cache::flush();
            $history = [];
            [$client] = $this->makeClient([$this->tokenResponse(), new Response(401, [], 'unauthorized')], $history);

            try {
                $client->send($method, '/products/1');
                self::fail('Expected AdminApiException for ' . $method);
            } catch (AdminApiForbiddenException $e) {
                self::fail('Wrong exception type for ' . $method);
            } catch (AdminApiException $e) {
                self::assertSame(401, $e->safeContext()['status'] ?? null);
                self::assertSame($method, $e->safeContext()['method'] ?? null);
                self::assertCount(1, $this->apiHistory($history));
                self::assertCount(1, $this->tokenHistory($history));
            }
        }
    }

    public function test_401_on_get_refreshes_token_and_retries_once(): void
    {
        $history = [];
        [$client] = $this->makeClient([
            $this->tokenResponse('tok-1'),
            new Response(401, [], 'expired'),
            $this->tokenResponse('tok-2'),
            new Response(200, [], '{"id":1}'),
        ], $history);

        $response = $client->send('GET', '/products/1');

        self::assertSame(200, $response->statusCode());
        self::assertCount(2, $this->apiHistory($history));
        self::assertCount(2, $this->tokenHistory($history));

        $api = $this->apiHistory($history);
        self::assertSame('Bearer tok-1', $api[0]['request']->getHeaderLine('Authorization'));
        self::assertSame('Bearer tok-2', $api[1]['request']->getHeaderLine('Authorization'));
    }

    public function test_401_on_get_after_refresh_throws_without_loop(): void
    {
        $history = [];
        [$client] = $this->makeClient([
            $this->tokenResponse('tok-1'),
            new Response(401, [], 'expired'),
            $this->tokenResponse('tok-2'),
            new Response(401, [], 'still unauthorized'),
        ], $history);

        try {
            $client->send('GET', '/products/1');
            self::fail('Expected AdminApiException');
        } catch (AdminApiException $e) {
            self::assertSame(401, $e->safeContext()['status'] ?? null);
            self::assertCount(2, $this->apiHistory($history));
            self::assertCount(2, $this->tokenHistory($history));
        }
    }

    public function test_network_error_throws_without_previous_or_retry(): void
    {
        $history = [];
        [$client] = $this->makeClient([
            $this->tokenResponse(),
            new ConnectException('timeout secret-xyz', new Request('GET', 'https://shop.test/admin-api/products/1')),
        ], $history);

        try {
            $client->send('GET', '/products/1');
            self::fail('Expected AdminApiException');
        } catch (AdminApiException $e) {
            self::assertNull($e->getPrevious());
            self::assertSame(ConnectException::class, $e->safeContext()['exception_type'] ?? null);
            self::assertStringNotContainsString('secret-xyz', $e->getMessage());
            self::assertStringNotContainsString('secret-xyz', json_encode($e->safeContext()));
            self::assertCount(1, $this->apiHistory($history));
            self::assertCount(1, $this->tokenHistory($history));
        }
    }

    public function test_query_option_is_sent_and_safe_path_strips_query(): void
    {
        $history = [];
        [$client] = $this->makeClient([
            $this->tokenResponse(),
            new Response(403, [], 'forbidden'),
        ], $history);

        try {
            $client->send('GET', 'products?secret=x', ['query' => ['filters' => ['enabled' => 1], 'page' => 2]]);
            self::fail('Expected AdminApiForbiddenException');
        } catch (AdminApiForbiddenException $e) {
            self::assertSame('products', $e->safeContext()['path'] ?? null);
            self::assertStringNotContainsString('secret', json_encode($e->safeContext()));
        }

        $api = $this->apiHistory($history);
        self::assertCount(1, $api);
        parse_str($api[0]['request']->getUri()->getQuery(), $query);
        self::assertSame('2', $query['page'] ?? null);
        self::assertSame('1', $query['filters']['enabled'] ?? null);
    }

    public function test_custom_headers_are_merged_but_auth_and_accept_cannot_be_overridden(): void
    {
        $history = [];
        [$client] = $this->makeClient([
            $this->tokenResponse(),
            new Response(200, [], '{}'),
        ], $history);

        $client->send('GET', '/products/1', ['headers' => ['X-Custom' => 'yes', 'Authorization' => 'Evil', 'Accept' => 'text/plain']]);

        $api = $this->apiHistory($history);
        $request = $api[0]['request'];
        self::assertSame('yes', $request->getHeaderLine('X-Custom'));
        self::assertSame('Bearer tok-1', $request->getHeaderLine('Authorization'));
        self::assertSame('application/json', $request->getHeaderLine('Accept'));
    }

    public function test_json_option_sends_json_body_and_content_type(): void
    {
        $history = [];
        [$client] = $this->makeClient([$this->tokenResponse(), new Response(201, [], '{}')], $history);

        $client->send('POST', '/products', ['json' => ['name' => 'Cane']]);

        $api = $this->apiHistory($history);
        $request = $api[0]['request'];
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame(['name' => 'Cane'], json_decode((string) $request->getBody(), true));
    }

    public function test_multipart_uses_boundary_content_type(): void
    {
        $history = [];
        [$client] = $this->makeClient([$this->tokenResponse(), new Response(201, [], '{}')], $history);

        $client->send('POST', '/product_images', ['multipart' => [
            ['name' => 'image', 'contents' => 'fake-binary', 'filename' => 'a.jpg'],
        ]]);

        $api = $this->apiHistory($history);
        $request = $api[0]['request'];
        $contentType = $request->getHeaderLine('Content-Type');
        self::assertStringStartsWith('multipart/form-data; boundary=', $contentType);
        self::assertNotSame('application/json', $contentType);
        $boundary = substr($contentType, strlen('multipart/form-data; boundary='));
        self::assertStringContainsString($boundary, (string) $request->getBody());
    }

    public function test_unconfigured_client_throws_configuration_exception(): void
    {
        $history = [];
        [$client] = $this->makeClient([], $history, new AdminApiConfig());

        $this->expectException(AdminApiConfigurationException::class);
        $client->send('GET', '/products/1');
    }
}
