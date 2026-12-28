<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

use Illuminate\Support\Facades\Log;

/**
 * Decides per operation whether to use the Admin API or the legacy transport.
 * Fail-closed: anything not explicitly enabled stays on the legacy path.
 * Rollback = remove the operation from PS_ADMIN_API_ENABLED_OPERATIONS.
 */
final class TransportSelector
{
    public function __construct(private readonly AdminApiConfig $config)
    {
    }

    public function usesAdminApi(AdminApiOperation|string $operation): bool
    {
        if (!$this->config->isConfigured()) {
            return false;
        }
        if (is_string($operation)) {
            $name = $operation;
            $operation = AdminApiOperation::tryFromName($name);
            if ($operation === null) {
                Log::warning('Unknown Admin API operation, falling back to legacy transport', ['operation' => $name]);
                return false;
            }
        }
        return in_array($operation->value, $this->config->enabledOperations(), true);
    }
}