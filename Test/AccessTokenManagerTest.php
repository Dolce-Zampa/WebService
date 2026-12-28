<?php
declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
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
use PS\Webservice\Service\AdminApi\AccessToken;
use PS\Webservice\Service\AdminApi\AccessTokenManager;
use PS\Webservice\Service\AdminApi\AdminApiConfig;
use PS\Webservice\Service\AdminApi\AdminApiConfigurationException;
use PS\Webservice\Service\AdminApi\AdminApiException;

final class AccessTokenManagerTest extends TestCase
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

    private function config(): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'secret-xyz', 'category_read');
    }

    private function cacheKey(): string
    {
        return 'ps-admin-api:token:' . hash('sha256', 'https://shop.test|cid|category_read|it-IT|');
    }

    /** @param array<int, mixed> $responses */
    private function mockClient(array $responses, array &$history): Client
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($history));
        return new Client(['handler' => $handler]);
    }

    public function test_get_token_requests_token_endpoint_and_caches_result(): void
    {
        $history = [];
        $client = $this->mockClient([
            new Response(200, [], json_encode(['access_token' => 'tok-1', 'expires_in' => 3600, 'scope' => 'category_read'])),
        ], $history);
        $manager = new AccessTokenManager($this->config(), $client);

        $token = $manager->getToken();
        self::assertSame('tok-1', $token->token());
        self::assertSame('category_read', $token->scope);
        self::assertCount(1, $history);

        $request = $history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://shop.test/admin-api/access_token', (string) $request->getUri());
        parse_str((string) $request->getBody(), $form);
        self::assertSame('client_credentials', $form['grant_type'] ?? null);
        self::assertSame('cid', $form['client_id'] ?? null);
        self::assertSame('secret-xyz', $form['client_secret'] ?? null);
        self::assertSame('category_read', $form['scope'] ?? null);

        $second = $manager->getToken();
        self::assertSame('tok-1', $second->token());
        self::assertCount(1, $history, 'second getToken must use the cache');

        $key = $this->cacheKey();
        self::assertStringNotContainsString('secret-xyz', $key);
        self::assertStringNotContainsString('tok-1', $key);
        $cached = Cache::get($key);
        self::assertIsArray($cached);
        self::assertSame('tok-1', $cached['token']);
    }

    public function test_refresh_margin_and_expiry(): void
    {
        $now = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $clock = static function () use (&$now): DateTimeImmutable {
            return $now;
        };
        $history = [];
        $client = $this->mockClient([
            new Response(200, [], json_encode(['access_token' => 'tok-1', 'expires_in' => 100, 'scope' => 'category_read'])),
            new Response(200, [], json_encode(['access_token' => 'tok-2', 'expires_in' => 100, 'scope' => 'category_read'])),
        ], $history);
        $manager = new AccessTokenManager($this->config(), $client, $clock);

        $manager->getToken();
        $cached = Cache::get($this->cacheKey());
        self::assertIsArray($cached);
        self::assertSame($now->getTimestamp() + 100, $cached['expiresAt']);
        self::assertSame($now->getTimestamp() + 90, $cached['refreshAt']);

        // Before refreshAt the cache is still used.
        $now = $now->modify('+85 seconds');
        self::assertSame('tok-1', $manager->getToken()->token());
        self::assertCount(1, $history);

        // At refreshAt (inside the margin) a new token is requested.
        $now = $now->modify('+5 seconds');
        self::assertSame('tok-2', $manager->getToken()->token());
        self::assertCount(2, $history);
    }

    public function test_small_expires_in_uses_proportional_margin_and_reuses_cache(): void
    {
        $now = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $clock = static function () use (&$now): DateTimeImmutable {
            return $now;
        };
        $history = [];
        $client = $this->mockClient([
            new Response(200, [], json_encode(['access_token' => 'tok-short', 'expires_in' => 30, 'scope' => 'category_read'])),
        ], $history);
        $manager = new AccessTokenManager($this->config(), $client, $clock);

        $manager->getToken();
        $cached = Cache::get($this->cacheKey());
        self::assertIsArray($cached);
        self::assertSame($now->getTimestamp() + 27, $cached['refreshAt']);

        $now = $now->modify('+5 seconds');
        self::assertSame('tok-short', $manager->getToken()->token());
        self::assertCount(1, $history);
    }

    public function test_token_endpoint_errors_throw_admin_api_exception_without_secrets(): void
    {
        foreach ([400, 500] as $status) {
            $history = [];
            $client = $this->mockClient([new Response($status, [], 'error body secret-xyz')], $history);
            $manager = new AccessTokenManager($this->config(), $client);

            try {
                $manager->getToken();
                self::fail('Expected AdminApiException');
            } catch (AdminApiException $e) {
                self::assertSame($status, $e->safeContext()['status'] ?? null);
                self::assertStringNotContainsString('secret-xyz', $e->getMessage());
                self::assertStringNotContainsString('secret-xyz', json_encode($e->safeContext()));
                self::assertStringNotContainsString('secret-xyz', json_encode($e->safeContext()));
            }
        }
    }

    public function test_invalid_token_payload_throws(): void
    {
        $payloads = [
            'not json',
            json_encode(['expires_in' => 3600]),
            json_encode(['access_token' => '', 'expires_in' => 3600]),
            json_encode(['access_token' => 'tok', 'expires_in' => 0]),
            json_encode(['access_token' => 'tok', 'expires_in' => '3600']),
            json_encode(['access_token' => 'tok']),
        ];
        foreach ($payloads as $payload) {
            $history = [];
            $client = $this->mockClient([new Response(200, [], $payload)], $history);
            $manager = new AccessTokenManager($this->config(), $client);
            try {
                $manager->getToken();
                self::fail('Expected AdminApiException for payload: ' . $payload);
            } catch (AdminApiException $e) {
                self::assertNotSame('', $e->getMessage());
                self::assertArrayNotHasKey('token', $e->safeContext());
            }
        }
    }

    public function test_network_error_throws_without_previous_or_secret(): void
    {
        $exceptions = [
            new ConnectException('connect failed', new Request('POST', 'https://shop.test/admin-api/access_token')),
            new RequestException('request failed', new Request('POST', 'https://shop.test/admin-api/access_token')),
        ];
        foreach ($exceptions as $exception) {
            $history = [];
            $client = $this->mockClient([$exception], $history);
            $manager = new AccessTokenManager($this->config(), $client);

            try {
                $manager->getToken();
                self::fail('Expected AdminApiException');
            } catch (AdminApiException $e) {
                self::assertNull($e->getPrevious());
                self::assertArrayHasKey('exception_type', $e->safeContext());
                self::assertSame($exception::class, $e->safeContext()['exception_type']);
                self::assertStringNotContainsString('secret-xyz', $e->getMessage());
                self::assertStringNotContainsString('secret-xyz', json_encode($e->safeContext()));
                self::assertStringNotContainsString('tok-', json_encode($e->safeContext()));
            }
        }
    }

    public function test_invalidate_only_removes_matching_cached_token(): void
    {
        $history = [];
        $client = $this->mockClient([
            new Response(200, [], json_encode(['access_token' => 'tok-1', 'expires_in' => 3600, 'scope' => 'category_read'])),
            new Response(200, [], json_encode(['access_token' => 'tok-2', 'expires_in' => 3600, 'scope' => 'category_read'])),
        ], $history);
        $manager = new AccessTokenManager($this->config(), $client);

        $manager->getToken();
        self::assertIsArray(Cache::get($this->cacheKey()));
        $manager->invalidate('other-token');
        self::assertIsArray(Cache::get($this->cacheKey()));
        $manager->invalidate('tok-1');
        self::assertNull(Cache::get($this->cacheKey()));

        $second = $manager->getToken();
        self::assertSame('tok-2', $second->token());
        $manager->invalidate('tok-1');
        self::assertIsArray(Cache::get($this->cacheKey()));
        $manager->invalidate(new AccessToken('tok-2', new DateTimeImmutable('+1 hour'), 'category_read'));
        self::assertNull(Cache::get($this->cacheKey()));
    }

    public function test_unconfigured_config_throws_configuration_exception(): void
    {
        $history = [];
        $client = $this->mockClient([], $history);
        $manager = new AccessTokenManager(new AdminApiConfig(), $client);

        $this->expectException(AdminApiConfigurationException::class);
        $manager->getToken();
    }
}
