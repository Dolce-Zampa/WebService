<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\HttpServiceInterface;
use PS\Webservice\Service\PS\Order;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OrderDetailsTest extends TestCase
{
    public function test_order_details_keep_customer_returned_inside_order(): void
    {
        $payload = [
            'success' => true,
            'data' => [
                'order' => [
                    'id' => 6,
                    'reference' => 'ULPVBFKWJ',
                    'id_cart' => 6,
                    'id_carrier' => 5,
                    'id_customer' => 3,
                    'id_lang' => 1,
                    'current_state' => 13,
                    'current_state_name' => 'In lavorazione artigianale',
                    'products' => [['name' => 'Collare', 'id_image' => 12, 'unit_price_tax_incl' => 14.5]],
                    'currency' => ['iso_code' => 'EUR'],
                    'customer' => [
                        'id' => 3,
                        'email' => 'buyer@example.test',
                        'firstname' => 'Mario',
                        'lastname' => 'Neri',
                    ],
                ],
            ],
        ];

        $http = $this->createMock(HttpServiceInterface::class);
        $http->method('invoke')->willReturnSelf();
        $http->method('toArray')->willReturn($payload);

        $order = (new Order($http))->orderDetails('6');

        self::assertNotNull($order);
        self::assertSame('buyer@example.test', $order->toArray()['customer']['email']);
        self::assertSame('In lavorazione artigianale', $order->toArray()['current_state_name']);
        self::assertSame(12, $order->toArray()['products'][0]['id_image']);
        self::assertSame(14.5, $order->toArray()['products'][0]['unit_price_tax_incl']);
        self::assertSame('EUR', $order->toArray()['currency']['iso_code']);
    }

    public function test_order_details_return_null_when_order_is_missing(): void
    {
        $http = $this->createMock(HttpServiceInterface::class);
        $http->method('invoke')->willReturnSelf();
        $http->method('toArray')->willReturn(['success' => false, 'data' => []]);

        self::assertNull((new Order($http))->orderDetails('999'));
    }
}
