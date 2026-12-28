<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\Mailer;

final class MailerOrderDelayTest extends TestCase
{
    public function test_escapes_customer_and_product_names_in_html_and_keeps_plain_text_readable(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->expects(self::once())->method('setUrl')->with('/mailer?debug=true');
        $http->expects(self::once())->method('invoke')->with('POST', self::callback(static function ($request): bool {
            $payload = $request->toArray();
            self::assertSame('order_delay', $payload['template']);
            self::assertSame('Giulia &amp; Luna', $payload['template_vars']['firstname_html']);
            self::assertSame('REF&lt;1&gt;', $payload['template_vars']['order_reference_html']);
            self::assertSame('<ul><li>Collare &lt;rosso&gt;</li></ul>', $payload['template_vars']['delayed_products_html']);
            self::assertSame('- Collare <rosso>', $payload['template_vars']['delayed_products_text']);
            return true;
        }))->willReturnSelf();
        $http->method('failed')->willReturn(false);
        $http->method('toArray')->willReturn(['success' => true]);
        (new Mailer($http))->sendOrderDelayMail('cliente@example.test', 'Giulia & Luna', 'REF<1>', ['Collare <rosso>']);
    }

    public function test_requires_positive_confirmation_from_the_mail_api(): void
    {
        foreach ([[true, []], [false, []], [false, ['success' => false]]] as [$failed, $response]) {
            $http = $this->createMock(HttpServiceInterface::class);
            $http->method('invoke')->willReturnSelf();
            $http->method('failed')->willReturn($failed);
            $http->method('toArray')->willReturn($response);
            try {
                (new Mailer($http))->sendOrderDelayMail('cliente@example.test', 'Giulia', 'REF1', ['Collare']);
                self::fail('An unconfirmed delivery must not be recorded as sent.');
            } catch (RuntimeException $exception) {
                self::assertSame('Unable to send order delay notice.', $exception->getMessage());
            }
        }
    }
}
