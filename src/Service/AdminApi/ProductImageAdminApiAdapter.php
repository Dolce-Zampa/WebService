<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PS\Webservice\Domain\Enums\ImageTail;

/**
 * DZ-154: product image metadata URLs from Admin API.
 *
 * Loads the product image collection once (GET /admin-api/products/{productId}/images),
 * caches it per product and maps Admin imageUrl/thumbnailUrl to the legacy ImageEntity
 * contract ['url' => string, 'id' => string].
 *
 * ImageTail matrix (Admin exposes only two URLs):
 *  - THUMBNAIL, SMALL, CART            -> thumbnailUrl
 *  - MEDIUM, LARGE, ORIGINAL           -> imageUrl
 *  - CATEGORY, COVER                   -> not exposed (null, logged warning)
 */
final class ProductImageAdminApiAdapter implements AdminApiOperationAdapterInterface
{
    public function __construct(
        private readonly AdminApiClient $client,
        private readonly AdminApiConfig $config,
    ) {
    }

    public function supports(AdminApiOperation $operation): bool
    {
        return $operation === AdminApiOperation::ProductImagesList;
    }

    /**
     * @param array<string, mixed> $parameters requires 'productId' positive int or integer string
     */
    public function execute(AdminApiOperation $operation, array $parameters = []): AdminApiResponse
    {
        if (!$this->supports($operation)) {
            throw new AdminApiException('Unsupported Admin API operation for product image adapter', ['operation' => $operation->value]);
        }
        $value = $parameters['productId'] ?? null;
        $productId = (is_int($value) || is_string($value))
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($productId === false) {
            throw new \InvalidArgumentException('productId must be a positive integer');
        }
        return $this->client->send('GET', 'products/' . rawurlencode((string) $productId) . '/images');
    }

    /**
     * @return null|array{url: string, id: string} legacy ImageEntity payload, null if image/tail unavailable
     */
    public function getImage(int $productId, int $imageId, ImageTail $type): ?array
    {
        if (!in_array($type, [ImageTail::THUMBNAIL, ImageTail::SMALL, ImageTail::MEDIUM, ImageTail::LARGE, ImageTail::CART, ImageTail::ORIGINAL], true)) {
            Log::warning('Admin API product image does not expose requested ImageTail', ['tail' => $type->value]);
            return null;
        }

        $images = $this->loadCollection($productId);
        if ($images === null) {
            return null;
        }
        foreach ($images as $image) {
            if (!is_array($image)) {
                continue;
            }
            $rawId = $image['imageId'] ?? null;
            if (!is_int($rawId) && !is_string($rawId)) {
                continue;
            }
            if ((string) $rawId !== (string) $imageId) {
                continue;
            }
            $url = match ($type) {
                ImageTail::THUMBNAIL, ImageTail::SMALL, ImageTail::CART => $image['thumbnailUrl'] ?? null,
                ImageTail::MEDIUM, ImageTail::LARGE, ImageTail::ORIGINAL => $image['imageUrl'] ?? null,
                default => null,
            };
            if (!is_string($url) || trim($url) === '') {
                return null;
            }
            return ['url' => $url, 'id' => (string) $imageId];
        }
        return null;
    }

    /** @return null|list<mixed> null when the product/images collection is not found (404) */
    private function loadCollection(int $productId): ?array
    {
        $cacheKey = 'ps-admin-api:product-images:' . $this->config->cacheContext() . ':' . $productId;
        if (!env('APP_DISABLE_CACHE', false)) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $response = $this->execute(AdminApiOperation::ProductImagesList, ['productId' => $productId]);
        if ($response->statusCode() === 404) {
            return null;
        }
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to retrieve product images: ' . $response->statusCode());
        }

        $payload = $response->toArray();
        $items = $payload['items'] ?? (array_is_list($payload) ? $payload : null);
        if (!is_array($items)) {
            throw new \RuntimeException('Incomplete product images payload: ' . $productId);
        }

        if (!env('APP_DISABLE_CACHE', false)) {
            Cache::put($cacheKey, $items, 3600);
        }
        return $items;
    }
}
