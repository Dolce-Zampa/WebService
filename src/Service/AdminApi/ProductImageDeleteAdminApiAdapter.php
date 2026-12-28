<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

/**
 * DZ-156: DELETE /admin-api/products/images/{imageId} behind product/image
 * ownership validation. The Admin DELETE only identifies the image, so before
 * deleting we verify that the image belongs to the requested product.
 *
 * Scope of the Admin DELETE is not declared in the local ps_apiresources snapshot:
 * enable only after confirming allowed/denied access on the test shop.
 */
final class ProductImageDeleteAdminApiAdapter implements AdminApiOperationAdapterInterface
{
    public function __construct(
        private readonly AdminApiClient $client,
    ) {
    }

    public function supports(AdminApiOperation $operation): bool
    {
        return $operation === AdminApiOperation::ProductImagesDelete;
    }

    /** @param array<string, mixed> $parameters requires 'imageId' */
    public function execute(AdminApiOperation $operation, array $parameters = []): AdminApiResponse
    {
        if (!$this->supports($operation)) {
            throw new AdminApiException('Unsupported Admin API operation for product image delete adapter', ['operation' => $operation->value]);
        }
        $value = $parameters['imageId'] ?? null;
        $imageId = (is_int($value) || is_string($value))
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($imageId === false) {
            throw new \InvalidArgumentException('imageId must be a positive integer');
        }
        return $this->client->send('DELETE', 'products/images/' . rawurlencode((string) $imageId));
    }

    /**
     * Verifies imageId belongs to productId (fresh GET, not cached: authorization must
     * not rely on stale data) then issues DELETE products/images/{imageId}.
     *
     * @throws \RuntimeException when relation verification or delete fails
     */
    public function deleteImage(int $productId, int $imageId): bool
    {
        if ($productId <= 0 || $imageId <= 0) {
            throw new \InvalidArgumentException('productId and imageId must be positive integers');
        }

        $collection = $this->client->send('GET', 'products/' . rawurlencode((string) $productId) . '/images');
        if (!$collection->isSuccessful()) {
            throw new \RuntimeException('Failed to verify product image: ' . $collection->statusCode());
        }
        if (!$this->collectionContains($collection->toArray(), $imageId)) {
            throw new \RuntimeException('Image does not belong to product: ' . $imageId);
        }

        $response = $this->execute(AdminApiOperation::ProductImagesDelete, ['imageId' => $imageId]);
        if ($response->statusCode() === 404) {
            throw new \RuntimeException('Failed to delete product image: 404');
        }
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to delete product image: ' . $response->statusCode());
        }
        return true;
    }

    /** @param array<mixed> $payload */
    private function collectionContains(array $payload, int $imageId): bool
    {
        $items = $payload['items'] ?? (array_is_list($payload) ? $payload : []);
        if (!is_array($items)) {
            return false;
        }
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['imageId'])) {
                continue;
            }
            if ((int) $item['imageId'] === $imageId) {
                return true;
            }
        }
        return false;
    }
}
