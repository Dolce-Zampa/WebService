<?php
declare(strict_types=1);
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Http\Controller\NecklacePreviewController;
use PS\Webservice\Service\Necklace\NecklacePreviewAccess;
use PS\Webservice\Service\Necklace\NecklacePreviewGateway;
use PS\Webservice\Service\Necklace\NecklacePreviewService;
use PS\Webservice\Service\OpenAIService;

final class NecklacePreviewControllerTest extends TestCase
{
    public function test_context_contract_creates_empty_cart_and_invalid_credentials_fail_before_native_calls(): void
    {
        $capsule = new Manager(); $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db = $capsule->getConnection(); $db->statement('CREATE TABLE cart(id_cart INTEGER,id_customer INTEGER)'); $db->table('cart')->insert(['id_cart' => 99, 'id_customer' => 0]);
        $gateway = $this->createMock(NecklacePreviewGateway::class); $gateway->expects(self::once())->method('call')
            ->with('context', 10, null, [])->willReturn(['productId' => 10, 'cart' => ['id' => 99, 'id_guest' => 1, 'id_customer' => 0, 'secure_key' => 'key', 'preview_access_key' => str_repeat('a', 64)]]);
        $old = Facade::getFacadeApplication(); Facade::clearResolvedInstances(); Facade::setFacadeApplication(['cache' => new Repository(new ArrayStore())]);
        try {
            $controller = new NecklacePreviewController(new NecklacePreviewService($gateway, $this->createMock(OpenAIService::class)), new NecklacePreviewAccess($db));
            $response = $controller->context((new ServerRequest('POST', '/context'))->withParsedBody([]), new Response(), ['id_product' => '10']);
            self::assertSame(200, $response->getStatusCode()); $data = json_decode((string) $response->getBody(), true)['data'];
            self::assertSame(10, $data['productId']); self::assertSame(str_repeat('a', 64), $data['cart']['preview_access_key']);
            self::assertSame('private, no-store, max-age=0', $response->getHeaderLine('Cache-Control'));
            foreach ([['cart' => ['id' => 99, 'previewAccessKey' => []]], ['cart' => ['id' => '99']], ['cart' => ['id' => 99, 'secureKey' => []]], ['selection' => []]] as $body) {
                self::assertSame(422, $controller->context((new ServerRequest('POST', '/context'))->withParsedBody($body), new Response(), ['id_product' => 10])->getStatusCode());
            }
            self::assertSame(403, $controller->context((new ServerRequest('POST', '/context'))->withParsedBody(['cart' => ['id' => 99]]), new Response(), ['id_product' => 10])->getStatusCode());
        } finally { Facade::clearResolvedInstances(); Facade::setFacadeApplication($old); }
    }
}
