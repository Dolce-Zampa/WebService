<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Object\WebserviceConfig;
use PS\Webservice\Service\HttpService;

final class AdminApiCacheContextTest extends TestCase
{
    public function test_webservice_config_cache_context_ignores_credentials_and_is_stable(): void
    {
        $a = new WebserviceConfig('https://shop.test/api', [
            'X-WS-Key' => 'secret-key-a',
            'Authorization' => 'Basic aaa',
            'X-Api-Token' => 'token-a',
            'Accept' => 'application/json',
        ]);
        $b = new WebserviceConfig('https://shop.test/api', [
            'X-WS-Key' => 'secret-key-b',
            'Authorization' => 'Basic bbb',
            'X-Api-Token' => 'token-b',
            'Accept' => 'application/json',
        ]);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $a->cacheContext());
        self::assertSame($a->cacheContext(), $b->cacheContext());
        self::assertStringNotContainsString('secret-key-a', $a->cacheContext());
        self::assertStringNotContainsString('token-a', $a->cacheContext());
    }

    public function test_cache_context_changes_with_base_uri_or_non_secret_header(): void
    {
        $base = new WebserviceConfig('https://shop.test/api', ['X-WS-Key' => 'k', 'Accept' => 'application/json']);
        $otherBase = new WebserviceConfig('https://other.test/api', ['X-WS-Key' => 'k', 'Accept' => 'application/json']);
        $otherHost = new WebserviceConfig('https://shop.test/api', ['X-WS-Key' => 'k', 'Host' => 'other.test', 'Accept' => 'application/json']);
        $otherAccept = new WebserviceConfig('https://shop.test/api', ['X-WS-Key' => 'k', 'Accept' => 'text/plain']);

        self::assertNotSame($base->cacheContext(), $otherBase->cacheContext());
        self::assertNotSame($base->cacheContext(), $otherHost->cacheContext());
        self::assertNotSame($base->cacheContext(), $otherAccept->cacheContext());
    }

    public function test_http_service_delegates_cache_context_to_config(): void
    {
        $config = new WebserviceConfig('https://shop.test/api', ['X-WS-Key' => 'top-secret', 'Accept' => 'application/json']);
        $service = new HttpService($config);

        self::assertSame($config->cacheContext(), $service->cacheContext());
        self::assertStringNotContainsString('top-secret', $service->cacheContext());
    }
}
