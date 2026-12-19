<?php
declare(strict_types=1);
namespace PS\Webservice\Service\Necklace;

use PS\Webservice\Service\HttpServiceInterface;

class NecklacePreviewGateway
{
    public function __construct(private HttpServiceInterface $http) {}
    public function call(string $action, int $productId, ?int $customerId, array $cart = [], array $selection = [], ?string $storageKey = null): array
    {
        $this->http->setModuleController('necklacepreview', ['id_product' => $productId]);
        $response = $this->http->invoke('POST', ['action' => $action, 'customerId' => $customerId,
            'cart' => $cart, 'selection' => $selection, 'storageKey' => $storageKey], [400, 403, 404, 409, 422, 503]);
        $data = $response->toArray();
        if ($response->failed() || ($data['success'] ?? false) !== true || !is_array($data['data'] ?? null)) {
            $status = $response->getHttpCode();
            throw new \RuntimeException('Necklace preview unavailable.', in_array($status, [400, 403, 404, 409, 422], true) ? $status : 503);
        }
        return $data['data'];
    }
}
