<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * OAuth2 client_credentials token lifecycle with a shared cache.
 *
 * Uses plain Cache get/put/forget/lock (no tags: the FileStore does not support them),
 * following the locking convention of Product::cachedProductData.
 * Cache keys never contain the client secret or the token itself.
 */
final class AccessTokenManager
{
    private const REFRESH_MARGIN_SECONDS = 60;
    private const LOCK_SECONDS = 30;

    private readonly \Closure $clock;

    /** @param null|callable(): \DateTimeImmutable $clock injectable for tests */
    public function __construct(
        private readonly AdminApiConfig $config,
        private readonly ClientInterface $client,
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null
            ? \Closure::fromCallable($clock)
            : static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    public function getToken(): AccessToken
    {
        $this->assertConfigured();
        $now = ($this->clock)();

        $cached = $this->fromCache($now);
        if ($cached !== null) {
            return $cached;
        }

        $lock = Cache::lock($this->lockKey(), self::LOCK_SECONDS);
        $deadline = microtime(true) + self::LOCK_SECONDS;
        while (!$lock->acquire()) {
            if (microtime(true) >= $deadline) {
                throw new LockTimeoutException();
            }
            usleep(100000);
        }
        try {
            // Double-check: another process may have refreshed while we waited.
            $cached = $this->fromCache(($this->clock)());
            if ($cached !== null) {
                return $cached;
            }
            return $this->requestToken();
        } finally {
            $lock->release();
        }
    }

    /**
     * Compare-and-forget: drops the cached token only if it matches the one that
     * was actually used, so a concurrently refreshed token is never discarded.
     */
    public function invalidate(AccessToken|string $usedToken): void
    {
        $used = $usedToken instanceof AccessToken ? $usedToken->token() : $usedToken;
        $cached = Cache::get($this->cacheKey());
        if (is_array($cached) && isset($cached['token']) && is_string($cached['token']) && $cached['token'] === $used) {
            Cache::forget($this->cacheKey());
            Log::debug('Admin API token invalidated', ['context' => $this->config->cacheContext()]);
        }
    }

    private function assertConfigured(): void
    {
        if (!$this->config->isConfigured()) {
            throw new AdminApiConfigurationException('Admin API is not configured: set PS_ADMIN_API_BASE_URL, PS_ADMIN_API_CLIENT_ID, PS_ADMIN_API_CLIENT_SECRET and PS_ADMIN_API_SCOPE.');
        }
    }

    private function fromCache(\DateTimeImmutable $now): ?AccessToken
    {
        $cached = Cache::get($this->cacheKey());
        if (!is_array($cached)
            || !isset($cached['token'], $cached['expiresAt'], $cached['refreshAt'], $cached['scope'])
            || !is_string($cached['token']) || $cached['token'] === ''
            || !is_int($cached['expiresAt']) || !is_int($cached['refreshAt'])
            || !is_string($cached['scope'])
        ) {
            return null;
        }
        if ($now->getTimestamp() >= $cached['refreshAt'] || $now->getTimestamp() >= $cached['expiresAt']) {
            return null;
        }
        return new AccessToken($cached['token'], (new \DateTimeImmutable())->setTimestamp($cached['expiresAt']), $cached['scope']);
    }

    private function requestToken(): AccessToken
    {
        $now = ($this->clock)();
        try {
            $response = $this->client->request('POST', $this->config->tokenUrl(), [
                'form_params' => [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->config->clientId(),
                    'client_secret' => $this->config->clientSecret(),
                    'scope' => $this->config->scope(),
                ],
                'headers' => ['Accept' => 'application/json'],
                'allow_redirects' => false,
                'verify' => true,
                'http_errors' => false,
                'timeout' => $this->config->timeoutSeconds(),
                'connect_timeout' => $this->config->connectTimeoutSeconds(),
            ]);
        } catch (TransferException $e) {
            Log::error('Admin API token request failed', ['exception_type' => $e::class, 'path' => '/admin-api/access_token']);
            // Never attach the previous Guzzle exception: it may carry the form body (client_secret).
            throw new AdminApiException('Admin API token request failed', [
                'exception_type' => $e::class,
                'path' => '/admin-api/access_token',
            ]);
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            Log::error('Admin API token endpoint returned an error', ['status' => $status, 'path' => '/admin-api/access_token']);
            throw new AdminApiException('Admin API token endpoint returned an error', ['status' => $status, 'path' => '/admin-api/access_token']);
        }

        $payload = json_decode((string) $response->getBody(), true);
        if (!is_array($payload)
            || !isset($payload['access_token'], $payload['expires_in'])
            || !is_string($payload['access_token']) || $payload['access_token'] === ''
            || !is_int($payload['expires_in']) || $payload['expires_in'] <= 0
        ) {
            Log::error('Admin API token response is invalid', ['status' => $status, 'path' => '/admin-api/access_token']);
            throw new AdminApiException('Invalid token response from Admin API', ['status' => $status, 'path' => '/admin-api/access_token']);
        }

        $expiresIn = $payload['expires_in'];
        $margin = min(self::REFRESH_MARGIN_SECONDS, intdiv($expiresIn, 10));
        $expiresAt = $now->modify('+' . $expiresIn . ' seconds');
        $refreshAt = $expiresAt->getTimestamp() - $margin;
        $scope = isset($payload['scope']) && is_string($payload['scope']) ? $payload['scope'] : $this->config->scope();
        $token = new AccessToken($payload['access_token'], $expiresAt, $scope);

        Cache::put($this->cacheKey(), [
            'token' => $payload['access_token'],
            'expiresAt' => $expiresAt->getTimestamp(),
            'refreshAt' => $refreshAt,
            'scope' => $scope,
        ], max(1, $refreshAt - $now->getTimestamp()));

        Log::debug('Admin API token refreshed', ['expires_in' => $payload['expires_in'], 'context' => $this->config->cacheContext()]);
        return $token;
    }

    /** Identity hash only: baseUrl, clientId, scope, locale, shopId — never the secret or a token. */
    private function identityHash(): string
    {
        return hash('sha256', $this->config->baseUrl() . '|' . $this->config->clientId() . '|' . $this->config->scope() . '|' . $this->config->locale() . '|' . ($this->config->shopId() ?? ''));
    }

    private function cacheKey(): string
    {
        return 'ps-admin-api:token:' . $this->identityHash();
    }

    private function lockKey(): string
    {
        return 'ps-admin-api:token-lock:' . $this->identityHash();
    }
}