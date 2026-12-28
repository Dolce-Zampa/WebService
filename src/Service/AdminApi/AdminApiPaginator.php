<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

/**
 * Offset-based pagination over Admin API list endpoints (limit/offset).
 * Guards against non-advancing offsets, repeated pages and runaway page counts.
 */
final class AdminApiPaginator
{
    public function __construct(private readonly AdminApiClient $client)
    {
    }

    /**
     * @param array<string, mixed> $query extra Admin parameters (orderBy, sortOrder, filters, ...);
     *                                    nested arrays (e.g. filters) are passed to Guzzle as query arrays.
     * @return array<mixed> the full items list, capped at $maxItems.
     *
     * @throws AdminApiException on non-2xx responses, malformed payloads or pagination loops.
     */
    public function fetchAll(string $path, array $query = [], int $pageSize = 50, int $maxItems = 10000): array
    {
        if ($maxItems <= 0) {
            return [];
        }
        $limit = max(1, min($pageSize, $maxItems));

        $items = [];
        $offset = 0;
        $pages = 0;
        $maxPages = intdiv($maxItems, $limit) + 5;
        $seen = [];

        while (true) {
            $pages++;
            if ($pages > $maxPages) {
                throw new AdminApiException('Admin API pagination exceeded the maximum page count', ['path' => $path, 'pages' => $pages]);
            }

            $response = $this->client->send('GET', $path, ['query' => array_merge($query, ['limit' => $limit, 'offset' => $offset])]);
            if (!$response->isSuccessful()) {
                throw new AdminApiException('Admin API pagination request failed', ['path' => $path, 'status' => $response->statusCode()]);
            }

            $payload = $response->toArray();
            $pageItems = $payload['items'] ?? null;
            if (!is_array($pageItems)) {
                throw new AdminApiException('Unexpected Admin API pagination payload: missing items array', ['path' => $path, 'status' => $response->statusCode()]);
            }
            if ($pageItems === []) {
                break;
            }

            $pageHash = hash('sha256', serialize([$offset, $pageItems]));
            if (isset($seen[$pageHash])) {
                throw new AdminApiException('Admin API pagination loop detected: repeated page', ['path' => $path, 'offset' => $offset]);
            }
            $seen[$pageHash] = true;

            foreach ($pageItems as $item) {
                $items[] = $item;
            }
            if (count($items) >= $maxItems) {
                $items = array_slice($items, 0, $maxItems);
                break;
            }

            $totalItems = $payload['totalItems'] ?? null;
            $hasTotal = is_int($totalItems) && $totalItems >= 0;
            if ($hasTotal && count($items) >= $totalItems) {
                break;
            }
            if (!$hasTotal && count($pageItems) < $limit) {
                break;
            }

            $nextOffset = $offset + count($pageItems);
            if ($nextOffset <= $offset) {
                throw new AdminApiException('Admin API pagination loop detected: offset does not advance', ['path' => $path, 'offset' => $offset]);
            }
            $offset = $nextOffset;
        }

        return $items;
    }
}