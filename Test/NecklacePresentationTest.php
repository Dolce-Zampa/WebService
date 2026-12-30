<?php
declare(strict_types=1);

use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Entities\CartEntity;
use PS\Webservice\Domain\Entities\OrderEntity;
use PS\Webservice\Service\AWS\S3ManagerService;
use PS\Webservice\Service\Necklace\NecklacePresentation;
use PS\Webservice\Service\PS\Order;

final class NecklacePresentationTest extends TestCase
{
    private mixed $previousApplication;
    private mixed $previousBucket;
    private mixed $previousServerBucket;

    protected function setUp(): void
    {
        $this->previousApplication = Facade::getFacadeApplication();
        $this->previousBucket = $_ENV['NECKLACE_PREVIEW_PRIVATE_BUCKET'] ?? null;
        $this->previousServerBucket = $_SERVER['NECKLACE_PREVIEW_PRIVATE_BUCKET'] ?? null;
        Facade::clearResolvedInstances();
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousApplication);
        if ($this->previousBucket === null) unset($_ENV['NECKLACE_PREVIEW_PRIVATE_BUCKET']); else $_ENV['NECKLACE_PREVIEW_PRIVATE_BUCKET'] = $this->previousBucket;
        if ($this->previousServerBucket === null) unset($_SERVER['NECKLACE_PREVIEW_PRIVATE_BUCKET']); else $_SERVER['NECKLACE_PREVIEW_PRIVATE_BUCKET'] = $this->previousServerBucket;
    }

    public function test_cart_and_order_expose_the_same_private_preview_without_its_storage_key(): void
    {
        $signer = new class {
            public array $keys = [];
            public function privateImageUrl($key): string { $this->keys[] = $key; return 'https://private.test/image?signature=temporary'; }
        };
        Facade::setFacadeApplication(['aws-s3-service' => $signer]);
        $service = $this->createMock(Order::class);
        $data = ['id_cart' => 20, 'id_carrier' => 3, 'id_lang' => 1,
            'customer' => ['email' => 'buyer@example.test', 'firstname' => 'Buyer', 'lastname' => 'Test'],
            'products' => [['id_customization' => 7, 'necklace' => ['selection' => ['name' => 'Fido'],
                'preview' => ['id' => str_repeat('a', 32), 'storageKey' => 'private/necklace-previews/image.png']]]]];
        $cart = CartEntity::create($data, $service);
        $order = OrderEntity::createFromCart($cart, $service);
        $preview = $order->toArray()['products'][0]['necklace']['preview'];
        self::assertSame(['id' => str_repeat('a', 32), 'url' => 'https://private.test/image?signature=temporary'], $preview);
        self::assertSame(['private/necklace-previews/image.png'], $signer->keys);
        self::assertStringNotContainsString('storageKey', $order->toJson());
        self::assertSame('Fido', $order->toArray()['products'][0]['necklace']['selection']['name']);
    }

    public function test_image_signing_failure_keeps_the_order_readable_and_preview_optional(): void
    {
        Facade::setFacadeApplication(['aws-s3-service' => new class {
            public function privateImageUrl($key): string { throw new RuntimeException('Unavailable'); }
        }]);
        $data = NecklacePresentation::decorate(['preview' => ['id' => 'reference', 'storageKey' => 'private/necklace-previews/image.png']]);
        self::assertSame(['id' => 'reference', 'url' => null], $data['preview']);
        self::assertSame(['preview' => null], NecklacePresentation::decorate(['preview' => null]));
    }

    public function test_cart_mutation_does_not_sign_preview_keys_supplied_by_the_client(): void
    {
        $signer = new class {
            public int $calls = 0;
            public function privateImageUrl($key): string { $this->calls++; return 'https://private.test/forbidden'; }
        };
        Facade::setFacadeApplication(['aws-s3-service' => $signer]);
        $input = ['products' => [['necklace' => ['preview' => ['storageKey' => 'private/necklace-previews/another-customer.png']]]]];
        $cart = CartEntity::createForMutation($input, $this->createMock(Order::class));
        self::assertSame(0, $signer->calls);
        self::assertArrayNotHasKey('url', $cart->toArray()['products'][0]['necklace']['preview']);
    }

    public function test_generated_necklace_image_uses_existing_configurator_storage_url(): void
    {
        $key = 'generated-images/necklace_' . str_repeat('a', 48) . '.png';
        $result = NecklacePresentation::decorate(['preview' => ['id' => 'reference', 'storageKey' => $key]]);
        self::assertSame('https://www.dolcezampa.com/img/' . $key, $result['preview']['url']);
        self::assertArrayNotHasKey('storageKey', $result['preview']);
    }

    public function test_s3_presigns_only_private_necklace_keys_for_ten_minutes_without_network_requests(): void
    {
        $client = new \Aws\S3\S3Client(['version' => 'latest', 'region' => 'eu-west-1',
            'credentials' => ['key' => 'test-key', 'secret' => 'test-secret']]);
        $_ENV['NECKLACE_PREVIEW_PRIVATE_BUCKET'] = $_SERVER['NECKLACE_PREVIEW_PRIVATE_BUCKET'] = 'private-test-bucket';
        $s3 = new S3ManagerService($client, 'public-test-bucket');
        $url = $s3->privateImageUrl('private/necklace-previews/customer-image.png');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('600', $query['X-Amz-Expires']);
        self::assertStringContainsString('/private/necklace-previews/customer-image.png', $url);
        $this->expectException(InvalidArgumentException::class);
        $s3->privateImageUrl('public/catalog/image.png');
    }
}
