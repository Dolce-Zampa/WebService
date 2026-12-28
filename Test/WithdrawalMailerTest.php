<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\Mailer;

final class WithdrawalMailerTest extends TestCase
{
    public function test_receipt_contains_complete_declaration_and_escapes_customer_content(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $payload = null;
        $http->expects(self::once())->method('setUrl')->with('/mailer?debug=true');
        $http->expects(self::once())->method('invoke')->with('POST', self::callback(function ($body) use (&$payload): bool {
            $payload = $body->toArray();
            return true;
        }))->willReturnSelf();
        $http->method('failed')->willReturn(false);
        $http->method('toArray')->willReturn(['success' => true]);
        (new Mailer($http))->sendWithdrawalMail('alice@example.test', 'receipt', [
            'id' => str_repeat('a', 32), 'order_id' => 100, 'order_reference' => 'ABC',
            'name' => '<script>Alice</script>', 'email' => 'alice@example.test', 'submitted_at' => '2026-12-18T12:34:56Z',
            'declaration' => 'Comunico di recedere dal contratto.',
            'items' => [['name' => 'Collare <Luna>', 'quantity' => 2, 'order_detail_id' => 101, 'seller_name' => 'Venditore A']],
            'instructions' => 'Conserva questa ricevuta.',
        ]);
        self::assertSame('withdrawal_receipt', $payload['template']);
        $vars = $payload['template_vars'];
        foreach (['2026-12-18T12:34:56Z', 'ABC', 'alice@example.test', '× 2', 'Venditore A', 'Comunico di recedere'] as $required) {
            self::assertStringContainsString($required, $vars['declaration_text']);
        }
        self::assertStringNotContainsString('<script>', $vars['declaration_html']);
        self::assertStringContainsString('&lt;script&gt;', $vars['declaration_html']);
    }

    public function test_transport_failure_is_not_reported_as_success(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->method('invoke')->willReturnSelf();
        $http->method('failed')->willReturn(false);
        $http->method('toArray')->willReturn(['success' => false]);
        $this->expectException(RuntimeException::class);
        (new Mailer($http))->sendWithdrawalMail('alice@example.test', 'guest_link', ['url' => 'https://shop.example.test/recesso#token=secret']);
    }

    public function test_both_template_formats_and_order_confirmation_entry_point_are_bundled(): void
    {
        $base = dirname(__DIR__) . '/resources/prestashop-modules/webserviceapi/';
        foreach (['it', 'en'] as $lang) foreach (['withdrawal_link', 'withdrawal_receipt'] as $name) foreach (['html', 'txt'] as $format) {
            self::assertFileExists($base . 'mails/' . $lang . '/' . $name . '.' . $format);
        }
        $controller = file_get_contents($base . 'controllers/front/mailer.php');
        self::assertStringContainsString("'withdrawal_link', 'withdrawal_receipt'", $controller);
        foreach (['html', 'txt'] as $format) self::assertStringContainsString('https://www.dolcezampa.com/recesso', file_get_contents(dirname(__DIR__) . '/resources/mails/it/order_conf.' . $format));
    }
}
