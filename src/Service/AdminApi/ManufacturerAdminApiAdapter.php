<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PS\Webservice\Domain\Models\PS\Manufacturers\Manufacturer;

/**
 * DZ-159: GET /admin-api/manufacturers (paginated list) + GET /admin-api/manufacturers/{id}
 * (detail hydration) adapter for the legacy GET /api/manufacturers?display=full consumer.
 *
 * Only the standard core fields are migrated; premium/avatar/address/review enrichment
 * remains in ManufactureEntity as before.
 */
final class ManufacturerAdminApiAdapter implements AdminApiOperationAdapterInterface
{
    public function __construct(
        private readonly AdminApiClient $client,
        private readonly AdminApiConfig $config,
        private readonly AdminApiPaginator $paginator,
    ) {
    }

    public function supports(AdminApiOperation $operation): bool
    {
        return $operation === AdminApiOperation::ManufacturersList;
    }

    /**
     * @param array<string, mixed> $parameters supports 'query' array
     */
    public function execute(AdminApiOperation $operation, array $parameters = []): AdminApiResponse
    {
        if (!$this->supports($operation)) {
            throw new AdminApiException('Unsupported Admin API operation for manufacturer adapter', ['operation' => $operation->value]);
        }
        $query = is_array($parameters['query'] ?? null) ? $parameters['query'] : [];
        return $this->client->send('GET', 'manufacturers', ['query' => $query]);
    }

    /**
     * Returns legacy-shaped manufacturer payloads (id/name/active/localized descriptions/SEO
     * + existing link_rewrite DB source). The Admin list is always paginated and filtered
     * locally by enabled=1 and filter[id], because ManufacturerList only maps manufacturerId.
     *
     * @param array<string, mixed> $displayOptions legacy display/filter options
     * @return list<array<string, mixed>>
     */
    public function listManufacturers(array $displayOptions = []): array
    {
        $filterId = null;
        foreach (['filter[id]', 'filter[id_manufacturer]'] as $key) {
            if (isset($displayOptions[$key]) && is_scalar($displayOptions[$key])) {
                $parsed = filter_var($displayOptions[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($parsed !== false) {
                    $filterId = (int) $parsed;
                    break;
                }
            }
        }

        if ($filterId !== null) {
            $detail = $this->fetchDetail($filterId);
            if ($detail === null || $detail['active'] !== true) {
                return [];
            }
            return [$detail];
        }

        $items = $this->paginator->fetchAll('manufacturers', [], 50, 10000);
        $manufacturers = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $enabled = $item['enabled'] ?? null;
            if (!($enabled === true || $enabled === 1 || $enabled === '1')) {
                continue;
            }
            $id = $item['manufacturerId'] ?? null;
            $parsedId = (is_int($id) || is_string($id))
                ? filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : false;
            if ($parsedId === false) {
                continue;
            }
            $detail = $this->fetchDetail((int) $parsedId);
            if ($detail !== null) {
                if (isset($item['name']) && is_string($item['name']) && $item['name'] !== '') {
                    $detail['name'] = $item['name'];
                }
                $manufacturers[] = $detail;
            }
        }

        return $manufacturers;
    }

    /**
     * @return null|array<string, mixed> null on 404 so stale grid rows are skipped instead of
     *                                         producing empty entities
     */
    private function fetchDetail(int $manufacturerId): ?array
    {
        $cacheKey = 'ps-admin-api:manufacturer-detail:' . $this->config->cacheContext() . ':' . $manufacturerId;
        if (!env('APP_DISABLE_CACHE', false)) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $response = $this->client->send('GET', 'manufacturers/' . rawurlencode((string) $manufacturerId));
        if ($response->statusCode() === 404) {
            return null;
        }
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to retrieve manufacturer: ' . $response->statusCode());
        }

        $payload = $response->toArray();
        $rawId = $payload['manufacturerId'] ?? null;
        $payloadId = (is_int($rawId) || is_string($rawId))
            ? filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        $name = $payload['name'] ?? null;
        if ($payloadId === false || !is_string($name) || trim($name) === '') {
            throw new \RuntimeException('Incomplete manufacturer payload: ' . $manufacturerId);
        }

        $mapped = [
            'id' => (int) $payloadId,
            'name' => trim($name),
            'active' => $this->toBool($payload['enabled'] ?? false),
            'description' => $this->localized($payload['descriptions'] ?? []),
            'short_description' => $this->localized($payload['shortDescriptions'] ?? []),
            'meta_title' => $this->localized($payload['metaTitles'] ?? []),
            'meta_description' => $this->localized($payload['metaDescriptions'] ?? []),
            'meta_keywords' => $this->localized($payload['metaKeywords'] ?? []),
            'link_rewrite' => $this->legacyLinkRewrite((int) $payloadId),
        ];

        if (!env('APP_DISABLE_CACHE', false)) {
            Cache::put($cacheKey, $mapped, 3600);
        }
        return $mapped;
    }

    private function localized(mixed $values): string
    {
        if (!is_array($values)) {
            return '';
        }
        return LocalizedValue::pick($values, $this->config->locale()) ?? '';
    }

    private function toBool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1';
    }

    /** Preserves the existing slug source; never silently invents a value. */
    private function legacyLinkRewrite(int $manufacturerId): string
    {
        try {
            $value = Manufacturer::where('id_manufacturer', $manufacturerId)->value('link_rewrite');
        } catch (\Throwable $e) {
            Log::warning('Unable to read manufacturer link_rewrite from existing source', [
                'manufacturer_id' => $manufacturerId,
                'exception_type' => $e::class,
            ]);
            return '';
        }
        if (!is_string($value) || trim($value) === '') {
            Log::warning('Manufacturer link_rewrite missing from existing source', ['manufacturer_id' => $manufacturerId]);
            return '';
        }
        return $value;
    }
}
