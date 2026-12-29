<?php
declare(strict_types=1);
namespace PS\Webservice\Http\Controller;

use PS\Webservice\Service\Necklace\NecklacePreviewAccess;
use PS\Webservice\Service\Necklace\NecklacePreviewService;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;

final class NecklacePreviewController
{
    public function __construct(private NecklacePreviewService $service, private NecklacePreviewAccess $access) {}

    public function context(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->handle($request, $args, false);
    }
    public function generate(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->handle($request, $args, true);
    }
    private function handle(ServerRequestInterface $request, array $args, bool $generate): ResponseInterface
    {
        try {
            $productId = filter_var($args['id_product'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $body = $request->getParsedBody();
            $allowed = $generate ? ['cart', 'selection'] : ['cart'];
            if (!$productId || !is_array($body) || array_diff(array_keys($body), $allowed)
                || (isset($body['cart']) && !is_array($body['cart']))
                || ($generate && (!is_array($body['selection'] ?? null) || !is_array($body['cart'] ?? null)))) {
                throw new \RuntimeException('Invalid preview request.', 422);
            }
            $cart = $body['cart'] ?? [];
            if (array_diff(array_keys($cart), ['id', 'secureKey', 'previewAccessKey'])
                || (array_key_exists('secureKey', $cart) && !is_string($cart['secureKey']))
                || (array_key_exists('previewAccessKey', $cart) && !is_string($cart['previewAccessKey']))
                || ($cart && (!is_int($cart['id'] ?? null) || $cart['id'] <= 0))) throw new \RuntimeException('Invalid preview cart.', 422);
            $customerId = $this->access->customerId($request);
            if ($cart && (!is_int($cart['id'] ?? null) || !$this->access->canAccessPreviewCart($cart['id'], $request, $cart['previewAccessKey'] ?? null))) {
                throw new \RuntimeException('Private preview ownership is required.', 403);
            }
            $data = $generate ? $this->service->generate($productId, $customerId, $cart, $body['selection'],
                (string) ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown')) : $this->service->context($productId, $customerId, $cart, (string) ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown'));
            return response($data)->withHeader('Cache-Control', 'private, no-store, max-age=0');
        } catch (\Throwable $error) {
            $status = in_array($error->getCode(), [400, 401, 403, 404, 409, 422, 429], true) ? $error->getCode() : 503;
            return response(['code' => 'necklace_preview_unavailable', 'error' => $status === 429 ? 'Troppe richieste. Riprova più tardi.' : 'Anteprima non disponibile. Riprova.'], $status)
                ->withHeader('Cache-Control', 'private, no-store, max-age=0');
        }
    }
}
