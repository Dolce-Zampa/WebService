<?php

// ##### APPLICATION MIDDLEWARE ######
$app->addBodyParsingMiddleware();
$app->addRoutingMiddleware();

/**
 * error middleware
 */
$errorMiddleware = $app->addErrorMiddleware(true, true, true, $logger);
$errorMiddleware->setDefaultErrorHandler(function (\Slim\Http\ServerRequest $request, Throwable $e) use ($logger, $app) {

    if ($e instanceof \PS\Webservice\Service\PS\HarnessQuoteException) {
        return response($e->payload(), $e->getCode())->withHeader('Cache-Control', 'no-store');
    }

    $procId = uniqid();
    // Whitelist frame metadata: exception messages, objects and arguments can contain personal data or credentials.
    $stack = array_map(static fn (array $frame): array => array_filter([
        'call' => ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? ''),
        'file' => $frame['file'] ?? null,
        'line' => $frame['line'] ?? null,
    ], static fn ($value): bool => $value !== null), array_slice($e->getTrace(), 0, 40));
    $logger->error('Unhandled request error', [
        'exception_type' => get_class($e),
        'procid' => $procId,
        'incoming_method' => $request->getMethod(),
        'incoming_path' => $request->getUri()->getPath(),
        'exception_file' => $e->getFile(),
        'exception_line' => $e->getLine(),
        'stack' => $stack,
    ]);

    $statusError = [
        'id' => $procId,
        'status' => empty($e->getCode()) ? 500 : $e->getCode(),
        'detail' => $e instanceof \PS\Webservice\Service\PS\PrestashopConnectorException
            ? $e->getMessage()
            : ($e instanceof \InvalidArgumentException ? $e->getMessage() : 'An internal error occurred.')
    ];

    $payload = ['error' => $statusError];
    $code = (int) $e->getCode();
    if ($code < 100 || $code > 599) {
        $code = 500;
    }

    return response($payload, $code);
});
