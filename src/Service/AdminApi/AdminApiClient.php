<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Support\Facades\Log;

/**
 * Low-level Admin API transport.
 *
 * Returns an AdminApiResponse for every received HTTP status (2xx/4xx/5xx, 404 included)
 * so future adapters can map statuses; only 401/403 are handled here:
 * - 401 on GET/HEAD: invalidate the used token, refresh and retry exactly once;
 * - 401 on write methods: fail immediately (no retry after an uncertain outcome);
 * - 403: AdminApiForbiddenException, no refresh and no retry.
 * Network/timeout failures raise AdminApiException without retry.
 * Logs contain only method, query-less path, status and exception class.
 */
final class AdminApiClient
{
    public function __construct(
        private readonly AdminApiConfig $config,
        private readonly ClientInterface $client,
        private readonly AccessTokenManager $tokenManager,
    ) {
    }

    /**
     * @param array{query?: array<mixed>, json?: array<mixed>, multipart?: array<mixed>, headers?: array<string, mixed>} $options
     *
     * @throws AdminApiConfigurationException when the Admin API is not configured.
     * @throws AdminApiForbiddenException on HTTP 403.
     * @throws AdminApiException on 401 after the single read retry, network errors or timeouts.
     */
    public function send(string $method, string $path, array $options = []): AdminApiResponse
    {
        if (!$this->config->isConfigured()) {
            throw new AdminApiConfigurationException('Admin API is not configured: set PS_ADMIN_API_BASE_URL, PS_ADMIN_API_CLIENT_ID, PS_ADMIN_API_CLIENT_SECRET and PS_ADMIN_API_SCOPE.');
        }
        $method = strtoupper($method);
        $token = $this->tokenManager->getToken();
        $response = $this->doRequest($method, $path, $options, $token->token());

        if ($response->statusCode() === 401) {
            if ($method !== 'GET' && $method !== 'HEAD') {
                // Never replay a write: the first attempt may have succeeded server-side.
                throw new AdminApiException('Admin API rejected the access token', ['method' => $method, 'path' => $this->safePath($path), 'status' => 401]);
            }
            $this->tokenManager->invalidate($token);
            $token = $this->tokenManager->getToken();
            $response = $this->doRequest($method, $path, $options, $token->token());
            if ($response->statusCode() === 401) {
                throw new AdminApiException('Admin API rejected the access token after refresh', ['method' => $method, 'path' => $this->safePath($path), 'status' => 401]);
            }
        }

        if ($response->statusCode() === 403) {
            throw new AdminApiForbiddenException('Admin API access forbidden', ['method' => $method, 'path' => $this->safePath($path), 'status' => 403]);
        }

        return $response;
    }

    /** @param array{query?: array<mixed>, json?: array<mixed>, multipart?: array<mixed>, headers?: array<string, mixed>} $options */
    private function doRequest(string $method, string $path, array $options, string $token): AdminApiResponse
    {
        $requestOptions = [
            // Auth/accept headers are forced after caller headers so they cannot be overridden.
            'headers' => array_merge($options['headers'] ?? [], [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $token,
            ]),
            'allow_redirects' => false,
            'verify' => true,
            'http_errors' => false,
            'timeout' => $this->config->timeoutSeconds(),
            'connect_timeout' => $this->config->connectTimeoutSeconds(),
        ];
        if (isset($options['query'])) {
            $requestOptions['query'] = $options['query'];
        }
        if (isset($options['json'])) {
            $requestOptions['json'] = $options['json'];
        }
        if (isset($options['multipart'])) {
            // Let Guzzle build the multipart Content-Type with its boundary.
            $requestOptions['multipart'] = $options['multipart'];
        }

        $safePath = $this->safePath($path);
        try {
            $response = $this->client->request($method, $this->config->adminApiUrl($path), $requestOptions);
        } catch (TransferException $e) {
            Log::error('Admin API request failed', ['method' => $method, 'path' => $safePath, 'exception_type' => $e::class]);
            // Never attach the previous Guzzle exception: its request carries the Bearer header.
            throw new AdminApiException('Admin API request failed', [
                'method' => $method,
                'path' => $safePath,
                'exception_type' => $e::class,
            ]);
        }

        $status = $response->getStatusCode();
        Log::debug('Admin API request', ['method' => $method, 'path' => $safePath, 'status' => $status]);
        return new AdminApiResponse($status, (string) $response->getBody(), $response->getHeaders());
    }

    /** Path only: query strings may carry filters or personal data. */
    private function safePath(string $path): string
    {
        $parsed = parse_url($path, PHP_URL_PATH);
        return is_string($parsed) ? $parsed : $path;
    }
}