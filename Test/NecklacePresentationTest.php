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

    protected function setUp(): void
    {
        $this->previousApplication = Facade::getFacadeApplication();
        Facade::clearResolvedInstances();
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousApplication);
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

    public function test_s3_presigns_only_private_necklace_keys_for_ten_minutes_without_network_requests(): void
    {
        $client = new \Aws\S3\S3Client(['version' => 'latest', 'region' => 'eu-west-1',
            'credentials' => ['key' => 'test-key', 'secret' => 'test-secret']]);
        $s3 = new S3ManagerService($client, 'private-test-bucket');
        $url = $s3->privateImageUrl('private/necklace-previews/customer-image.png');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('600', $query['X-Amz-Expires']);
        self::assertStringContainsString('/private/necklace-previews/customer-image.png', $url);
        $this->expectException(InvalidArgumentException::class);
        $s3->privateImageUrl('public/catalog/image.png');
    }
}
