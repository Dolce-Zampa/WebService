<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

/** HTTP 403 from the Admin API: no token refresh and no retry. */
final class AdminApiForbiddenException extends AdminApiException
{
}