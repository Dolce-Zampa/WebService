<?php

declare(strict_types=1);

use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\Mailer;
use PHPUnit\Framework\TestCase;

final class MailerRecoveryCartTest extends TestCase
{
    public function test_recovery_email_reconciles_quantities_shipping_and_cart_discount(): void
    {
        $payload = null;
        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects(self::once())->method('invoke')->with(
            'POST',
            self::callback(function ($request) use (&$payload): bool {
                $payload = $request->toArray();
                return true;
            }),
        );

        (new Mailer($http))->sendRecoveryCartExpired('customer@example.test', 'https://example.test/pay', [
            ['price_data' => ['unit_amount' => 1200, 'product_data' => ['name' => 'Prodotto A']], 'quantity' => 2],
            ['price_data' => ['unit_amount' => 850, 'product_data' => ['name' => 'Prodotto B']], 'quantity' => 1],
            ['price_data' => ['unit_amount' => 500, 'product_data' => ['name' => 'Corriere']], 'quantity' => 1],
        ], '30.00');

        $html = $payload['template_vars']['products_list'];
        self::assertStringContainsString('Prodotto A × 2', $html);
        self::assertStringContainsString('€24,00', $html);
        self::assertStringContainsString('€8,50', $html);
        self::assertStringContainsString('Corriere', $html);
        self::assertStringContainsString('€5,00', $html);
        self::assertStringContainsString('Sconto applicato', $html);
        self::assertStringContainsString('-€7,50', $html);
        self::assertSame('30.00', $payload['template_vars']['cart_total']);
    }

    public function test_recovery_email_without_discount_has_no_discount_row(): void
    {
        $payload = null;
        $http = $this->createMock(HttpServiceInterface::class);
        $http->method('invoke')->willReturnCallback(function ($method, $request) use (&$payload, $http) {
            $payload = $request->toArray();
            return $http;
        });

        (new Mailer($http))->sendRecoveryCartExpired('customer@example.test', 'https://example.test/pay', [
            ['price_data' => ['unit_amount' => 1000, 'product_data' => ['name' => 'Prodotto']], 'quantity' => 1],
        ], '10.00');

        self::assertStringNotContainsString('Sconto applicato', $payload['template_vars']['products_list']);
    }
}
