<?php
declare(strict_types=1);
namespace PS\Webservice\Service\Necklace;

use Illuminate\Database\ConnectionInterface;
use PS\Webservice\Facades\AwsCognitoClient;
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
            $region = (string) env('AWS_DEFAULT_REGION', 'eu-west-1');
            $pool = (string) env('AWS_COGNITO_USER_POOL_ID', '');
            $client = (string) env('AWS_COGNITO_CLIENT_ID', '');
            if (!is_array($claims) || $pool === '' || $client === '' || !is_string($claims['sub'] ?? null) || $claims['sub'] === ''
                || ($claims['iss'] ?? null) !== 'https://cognito-idp.' . $region . '.amazonaws.com/' . $pool
                || ($claims['token_use'] ?? null) !== 'access' || ($claims['client_id'] ?? null) !== $client
                || !is_int($claims['exp'] ?? null) || $claims['exp'] <= time()
                || (isset($claims['nbf']) && (!is_int($claims['nbf']) || $claims['nbf'] > time()))) throw new \RuntimeException('Unauthorized', 401);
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
            if (!is_string($previewAccessKey) || !preg_match('/^[a-f0-9]{64}$/D', $previewAccessKey)) return false;
            $hash = $this->db->table('webserviceapi_necklace_guest_owner')->where('id_cart', $cartId)->value('token_hash');
            return is_string($hash) && hash_equals($hash, hash('sha256', $previewAccessKey));
        } catch (\Throwable $error) { return false; }
    }
}
