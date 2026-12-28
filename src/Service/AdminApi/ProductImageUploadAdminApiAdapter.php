<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

/**
 * DZ-155: POST /admin-api/products/{productId}/images (multipart/form-data, field "image").
 *
 * No retry on write methods: AdminApiClient never replays POST after an uncertain outcome.
 */
final class ProductImageUploadAdminApiAdapter implements AdminApiOperationAdapterInterface
{
    public function __construct(
        private readonly AdminApiClient $client,
    ) {
    }

    public function supports(AdminApiOperation $operation): bool
    {
        return $operation === AdminApiOperation::ProductImagesUpload;
    }

    /**
     * Raw upload execution; caller owns temporary file cleanup.
     *
     * @param array<string, mixed> $parameters productId, path, filename, contentType
     */
    public function execute(AdminApiOperation $operation, array $parameters = []): AdminApiResponse
    {
        if (!$this->supports($operation)) {
            throw new AdminApiException('Unsupported Admin API operation for product image upload adapter', ['operation' => $operation->value]);
        }
        $value = $parameters['productId'] ?? null;
        $productId = (is_int($value) || is_string($value))
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($productId === false) {
            throw new \InvalidArgumentException('productId must be a positive integer');
        }
        $path = $parameters['path'] ?? null;
        $filename = $parameters['filename'] ?? null;
        $contentType = $parameters['contentType'] ?? 'image/jpeg';
        if (!is_string($path) || !is_file($path) || !is_readable($path) || !is_string($filename) || $filename === '') {
            throw new \InvalidArgumentException('A readable image path and filename are required');
        }

        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new \RuntimeException('Unable to open image for upload');
        }
        try {
            return $this->client->send('POST', 'products/' . rawurlencode((string) $productId) . '/images', [
                'multipart' => [[
                    'name' => 'image',
                    'contents' => $handle,
                    'filename' => $filename,
                    'headers' => ['Content-Type' => is_string($contentType) ? $contentType : 'image/jpeg'],
                ]],
            ]);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    public function upload(int $productId, string $path, string $filename, string $contentType = 'image/jpeg'): AdminApiResponse
    {
        return $this->execute(AdminApiOperation::ProductImagesUpload, [
            'productId' => $productId,
            'path' => $path,
            'filename' => $filename,
            'contentType' => $contentType,
        ]);
    }
}
