<?php
declare(strict_types=1);
namespace PS\Webservice\Service\Necklace;

use Illuminate\Database\ConnectionInterface;
use PS\Webservice\Facades\AwsCognitoClient;
use PS\Webservice\Http\Middleware\OptionalAuthenticationMiddleware;
use Psr\Http\Message\ServerRequestInterface;

/** A preview capability is never recovered from the numeric cart lookup. */
final class NecklacePreviewAccess
{
    public function __construct(private ConnectionInterface $db) {}

    public function customerId(ServerRequestInterface $request): ?int
    {
        $header = $request->getHeaderLine('Authorization');
        if ($header === '') return null;
        if (!preg_match('/^Bearer\s+(\S+)$/iD', $header, $match)) throw new \RuntimeException('Unauthorized', 401);
        try {
            $claims = $request->getAttribute('auth_claims') ?? AwsCognitoClient::decodeAccessToken($match[1]);
            if (!is_array($claims) || !OptionalAuthenticationMiddleware::validAccessClaims($claims)) {
                throw new \RuntimeException('Unauthorized', 401);
            }
            $id = $this->db->table('customer')->where('sub', $claims['sub'])->where('deleted', 0)->value('id_customer');
            if (!(int) $id) throw new \RuntimeException('Unauthorized', 401);
            return (int) $id;
        } catch (\Throwable $error) { throw new \RuntimeException('Unauthorized', 401); }
    }

    public function canAccessPreviewCart(int $cartId, ServerRequestInterface $request, ?string $previewAccessKey): bool
    {
        try {
            $cart = $this->db->table('cart')->where('id_cart', $cartId)->first(['id_customer']);
            if (!$cart) return false;
            if ((int) $cart->id_customer > 0) return $this->customerId($request) === (int) $cart->id_customer;
            return $this->hasGuestCartProof($cartId, $previewAccessKey);
        } catch (\Throwable $error) { return false; }
    }

    public function hasGuestCartProof(int $cartId, ?string $key, bool $allowGuestReceipt = false): bool
    {
        if ($key === null || !preg_match('/^[a-f0-9]{64}$/D', $key)) return false;
        $query = $this->db->table('webserviceapi_necklace_guest_owner as proof')
            ->join('cart as c', 'c.id_cart', '=', 'proof.id_cart')
            ->where('proof.id_cart', $cartId)->where('c.id_guest', '>', 0);
        if (!$allowGuestReceipt) $query->where('c.id_customer', 0);
        $hash = $query->value('proof.token_hash');
        return is_string($hash) && hash_equals($hash, hash('sha256', $key));
    }
}
