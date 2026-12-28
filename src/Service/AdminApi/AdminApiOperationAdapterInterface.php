<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

/**
 * Hook point for resource adapters (categories, products, images, ...).
 *
 * Concrete adapters will be introduced by the per-resource follow-up tickets;
 * none is implemented or registered in DZ-149.
 */
interface AdminApiOperationAdapterInterface
{
    public function supports(AdminApiOperation $operation): bool;

    /** @param array<string, mixed> $parameters */
    public function execute(AdminApiOperation $operation, array $parameters = []): AdminApiResponse;
}