<?php
declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\Necklace\NecklacePreviewGateway;
use PS\Webservice\Service\Necklace\NecklacePreviewService;
use PS\Webservice\Service\OpenAIService;

final class NecklacePreviewGenerationTest extends TestCase
{
    private mixed $previous;
    private array $selection = ['combinationId' => 102, 'charms' => ['heart', 'heart'], 'tagShape' => 'round', 'letteringType' => 'print', 'name' => 'Fido'];
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=';

    protected function setUp(): void { $this->previous = Facade::getFacadeApplication(); }
    protected function tearDown(): void { Facade::clearResolvedInstances(); Facade::setFacadeApplication($this->previous); }

    private function ai(array $verification, array &$history): OpenAIService
    {
        $mock = new MockHandler([new Response(200, [], json_encode(['data' => [['b64_json' => self::PNG]]])),
            new Response(200, [], json_encode(['choices' => [['message' => ['content' => json_encode($verification)]]]]))]);
        $stack = HandlerStack::create($mock); $stack->push(Middleware::history($history));
        $ai = new OpenAIService('test-key');
        (new ReflectionProperty($ai, 'client'))->setValue($ai, new Client(['base_uri' => 'https://api.openai.com/v1/', 'handler' => $stack]));
        return $ai;
    }

    public function test_image_edit_uses_references_and_independent_visual_verification(): void
    {
        $history = []; $ai = $this->ai(['valid' => true, 'charmCount' => 2, 'name' => 'Fido'], $history);
        $refs = [['url' => 'base', 'content' => base64_decode(self::PNG), 'content_type' => 'image/png', 'extension' => 'png'],
            ['url' => 'charm', 'content' => base64_decode(self::PNG), 'content_type' => 'image/png', 'extension' => 'png']];
        self::assertSame(base64_decode(self::PNG), $ai->generateNecklacePreview($this->selection, ['charms' => [['image' => 'charm', 'label' => 'Heart', 'quantity' => 2]]], $refs));
        self::assertCount(2, $history);
        self::assertSame('/v1/images/edits', $history[0]['request']->getUri()->getPath());
        $multipart = (string) $history[0]['request']->getBody();
        self::assertSame(2, substr_count($multipart, 'name="image[]"'));
        self::assertStringContainsString('"quantity":2', $multipart);
        self::assertStringContainsString('Fido', $multipart);
        self::assertStringNotContainsString('input_fidelity', $multipart);
        self::assertSame('/v1/chat/completions', $history[1]['request']->getUri()->getPath());
    }

    public function test_unreadable_name_or_wrong_count_never_produces_a_publishable_image(): void
    {
        foreach ([['valid' => false, 'charmCount' => 2, 'name' => 'Fido'], ['valid' => true, 'charmCount' => 4, 'name' => 'Fido'], ['valid' => true, 'charmCount' => 2, 'name' => 'Fid0']] as $verification) {
            $history = []; $ai = $this->ai($verification, $history);
            try {
                $ai->generateNecklacePreview($this->selection, ['charms' => []], [['content' => base64_decode(self::PNG), 'extension' => 'png', 'content_type' => 'image/png']]);
                self::fail('Image verification must reject the output');
            } catch (RuntimeException $error) { self::assertStringContainsString('verification', $error->getMessage()); }
        }
    }

    public function test_private_and_metadata_reference_hosts_are_rejected_before_network(): void
    {
        $ai = new OpenAIService('test-key');
        foreach (['http://127.0.0.1/image.png', 'http://169.254.169.254/latest/meta-data', 'file:///etc/passwd', 'https://user:pass@example.com/image.png', 'http://100.64.0.1/image.png'] as $url) {
            try { $ai->necklaceReferences([$url]); self::fail('Unsafe reference URL accepted'); }
            catch (RuntimeException $error) { self::assertNotSame('', $error->getMessage()); }
        }
    }

