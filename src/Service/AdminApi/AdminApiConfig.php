<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

use Illuminate\Support\Facades\Log;

/**
 * Immutable configuration for the PrestaShop 9.2 Admin API (OAuth2 client_credentials).
 *
 * baseUrl is the store base URL (e.g. https://host); the client composes /admin-api.
 * Secrets never appear in cache keys, logs or debug output.
 */
final class AdminApiConfig
{
    /** @var list<string> normalized (trim/lowercase, no empties) operation keys */
    private readonly array $enabledOperations;

    /**
     * @param array<int, string> $enabledOperations
     *
     * @throws AdminApiConfigurationException on invalid values (never on missing values:
     *                                        an empty config is simply not configured).
     */
    public function __construct(
        private readonly string $baseUrl = '',
        private readonly string $clientId = '',
        private readonly string $clientSecret = '',
        private readonly string $scope = '',
        private readonly string $locale = 'it-IT',
        private readonly ?int $shopId = null,
        private readonly int $timeoutSeconds = 30,
        private readonly int $connectTimeoutSeconds = 5,
        array $enabledOperations = [],
    ) {
        if ($this->baseUrl !== '') {
            $parts = parse_url($this->baseUrl);
            if (!is_array($parts)
                || ($parts['scheme'] ?? '') !== 'https'
                || empty($parts['host'])
                || isset($parts['user']) || isset($parts['pass'])
                || isset($parts['query']) || isset($parts['fragment'])
            ) {
                throw new AdminApiConfigurationException('PS_ADMIN_API_BASE_URL must be an HTTPS store URL without userinfo, query or fragment.');
            }
        }
        if ($this->timeoutSeconds <= 0 || $this->connectTimeoutSeconds <= 0) {
            throw new AdminApiConfigurationException('Admin API timeouts must be positive integers.');
        }
        $normalized = [];
        foreach ($enabledOperations as $operation) {
            $operation = strtolower(trim($operation));
            if ($operation !== '') {
                $normalized[] = $operation;
            }
        }
        $this->enabledOperations = array_values(array_unique($normalized));
    }

    /**
     * Reads PS_ADMIN_API_* environment variables.
     *
     * Missing or invalid values never break application boot: the config degrades to
     * non-configured, so TransportSelector stays fail-closed on the legacy transport.
     */
    public static function fromEnvironment(): self
    {
        $shopId = trim((string) env('PS_ADMIN_API_SHOP_ID', ''));
        try {
            return new self(
                baseUrl: trim((string) env('PS_ADMIN_API_BASE_URL', '')),
                clientId: trim((string) env('PS_ADMIN_API_CLIENT_ID', '')),
                clientSecret: (string) env('PS_ADMIN_API_CLIENT_SECRET', ''),
                scope: trim((string) env('PS_ADMIN_API_SCOPE', '')),
                locale: trim((string) env('PS_ADMIN_API_LOCALE', 'it-IT')) ?: 'it-IT',
                shopId: $shopId !== '' ? (int) $shopId : null,
                timeoutSeconds: self::positiveInt(env('PS_ADMIN_API_TIMEOUT', 30), 30),
                connectTimeoutSeconds: self::positiveInt(env('PS_ADMIN_API_CONNECT_TIMEOUT', 5), 5),
                enabledOperations: explode(',', (string) env('PS_ADMIN_API_ENABLED_OPERATIONS', '')),
            );
        } catch (AdminApiConfigurationException $e) {
            Log::warning('Invalid Admin API configuration, keeping legacy transport', ['reason' => $e->getMessage()]);
            return new self();
        }
    }

    private static function positiveInt(mixed $value, int $default): int
    {
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        return is_int($parsed) && $parsed > 0 ? $parsed : $default;
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl !== '' && $this->clientId !== '' && $this->clientSecret !== '' && $this->scope !== '';
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function clientId(): string
    {
        return $this->clientId;
    }

    public function clientSecret(): string
    {
        return $this->clientSecret;
    }

    public function scope(): string
    {
        return $this->scope;
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function shopId(): ?int
    {
        return $this->shopId;
    }

    public function timeoutSeconds(): int
    {
        return $this->timeoutSeconds;
    }

    public function connectTimeoutSeconds(): int
    {
        return $this->connectTimeoutSeconds;
    }

    /** @return list<string> */
    public function enabledOperations(): array
    {
        return $this->enabledOperations;
    }

    public function adminApiUrl(string $path): string
    {
        return rtrim($this->baseUrl, '/') . '/admin-api' . '/' . ltrim($path, '/');
    }

    public function tokenUrl(): string
    {
        return $this->adminApiUrl('access_token');
    }

    /** Stable cache context: never includes the client secret or any token. */
    public function cacheContext(): string
    {
        return hash('sha256', $this->baseUrl . '|' . ($this->shopId ?? '') . '|' . $this->locale . '|' . $this->scope);
    }

    /** Safe debug representation; the client secret is always redacted. */
    public function redacted(): array
    {
        return [
            'baseUrl' => $this->baseUrl,
            'clientId' => $this->clientId,
            'clientSecret' => '[redacted]',
            'scope' => $this->scope,
            'locale' => $this->locale,
            'shopId' => $this->shopId,
            'timeoutSeconds' => $this->timeoutSeconds,
            'connectTimeoutSeconds' => $this->connectTimeoutSeconds,
            'enabledOperations' => $this->enabledOperations,
            'isConfigured' => $this->isConfigured(),
        ];
    }
}