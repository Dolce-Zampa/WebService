<?php
declare(strict_types=1);

namespace PS\Webservice\Service\PS;

use PS\Webservice\Service\HttpServiceInterface;

class PrestashopConnectorException extends \Exception {

    /** Numeric HTTP status only: it carries no upstream body, URL or secret. */
    public readonly int $httpStatus;

    public function __construct(HttpServiceInterface  $service, ?\Throwable $previous = null) {

    // Retain only the numeric status before discarding the legacy arguments:
    // upstream details may contain secrets.
    $httpStatus = $service->getHttpCode();
    unset($service, $previous);
    $this->httpStatus = $httpStatus;

    // Upstream bodies, URLs, headers and nested exceptions can contain secrets.
    parent::__construct('Unable to communicate with PrestaShop.', 424);

    }
}
