<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class HarnessCartPreflightTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDirectValidationReturnsToCheckoutWithNotificationBeforePayment(): void
    {
        require __DIR__ . '/stubs/harness-validation-runtime.php';
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/controllers/front/validation.php';
        $controller = new webserviceapivalidationModuleFrontController();
        $controller->context = (object) ['cart' => new Cart()];
        $controller->module = new class {
            public $active = true;
            public function l($message) { return $message; }
            public function getProductConfigurator($productId, $shopId) {
                return ['configurator_active' => true, 'configurator_json' => '{"type":"made_to_measure_harness"}'];
            }
            public function validateOrder() { throw new LogicException('Payment must not be validated.'); }
        };
        $controller->postProcess();
        self::assertSame('index.php?controller=order&step=1', $controller->redirect);
        self::assertCount(1, $controller->errors);
        self::assertStringContainsString('pettorina', $controller->errors[0]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRejectsLaterHarnessLineBeforeCreatingGuestCartOrReplacingProducts(): void
    {
        require __DIR__ . '/stubs/harness-module-runtime.php';
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/controllers/front/cart.php';
        $controller = new class extends webserviceapicartModuleFrontController {
            public function run(array $payload) {
                $this->jsonPayload = $payload;
                $this->context = (object) ['shop' => (object) ['id' => 3]];
                $this->module = new class {
                    public function getProductConfigurator($productId, $shopId) {
                        return ['configurator_active' => $productId === 42,
                            'configurator_json' => '{"type":"made_to_measure_harness"}'];
                    }
                };
                return $this->handleWriteRequest();
            }
            protected function createGuest() { throw new LogicException('Guest must not be created.'); }
        };
        try {
            $controller->run(['replace_products' => true, 'products' => [
                ['id_product' => 1, 'quantity' => 1], ['id_product' => 42, 'quantity' => 1],
            ]]);
            self::fail('Harness line was accepted.');
        } catch (MlabFactoryApiException $error) {
            self::assertSame('harness_quote_invalid', $error->getDetails()['code']);
        }
    }
}
