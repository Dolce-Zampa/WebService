<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class OrderHistoryModuleTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_history_loads_tracking_class_and_returns_customer_orders(): void
    {
        require __DIR__ . '/stubs/order-history-runtime.php';
        self::assertFalse(class_exists('MlabOrderTracking', false));
        $history = (new HistoryOrderController())->history(5);
        self::assertSame('ORD42', $history['orders'][0]['reference']);
        self::assertSame('SHIP42', $history['orders'][0]['tracking']['number']);
        self::assertNull($history['orders'][0]['tracking']['url']);
    }
}