    public function test_canonical_cache_is_cart_and_material_scoped_and_retry_reuses_verified_output(): void
    {
        $version = 'catalog-v1'; $bytesVersion = 'bytes-v1'; $calls = [];
        $gateway = $this->createMock(NecklacePreviewGateway::class);
        $gateway->method('call')->willReturnCallback(function ($action, $product, $customer, $cart, $selection, $storage = null) use (&$version, &$calls) {
            $calls[] = [$action, $storage];
            return $action === 'register' ? ['id' => str_repeat('a', 32)] : ['cart' => ['id' => $cart['id']], 'selection' => $selection,
                'materials' => ['baseImage' => 'https://shop.test/base.png', 'charms' => [], 'version' => $version]];
        });
        $ai = $this->createMock(OpenAIService::class);
        $ai->method('necklaceGeneratorVersion')->willReturn('model-v1');
        $ai->method('necklaceReferences')->willReturnCallback(function () use (&$bytesVersion) { return [['digest' => $bytesVersion]]; });
        $ai->expects(self::exactly(5))->method('generateNecklacePreview')->willReturn(base64_decode(self::PNG));
        $storage = new class {
            public int $uploads = 0;
            public function ensurePrivateNecklaceStorage(): void {}
            public function uploadPrivateNecklaceImage($key, $path): bool { $this->uploads++; return is_file($path); }
            public function privateImageUrl($key): string { return 'https://private.test/' . $key . '?fresh=' . random_int(1, 999999); }
        };
        Facade::clearResolvedInstances(); Facade::setFacadeApplication(['cache' => new Repository(new ArrayStore()), 'aws-s3-service' => $storage]);
        $service = new NecklacePreviewService($gateway, $ai);
        $first = $service->generate(10, null, ['id' => 20], $this->selection, 'ip');
        $again = $service->generate(10, null, ['id' => 20], $this->selection, 'ip');
        self::assertFalse($first['cached']); self::assertTrue($again['cached']);
        self::assertNotSame($first['preview']['url'], $again['preview']['url']);
        $version = 'catalog-v2'; $service->generate(10, null, ['id' => 20], $this->selection, 'ip');
        $bytesVersion = 'bytes-v2'; $service->generate(10, null, ['id' => 20], $this->selection, 'ip');
        $service->generate(10, null, ['id' => 21], $this->selection, 'ip');
        $renamed = $this->selection; $renamed['name'] = 'Luna';
        $service->generate(10, null, ['id' => 20], $renamed, 'ip');
        self::assertSame(5, $storage->uploads);
        self::assertSame($this->selection, $first['selection']);
    }

    public function test_failed_verification_is_never_uploaded_and_manual_retry_releases_the_lock(): void
    {
        $gateway = $this->createMock(NecklacePreviewGateway::class);
        $gateway->method('call')->willReturnCallback(fn ($action, $product, $customer, $cart, $selection) => $action === 'register' ? ['id' => str_repeat('b', 32)]
            : ['cart' => ['id' => 20], 'selection' => $selection, 'materials' => ['baseImage' => 'base', 'charms' => [], 'version' => 'v1']]);
        $ai = $this->createMock(OpenAIService::class); $ai->method('necklaceGeneratorVersion')->willReturn('v1');
        $ai->method('necklaceReferences')->willReturn([['digest' => 'digest']]);
        $attempts = 0;
        $ai->method('generateNecklacePreview')->willReturnCallback(function () use (&$attempts) {
            if (++$attempts === 1) throw new RuntimeException('Invalid visible name');
            return base64_decode(self::PNG);
        });
        $storage = new class {
            public int $uploads = 0;
            public function ensurePrivateNecklaceStorage(): void {}
            public function uploadPrivateNecklaceImage($key, $path): bool { $this->uploads++; return true; }
            public function privateImageUrl($key): string { return 'https://private.test/image'; }
        };
        Facade::clearResolvedInstances(); Facade::setFacadeApplication(['cache' => new Repository(new ArrayStore()), 'aws-s3-service' => $storage]);
        $service = new NecklacePreviewService($gateway, $ai);
        try { $service->generate(10, null, ['id' => 20], $this->selection, 'retry-ip'); self::fail('Verification failure published'); }
        catch (RuntimeException $error) { self::assertSame('Invalid visible name', $error->getMessage()); }
        self::assertSame(0, $storage->uploads);
        self::assertFalse($service->generate(10, null, ['id' => 20], $this->selection, 'retry-ip')['cached']);
        self::assertSame(1, $storage->uploads); self::assertSame(2, $attempts);
    }

    public function test_context_creation_is_rate_limited_before_native_cart_is_created(): void
    {
        Facade::clearResolvedInstances(); Facade::setFacadeApplication(['cache' => new Repository(new ArrayStore())]);
        $gateway = $this->createMock(NecklacePreviewGateway::class); $gateway->expects(self::exactly(20))->method('call')->willReturn([]);
        $service = new NecklacePreviewService($gateway, $this->createMock(OpenAIService::class));
        for ($i = 0; $i < 20; $i++) $service->context(10, null, [], 'context-ip');
        $this->expectExceptionCode(429); $service->context(10, null, [], 'context-ip');
    }
}
