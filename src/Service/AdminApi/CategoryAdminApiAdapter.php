<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

/**
 * DZ-150: GET /admin-api/categories/{categoryId} adapter for the legacy
 * GET /api/categories/{id}?display=full consumer (product associations).
 *
 * Only CategoriesGet is supported. Transport selection/rollback stays in
 * TransportSelector: this adapter never decides on its own to go Admin API.
 */
final class CategoryAdminApiAdapter implements AdminApiOperationAdapterInterface
{
    public function __construct(
        private readonly AdminApiClient $client,
        private readonly AdminApiConfig $config,
    ) {
    }

    public function supports(AdminApiOperation $operation): bool
    {
        return $operation === AdminApiOperation::CategoriesGet;
    }

    /**
     * @param array<string, mixed> $parameters requires 'categoryId' (positive int or integer string)
     *
     * @throws AdminApiException when the operation is not supported (safe metadata only).
     * @throws \InvalidArgumentException when categoryId is missing or not a positive integer.
     */
    public function execute(AdminApiOperation $operation, array $parameters = []): AdminApiResponse
    {
        if (!$this->supports($operation)) {
            throw new AdminApiException('Unsupported Admin API operation for category adapter', ['operation' => $operation->value]);
        }

        $value = $parameters['categoryId'] ?? null;
        $categoryId = (is_int($value) || is_string($value))
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($categoryId === false) {
            throw new \InvalidArgumentException('categoryId must be a positive integer');
        }

        // Raw response, 404 included: status mapping belongs to getCategory().
        return $this->client->send('GET', 'categories/' . rawurlencode((string) $categoryId));
    }

    /**
     * Convenience mapping for the legacy consumer: exactly ['id' => int, 'name' => string],
     * the only fields CategoryEntity exposes. Never returns an empty entity:
     * 404 and malformed payloads raise RuntimeException like the legacy transport.
     *
     * @return array{id: int, name: string}
     *
     * @throws \RuntimeException on HTTP failure (404 included) or incomplete payload.
     */
    public function getCategory(int $categoryId): array
    {
        $response = $this->execute(AdminApiOperation::CategoriesGet, ['categoryId' => $categoryId]);

        if ($response->statusCode() === 404) {
            throw new \RuntimeException('Failed to retrieve category: 404');
        }
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to retrieve category: ' . $response->statusCode());
        }

        $payload = $response->toArray();
        $rawId = $payload['categoryId'] ?? null;
        $payloadId = (is_int($rawId) || is_string($rawId))
            ? filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        $names = $payload['names'] ?? null;
        if ($payloadId === false || !is_array($names)) {
            throw new \RuntimeException('Incomplete category payload: ' . $categoryId);
        }

        return [
            'id' => $payloadId,
            'name' => LocalizedValue::pick($names, $this->config->locale()) ?? '',
        ];
    }
}