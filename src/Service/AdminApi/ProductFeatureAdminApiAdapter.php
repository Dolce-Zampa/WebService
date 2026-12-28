<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

use Illuminate\Support\Facades\Cache;

/**
 * DZ-153: GET /admin-api/features/values/{featureValueId} adapter for the
 * legacy GET /api/product_feature_values/{id}?display=full consumer.
 *
 * Maps featureValueId -> id/id_feature_value, featureId -> id_feature and
 * values[locale] -> value, keeping the legacy ProductFeatureEntity contract.
 */
final class ProductFeatureAdminApiAdapter implements AdminApiOperationAdapterInterface
{
    public function __construct(
        private readonly AdminApiClient $client,
        private readonly AdminApiConfig $config,
    ) {
    }

    public function supports(AdminApiOperation $operation): bool
    {
        return $operation === AdminApiOperation::FeatureValuesGet;
    }

    /**
     * @param array<string, mixed> $parameters requires 'featureValueId' (positive int or integer string)
     *
     * @throws AdminApiException when the operation is not supported
     * @throws \InvalidArgumentException when featureValueId is missing or not a positive integer
     */
    public function execute(AdminApiOperation $operation, array $parameters = []): AdminApiResponse
    {
        if (!$this->supports($operation)) {
            throw new AdminApiException('Unsupported Admin API operation for product feature adapter', ['operation' => $operation->value]);
        }

        $value = $parameters['featureValueId'] ?? null;
        $featureValueId = (is_int($value) || is_string($value))
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($featureValueId === false) {
            throw new \InvalidArgumentException('featureValueId must be a positive integer');
        }

        return $this->client->send('GET', 'features/values/' . rawurlencode((string) $featureValueId));
    }

    /**
     * Legacy product_feature_values element shape:
     * ['id' => int, 'id_feature' => int, 'id_feature_value' => int, 'value' => string, 'position' => int].
     *
     * @return array{id: int, id_feature: int, id_feature_value: int, value: string, position: int}
     *
     * @throws \RuntimeException on HTTP failure (404 included) or incomplete payload.
     */
    public function getFeatureValue(int $featureValueId, ?int $expectedFeatureId = null): array
    {
        $cacheKey = $this->cacheKey($featureValueId);
        if (!env('APP_DISABLE_CACHE', false)) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $response = $this->execute(AdminApiOperation::FeatureValuesGet, ['featureValueId' => $featureValueId]);
        if ($response->statusCode() === 404) {
            throw new \RuntimeException('Failed to retrieve product feature: 404');
        }
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to retrieve product feature: ' . $response->statusCode());
        }

        $payload = $response->toArray();
        $rawFeatureValueId = $payload['featureValueId'] ?? null;
        $rawFeatureId = $payload['featureId'] ?? null;
        $payloadFeatureValueId = (is_int($rawFeatureValueId) || is_string($rawFeatureValueId))
            ? filter_var($rawFeatureValueId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        $payloadFeatureId = (is_int($rawFeatureId) || is_string($rawFeatureId))
            ? filter_var($rawFeatureId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])
            : false;
        $values = $payload['values'] ?? null;
        if ($payloadFeatureValueId === false || $payloadFeatureId === false || !is_array($values)) {
            throw new \RuntimeException('Incomplete feature value payload: ' . $featureValueId);
        }

        $mapped = [
            'id' => $payloadFeatureValueId,
            'id_feature' => $payloadFeatureId,
            'id_feature_value' => $payloadFeatureValueId,
            'value' => LocalizedValue::pick($values, $this->config->locale()) ?? '',
            'position' => isset($payload['position']) && is_numeric($payload['position']) ? (int) $payload['position'] : 0,
        ];

        if (!env('APP_DISABLE_CACHE', false)) {
            Cache::put($cacheKey, $mapped, 3600);
        }
        return $mapped;
    }

    private function cacheKey(int $featureValueId): string
    {
        return 'ps-admin-api:feature-value:' . $this->config->cacheContext() . ':' . $featureValueId . ':' . $this->config->locale();
    }
}
