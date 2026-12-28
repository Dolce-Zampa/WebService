<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\AdminApi\AdminApiException;
use PS\Webservice\Service\AdminApi\AdminApiResponse;

final class AdminApiResponseTest extends TestCase
{
    public function test_status_and_flags(): void
    {
        $ok = new AdminApiResponse(200, '{}');
        self::assertSame(200, $ok->statusCode());
        self::assertTrue($ok->isSuccessful());
        self::assertFalse($ok->failed());

        $redirect = new AdminApiResponse(302, '');
        self::assertFalse($redirect->isSuccessful());
        self::assertTrue($redirect->failed());

        $error = new AdminApiResponse(500, '');
        self::assertFalse($error->isSuccessful());
        self::assertTrue($error->failed());
    }

    public function test_json_and_to_array(): void
    {
        self::assertNull((new AdminApiResponse(200, ''))->json());
        self::assertNull((new AdminApiResponse(200, '   '))->json());
        self::assertSame(['a' => 1], (new AdminApiResponse(200, '{"a":1}'))->json());
        self::assertSame([], (new AdminApiResponse(200, ''))->toArray());
        self::assertSame([], (new AdminApiResponse(200, '42'))->toArray());
        self::assertSame([], (new AdminApiResponse(200, '"text"'))->toArray());
        self::assertSame(['a' => 1], (new AdminApiResponse(200, '{"a":1}'))->toArray());
    }

    public function test_invalid_json_throws_without_leaking_body(): void
    {
        $body = '{invalid secret-body-content';
        try {
            (new AdminApiResponse(200, $body))->json();
            self::fail('Expected AdminApiException');
        } catch (AdminApiException $e) {
            self::assertSame('Invalid JSON response from Admin API', $e->getMessage());
            self::assertStringNotContainsString('secret-body-content', $e->getMessage());
            self::assertStringNotContainsString('secret-body-content', json_encode($e->safeContext()));
            self::assertSame(200, $e->safeContext()['status'] ?? null);
        }
    }

    public function test_headers_are_exposed(): void
    {
        $headers = ['Content-Type' => ['application/json'], 'X-Test' => ['1']];
        $response = new AdminApiResponse(200, '{}', $headers);
        self::assertSame($headers, $response->headers());
    }
}
