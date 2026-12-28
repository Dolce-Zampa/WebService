<?php
declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\AdminApi\AdminApiConfig;
use PS\Webservice\Service\AdminApi\AdminApiConfigurationException;

final class AdminApiConfigTest extends TestCase
{
    private const ENV_KEYS = [
        'PS_ADMIN_API_BASE_URL',
        'PS_ADMIN_API_CLIENT_ID',
        'PS_ADMIN_API_CLIENT_SECRET',
        'PS_ADMIN_API_SCOPE',
        'PS_ADMIN_API_LOCALE',
        'PS_ADMIN_API_SHOP_ID',
        'PS_ADMIN_API_TIMEOUT',
        'PS_ADMIN_API_CONNECT_TIMEOUT',
        'PS_ADMIN_API_ENABLED_OPERATIONS',
    ];

    /** @var array<string, string|false> */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        $app = new Container();
        Facade::clearResolvedInstances();
        $app->instance('cache', new Repository(new ArrayStore()));
        $app->instance('log', new Psr\Log\NullLogger());
        Facade::setFacadeApplication($app);

        $this->previousEnv = [];
        foreach (self::ENV_KEYS as $key) {
            $this->previousEnv[$key] = getenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previousEnv as $key => $value) {
            if ($value === false) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                putenv($key . '=' . $value);
            }
        }
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    private function setEnv(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }

    public function test_from_environment_without_values_is_not_configured_with_defaults(): void
    {
        $config = AdminApiConfig::fromEnvironment();

        self::assertFalse($config->isConfigured());
        self::assertSame(30, $config->timeoutSeconds());
        self::assertSame(5, $config->connectTimeoutSeconds());
        self::assertSame('it-IT', $config->locale());
        self::assertSame([], $config->enabledOperations());
        self::assertNull($config->shopId());
    }

    public function test_from_environment_reads_variables_and_normalizes_operations(): void
    {
        $this->setEnv('PS_ADMIN_API_BASE_URL', 'https://shop.test/');
        $this->setEnv('PS_ADMIN_API_CLIENT_ID', 'cid');
        $this->setEnv('PS_ADMIN_API_CLIENT_SECRET', 'sec');
        $this->setEnv('PS_ADMIN_API_SCOPE', 'category_read');
        $this->setEnv('PS_ADMIN_API_LOCALE', 'en-US');
        $this->setEnv('PS_ADMIN_API_SHOP_ID', '12');
        $this->setEnv('PS_ADMIN_API_TIMEOUT', '15');
        $this->setEnv('PS_ADMIN_API_CONNECT_TIMEOUT', '3');
        $this->setEnv('PS_ADMIN_API_ENABLED_OPERATIONS', ' Products.Get , categories.list,,PRODUCTS.GET');

        $config = AdminApiConfig::fromEnvironment();

        self::assertTrue($config->isConfigured());
        self::assertSame('en-US', $config->locale());
        self::assertSame(12, $config->shopId());
        self::assertSame(15, $config->timeoutSeconds());
        self::assertSame(3, $config->connectTimeoutSeconds());
        self::assertSame(['products.get', 'categories.list'], $config->enabledOperations());
    }

    public function test_from_environment_invalid_timeout_uses_default_without_throwing(): void
    {
        foreach (['', 'abc', '0', '-5'] as $invalid) {
            $this->setEnv('PS_ADMIN_API_TIMEOUT', $invalid);
            $this->setEnv('PS_ADMIN_API_CONNECT_TIMEOUT', $invalid);
            $config = AdminApiConfig::fromEnvironment();
            self::assertSame(30, $config->timeoutSeconds());
            self::assertSame(5, $config->connectTimeoutSeconds());
        }
    }

    public function test_from_environment_invalid_base_url_degrades_to_unconfigured(): void
    {
        $this->setEnv('PS_ADMIN_API_BASE_URL', 'http://shop.test');
        $this->setEnv('PS_ADMIN_API_CLIENT_ID', 'cid');
        $this->setEnv('PS_ADMIN_API_CLIENT_SECRET', 'sec');
        $this->setEnv('PS_ADMIN_API_SCOPE', 'category_read');

        $config = AdminApiConfig::fromEnvironment();

        self::assertFalse($config->isConfigured());
    }

    public function test_rejects_invalid_base_urls(): void
    {
        $invalid = [
            'http://shop.test',
            'https://user:pass@shop.test',
            'https://user@shop.test',
            'https://shop.test?x=1',
            'https://shop.test#frag',
            'not-a-url',
        ];
        foreach ($invalid as $url) {
            try {
                new AdminApiConfig(baseUrl: $url);
                self::fail('Expected exception for ' . $url);
            } catch (AdminApiConfigurationException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_rejects_non_positive_timeouts(): void
    {
        foreach ([[0, 5], [-1, 5], [30, 0], [30, -3]] as [$timeout, $connectTimeout]) {
            try {
                new AdminApiConfig(timeoutSeconds: $timeout, connectTimeoutSeconds: $connectTimeout);
                self::fail('Expected exception');
            } catch (AdminApiConfigurationException $e) {
                self::assertStringContainsString('timeout', strtolower($e->getMessage()));
            }
        }
    }

    public function test_urls_are_composed_from_base_url(): void
    {
        $config = new AdminApiConfig(baseUrl: 'https://shop.test/');

        self::assertSame('https://shop.test/admin-api/categories', $config->adminApiUrl('categories'));
        self::assertSame('https://shop.test/admin-api/categories', $config->adminApiUrl('/categories'));
        self::assertSame('https://shop.test/admin-api/access_token', $config->tokenUrl());
    }

    public function test_cache_context_is_stable_and_independent_of_secret(): void
    {
        $a = new AdminApiConfig('https://shop.test', 'cid', 'secret-1', 'category_read', 'it-IT', 1);
        $b = new AdminApiConfig('https://shop.test', 'cid', 'secret-2', 'category_read', 'it-IT', 1);
        $c = new AdminApiConfig('https://other.test', 'cid', 'secret-1', 'category_read', 'it-IT', 1);
        $d = new AdminApiConfig('https://shop.test', 'cid', 'secret-1', 'category_read', 'en-US', 1);
        $e = new AdminApiConfig('https://shop.test', 'cid', 'secret-1', 'category_read', 'it-IT', 2);
        $f = new AdminApiConfig('https://shop.test', 'cid', 'secret-1', 'other_scope', 'it-IT', 1);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $a->cacheContext());
        self::assertSame($a->cacheContext(), $a->cacheContext());
        self::assertSame($a->cacheContext(), $b->cacheContext());
        self::assertNotSame($a->cacheContext(), $c->cacheContext());
        self::assertNotSame($a->cacheContext(), $d->cacheContext());
        self::assertNotSame($a->cacheContext(), $e->cacheContext());
        self::assertNotSame($a->cacheContext(), $f->cacheContext());
        self::assertStringNotContainsString('secret-1', $a->cacheContext());
    }

    public function test_enabled_operations_normalize_trim_lowercase_dedup_and_ignore_empty(): void
    {
        $config = new AdminApiConfig(enabledOperations: [' Products.Get ', 'products.get', '', '  ', 'Categories.List']);

        self::assertSame(['products.get', 'categories.list'], $config->enabledOperations());
    }

    public function test_redacted_hides_client_secret(): void
    {
        $config = new AdminApiConfig('https://shop.test', 'cid', 'super-secret-value', 'category_read');

        $redacted = $config->redacted();

        self::assertSame('[redacted]', $redacted['clientSecret']);
        self::assertStringNotContainsString('super-secret-value', json_encode($redacted));
        self::assertTrue($redacted['isConfigured']);
    }
}
