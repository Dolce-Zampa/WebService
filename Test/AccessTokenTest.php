<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\AdminApi\AccessToken;

final class AccessTokenTest extends TestCase
{
    public function test_accessors_and_debug_info_redact_token(): void
    {
        $expiresAt = new DateTimeImmutable('2026-01-01T01:00:00+00:00');
        $token = new AccessToken('super-secret-token', $expiresAt, 'category_read');

        self::assertSame('super-secret-token', $token->token());
        self::assertSame('category_read', $token->scope);
        self::assertSame($expiresAt, $token->expiresAt);

        $debug = $token->__debugInfo();
        self::assertSame('[redacted]', $debug['token']);
        self::assertStringNotContainsString('super-secret-token', print_r($debug, true));
    }

    public function test_is_expired_honors_margin(): void
    {
        $now = new DateTimeImmutable('2026-01-01T01:00:00+00:00');
        $soon = new AccessToken('t', $now->modify('+30 seconds'), 'scope');
        $later = new AccessToken('t', $now->modify('+120 seconds'), 'scope');

        self::assertTrue($soon->isExpired($now, 60));
        self::assertFalse($later->isExpired($now, 60));
        self::assertFalse($soon->isExpired($now, 0));
        self::assertTrue($soon->isExpired($now->modify('+30 seconds'), 0));
    }
}
