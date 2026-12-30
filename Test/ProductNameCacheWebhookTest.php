<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ProductNameCacheWebhookTest extends TestCase
{
    public static function productNames(): array
    {
        return [
            'multilingual product' => [[1 => 'Collana', 2 => 'Necklace']],
            'different language IDs' => [[3 => 'Collana', 7 => 'Necklace']],
            'single language object' => ['Collana'],
            'empty translations' => [[]],
        ];
    }

    #[DataProvider('productNames')]
    public function test_product_save_handles_native_name_types_without_array_conversion(array|string $names): void
    {
        require __DIR__ . '/stubs/product-name-cache-runtime.php';
        Product::$names = $names;
        $module = new ProductNameCacheModule();
        set_error_handler(static function ($severity, $message, $file, $line) {
            if ($severity & (E_WARNING | E_NOTICE)) throw new ErrorException($message, 0, $severity, $file, $line);
            return false;
        });
        try {
            // Exercise the real save hook. Unsupported URL scheme prevents any network request.
            $module->hookActionAfterUpdateProductFormHandler(['id' => 300, 'form_data' => []]);
        } finally {
            restore_error_handler();
        }
        self::assertCount(1, PrestaShopLogger::$messages);
        self::assertStringContainsString('Cache webhook failed for product #300', PrestaShopLogger::$messages[0]);
    }
}
