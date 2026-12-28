<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

use Illuminate\Support\Facades\Cache;

/**
 * DZ-151: GET /admin-api/categories (paginated grid) + GET /admin-api/categories/{id}
 * (detail hydration) adapter for the legacy GET /api/categories?display=full consumer.
 *
 * The grid only exposes categoryId/enabled/name, so every category is hydrated from
 * the detail endpoint and cached per category. Fields without an Admin equivalent
 * (meta_keywords, date_add, date_upd, associations) are documented as empty defaults;
 * is_root_category is derived from parentCategoryId === 0.
 */
final class CategoryListAdminApiAdapter implements AdminApiOperationAdapterInterface
{
    public function __construct(
        private readonly AdminApiClient $client,
        private readonly AdminApiConfig $config,
        private readonly AdminApiPaginator $paginator,
    ) {
    }

    public function supports(AdminApiOperation $operation): bool
    {
        return $operation === AdminApiOperation::CategoriesList;
    }

    /** @param array<string, mixed> $parameters */
    public function execute(AdminApiOperation $operation, array $parameters = []): AdminApiResponse
    {
        if (!$this->supports($operation)) {
            throw new AdminApiException('Unsupported Admin API operation for category list adapter', ['operation' => $operation->value]);
        }
        $query = is_array($parameters['query'] ?? null) ? $parameters['query'] : [];
        return $this->client->send('GET', 'categories', ['query' => $query]);
    }

    /**
     * @param array<string, mixed> $displayOptions legacy display/filter options
     * @return list<array<string, mixed>> normalized legacy category payloads
     */
    public function listCategories(array $displayOptions = []): array
    {
        $filterId = null;
        foreach (['filter[id]', 'filter[id_category]'] as $key) {
            if (isset($displayOptions[$key]) && is_scalar($displayOptions[$key])) {
                $parsed = filter_var($displayOptions[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($parsed !== false) {
                    $filterId = (int) $parsed;
                    break;
                }
            }
        }

        if ($filterId !== null) {
            $detail = $this->fetchCategoryDetail($filterId);
            return $detail === null ? [] : [$this->mapCategory($detail)];
        }

        $items = $this->paginator->fetchAll('categories', [], 50, 10000);
        $categories = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $rawId = $item['categoryId'] ?? null;
            $id = (is_int($rawId) || is_string($rawId))
                ? filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : false;
            if ($id === false) {
                continue;
            }
            $detail = $this->fetchCategoryDetail((int) $id);
            if ($detail === null) {
                continue;
            }
            if ((!isset($detail['enabled'])) && isset($item['enabled'])) {
                $detail['enabled'] = $item['enabled'];
            }
            $mapped = $this->mapCategory($detail);
            if ($mapped['name'] === '' && isset($item['name']) && is_string($item['name'])) {
                $mapped['name'] = trim($item['name']);
                if ($mapped['title'] === '') {
                    $mapped['title'] = $mapped['name'];
                }
            }
            $categories[] = $mapped;
        }

        return $categories;
    }

    /** @return null|array<string, mixed> */
    private function fetchCategoryDetail(int $categoryId): ?array
    {
        $cacheKey = 'ps-admin-api:category-detail:' . $this->config->cacheContext() . ':' . $categoryId;
        if (!env('APP_DISABLE_CACHE', false)) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $response = $this->client->send('GET', 'categories/' . rawurlencode((string) $categoryId));
        if ($response->statusCode() === 404) {
            return null;
        }
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to retrieve category: ' . $response->statusCode());
        }

        $payload = $response->toArray();
        $rawId = $payload['categoryId'] ?? null;
        $payloadId = (is_int($rawId) || is_string($rawId))
            ? filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($payloadId === false || !isset($payload['names']) || !is_array($payload['names'])) {
            throw new \RuntimeException('Incomplete category payload: ' . $categoryId);
        }
        $payload['categoryId'] = (int) $payloadId;

        if (!env('APP_DISABLE_CACHE', false)) {
            Cache::put($cacheKey, $payload, 3600);
        }
        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed> parity with Category::normalizeCategoryData()
     */
    private function mapCategory(array $payload): array
    {
        $id = (int) $payload['categoryId'];
        $name = $this->localized($payload['names'] ?? []);
        $slug = $this->localized($payload['linkRewrites'] ?? []);
        $description = $this->localized($payload['descriptions'] ?? []);
        $additionalDescription = $this->localized($payload['additionalDescriptions'] ?? []);
        $metaTitle = $this->localized($payload['metaTitles'] ?? []);
        $parentId = isset($payload['parentCategoryId']) && is_numeric($payload['parentCategoryId'])
            ? (int) $payload['parentCategoryId']
            : 0;

        return [
            'id' => $id,
            'parent_id' => $parentId,
            'name' => $name,
            'url' => $this->buildCategoryUrl($id, $slug),
            'slug' => $slug,
            'short_description' => $additionalDescription !== '' ? $additionalDescription : $description,
            'description' => $description,
            'title' => $metaTitle !== '' ? $metaTitle : $name,
            'meta_title' => $metaTitle,
            'meta_description' => $this->localized($payload['metaDescriptions'] ?? []),
            'meta_keywords' => '',
            'active' => $this->toBool($payload['enabled'] ?? false),
            'position' => isset($payload['position']) && is_numeric($payload['position']) ? (int) $payload['position'] : 0,
            'is_root_category' => $parentId === 0,
            'date_add' => '',
            'date_upd' => '',
            'associations' => [],
        ];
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

    private function buildCategoryUrl(int $id, string $slug): string
    {
        $baseUrl = trim((string) ($_ENV['PS_BASE_URL'] ?? ''), '/');
        if ($baseUrl === '') {
            return '';
        }
        if (!str_starts_with($baseUrl, 'http://') && !str_starts_with($baseUrl, 'https://')) {
            $baseUrl = 'https://' . $baseUrl;
        }
        if ($slug === '') {
            return "{$baseUrl}/{$id}";
        }
        return "{$baseUrl}/{$id}-{$slug}";
    }
}
