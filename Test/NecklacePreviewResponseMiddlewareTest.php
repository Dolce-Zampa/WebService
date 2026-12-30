<?php
declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Database\Capsule\Manager;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Http\Middleware\NecklacePreviewResponseMiddleware;
use PS\Webservice\Service\Necklace\NecklacePreviewAccess;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class NecklacePreviewResponseMiddlewareTest extends TestCase
{
    private NecklacePreviewResponseMiddleware $middleware;
    private string $key;

    protected function setUp(): void
    {
        $capsule = new Manager();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db = $capsule->getConnection();
        $db->statement('CREATE TABLE cart (id_cart INTEGER PRIMARY KEY, id_customer INTEGER, id_guest INTEGER DEFAULT 6)');
        $db->statement('CREATE TABLE webserviceapi_necklace_guest_owner (id_cart INTEGER PRIMARY KEY, token_hash TEXT)');
        $db->table('cart')->insert([['id_cart' => 10, 'id_customer' => 0], ['id_cart' => 11, 'id_customer' => 0]]);
        $this->key = str_repeat('a', 64);
        $db->table('webserviceapi_necklace_guest_owner')->insert(['id_cart' => 10, 'token_hash' => hash('sha256', $this->key)]);
        $this->middleware = new NecklacePreviewResponseMiddleware(new NecklacePreviewAccess($db));
    }

    private function cart(int $id = 10): array
    {
        return ['id' => $id, 'products' => [
            ['price' => 12, 'quantity' => 2, 'notes' => 'Nome: Fido', 'customizations' => ['Fido'],
                'necklace' => ['selection' => ['name' => 'Fido'], 'preview' => ['id' => 'preview', 'url' => 'https://private.test/signed', 'storageKey' => 'private/internal']]],
            ['price' => 5, 'notes' => 'Colore rosso', 'necklace' => null],
        ]];
    }

    private function filter(ServerRequest $request, array $data): ResponseInterface
    {
        $handler = new class($data) implements RequestHandlerInterface {
            public function __construct(private array $data) {}
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(201, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => $this->data]));
            }
        };
        return $this->middleware->process($request, $handler);
    }

    public function test_numeric_cart_ids_and_wrong_proofs_cannot_disclose_personal_configuration(): void
    {
        foreach (['', str_repeat('b', 64)] as $key) {
            $response = $this->filter(new ServerRequest('GET', '/api/cart/10?id_guest=1', ['X-Necklace-Preview-Key' => $key]), $this->cart());
            $data = json_decode((string) $response->getBody(), true)['data'];
            self::assertNull($data['products'][0]['necklace']);
            self::assertNull($data['products'][0]['notes']);
            self::assertArrayNotHasKey('customizations', $data['products'][0]);
            self::assertSame(12, $data['products'][0]['price']);
            self::assertSame('Colore rosso', $data['products'][1]['notes']);
            self::assertStringNotContainsString('Fido', (string) $response->getBody());
            self::assertSame(201, $response->getStatusCode());
            self::assertSame('private, no-store, max-age=0', $response->getHeaderLine('Cache-Control'));
        }
    }

    public function test_valid_header_preserves_current_cart_only_and_removes_internal_keys(): void
    {
        $data = ['orders' => [array_merge($this->cart(), ['id' => 900, 'id_cart' => 10]), array_merge($this->cart(), ['id' => 10, 'id_cart' => 11])]];
        $response = $this->filter(new ServerRequest('GET', '/api/order/history/1', ['X-Necklace-Preview-Key' => $this->key]), $data);
        $orders = json_decode((string) $response->getBody(), true)['data']['orders'];
        self::assertSame('Fido', $orders[0]['products'][0]['necklace']['selection']['name']);
        self::assertSame('https://private.test/signed', $orders[0]['products'][0]['necklace']['preview']['url']);
        self::assertArrayNotHasKey('storageKey', $orders[0]['products'][0]['necklace']['preview']);
        self::assertNull($orders[1]['products'][0]['necklace']);
    }

    public function test_post_supports_body_proof_or_just_created_cart_capability(): void
    {
        foreach ([['previewAccessKey' => $this->key], []] as $body) {
            $cart = $this->cart();
            if ($body === []) $cart['preview_access_key'] = $this->key;
            $response = $this->filter((new ServerRequest('POST', '/api/cart'))->withParsedBody($body), $cart);
            self::assertSame('Fido', json_decode((string) $response->getBody(), true)['data']['products'][0]['necklace']['selection']['name']);
        }
    }

    public function test_read_never_recovers_capability_and_malformed_body_does_not_authorize(): void
    {
        $cart = $this->cart();
        $cart['preview_access_key'] = $this->key;
        $response = $this->filter(new ServerRequest('GET', '/api/cart/10'), $cart);
        $data = json_decode((string) $response->getBody(), true)['data'];
        self::assertArrayNotHasKey('preview_access_key', $data);
        self::assertNull($data['products'][0]['necklace']);
        $response = $this->filter((new ServerRequest('POST', '/api/cart/10'))->withParsedBody(['previewAccessKey' => [$this->key]]), $this->cart());
        self::assertNull(json_decode((string) $response->getBody(), true)['data']['products'][0]['necklace']);
    }

    public function test_empty_preview_cart_stays_empty_when_read_by_the_normal_cart_api(): void
    {
        $cart = \PS\Webservice\Domain\Entities\CartEntity::create(['id' => 10, 'products' => []],
            $this->createMock(\PS\Webservice\Service\PS\Cart::class));
        self::assertSame([], $cart->toArray()['products']);
    }
}
