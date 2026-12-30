<?php
declare(strict_types=1);

namespace PS\Webservice\Http\Middleware;

use GuzzleHttp\Psr7\Utils;
use PS\Webservice\Service\Necklace\NecklacePreviewAccess;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Numeric legacy cart identifiers alone must not disclose necklace personal data. */
final class NecklacePreviewResponseMiddleware implements MiddlewareInterface
{
    public function __construct(private NecklacePreviewAccess $access) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request)->withHeader('Cache-Control', 'private, no-store, max-age=0')->withHeader('Pragma', 'no-cache');
        $original = (string) $response->getBody();
        $payload = json_decode($original, true);
        if (!is_array($payload)) return $response;
        $body = $request->getParsedBody();
        $key = $request->getHeaderLine('X-Necklace-Preview-Key');
        if ($key === '' && is_array($body)) $key = $body['previewAccessKey'] ?? '';
        $key = is_string($key) ? $key : '';
        $isRead = in_array($request->getMethod(), ['GET', 'HEAD'], true);
        $authorized = [];
        $filter = function (array $value, ?int $cartId = null, ?string $issuedKey = null) use (&$filter, &$authorized, $request, $key, $isRead): array {
            if (isset($value['products']) && is_array($value['products'])) {
                // Orders have id_cart; native cart responses have id and products.
                $id = $value['id_cart'] ?? $value['cart_id'] ?? $value['id'] ?? null;
                $cartId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
                $issuedKey = !$isRead && is_string($value['preview_access_key'] ?? null) ? $value['preview_access_key'] : null;
            }
            // A read can never recover a bearer capability, even if a legacy adapter includes it.
            if ($isRead) unset($value['preview_access_key']);
            if (isset($value['necklace']) && is_array($value['necklace'])) {
                $proof = $key !== '' ? $key : $issuedKey;
                $cacheKey = (string) $cartId . ':' . hash('sha256', (string) $proof);
                if (!array_key_exists($cacheKey, $authorized)) {
                    $authorized[$cacheKey] = $cartId !== null && $this->access->canAccessPreviewCart($cartId, $request, $proof);
                }
                if (!$authorized[$cacheKey]) {
                    $value['necklace'] = null;
                    $value['notes'] = null;
                    unset($value['customizations']);
                } elseif (is_array($value['necklace']['preview'] ?? null)) {
                    unset($value['necklace']['preview']['storageKey']);
                }
            }
            foreach ($value as $name => $child) {
                if (is_array($child)) $value[$name] = $filter($child, $cartId, $issuedKey);
            }
            return $value;
        };
        $filtered = $filter($payload);
        if ($filtered === $payload) return $response;
        $encoded = json_encode($filtered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return $response->withBody(Utils::streamFor($encoded))->withoutHeader('Content-Length');
    }
}
