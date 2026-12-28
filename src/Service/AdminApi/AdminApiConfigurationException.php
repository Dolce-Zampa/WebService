<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

/** Missing/invalid Admin API configuration; thrown only when the client is actually used. */
final class AdminApiConfigurationException extends AdminApiException
{
}