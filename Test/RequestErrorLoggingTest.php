<?php
declare(strict_types=1);

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Entities\CustomerEntity;
use PS\Webservice\Service\PS\PrestashopServiceInterface;
use Slim\Factory\AppFactory;
use Slim\Http\ServerRequest;
use Slim\Psr7\Factory\ServerRequestFactory;

final class RequestErrorLoggingTest extends TestCase
{
    public function testCountryErrorLogsOriginAndCorrelationWithoutRequestDataOrTraceArguments(): void
    {
        $app = AppFactory::create();
        $handler = new TestHandler();
        $logger = new Logger('test', [$handler]);
        require __DIR__ . '/../config/middleware.php';

        $service = $this->createMock(PrestashopServiceInterface::class);
        $thrown = null;
        $app->get('/api/manufacturers', static function () use ($service, &$thrown): void {
            try {
                CustomerEntity::create([
                    'email' => 'private-customer@example.test',
                    'firstname' => 'Privatefirstname',
                    'lastname' => 'Privatelastname',
                    'delivery_address' => ['address1' => 'Privateaddress'],
                ], $service);
            } catch (Throwable $error) {
                $thrown = $error;
                throw $error;
            }
        });
        $request = new ServerRequest((new ServerRequestFactory())->createServerRequest(
            'GET', 'https://user:private-password@example.test/api/manufacturers?token=private-query'
        ));
        $request = $request->withHeader('Authorization', 'Bearer private-auth')
            ->withParsedBody(['secret' => 'private-body']);

        // Verify redaction even on servers configured to retain exception arguments.
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            $response = $app->handle($request);
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }

        self::assertSame(500, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame('Address country is required', $payload['data']['error']['detail']);
        self::assertCount(1, $handler->getRecords());
        $record = $handler->getRecords()[0];
        $context = $record->context;
        self::assertSame('Unhandled request error', $record->message);
        self::assertSame($payload['data']['error']['id'], $context['procid']);
        self::assertSame(InvalidArgumentException::class, $context['exception_type']);
        self::assertSame('GET', $context['incoming_method']);
        self::assertSame('/api/manufacturers', $context['incoming_path']);
        self::assertInstanceOf(InvalidArgumentException::class, $thrown);
        self::assertSame($thrown->getFile(), $context['exception_file']);
        self::assertSame($thrown->getLine(), $context['exception_line']);
        self::assertNotEmpty($context['stack']);
        self::assertContains(CustomerEntity::class . '->normalizeCustomerPayload', array_column($context['stack'], 'call'));
        foreach ($context['stack'] as $frame) {
            self::assertSame([], array_diff(array_keys($frame), ['call', 'file', 'line']));
        }
        $logged = json_encode($context);
        foreach (['private-', 'Privatefirstname', 'Privatelastname', 'Privateaddress', 'Authorization', 'token='] as $sensitive) {
            self::assertStringNotContainsString($sensitive, $logged);
        }
        self::assertArrayNotHasKey('stack', $payload['data']['error']);
        self::assertArrayNotHasKey('exception_file', $payload['data']['error']);
    }

    public function testGenericExceptionMessageIsNotLoggedOrExposed(): void
    {
        $app = AppFactory::create();
        $handler = new TestHandler();
        $logger = new Logger('test', [$handler]);
        require __DIR__ . '/../config/middleware.php';

        $app->get('/api/manufacturers', static function (): void {
            throw new RuntimeException('private-exception-message');
        });
        $request = new ServerRequest((new ServerRequestFactory())->createServerRequest('GET', '/api/manufacturers'));
        $response = $app->handle($request);

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('private-exception-message', (string) $response->getBody());
        self::assertCount(1, $handler->getRecords());
        self::assertStringNotContainsString('private-exception-message', json_encode($handler->getRecords()[0]->context));
    }
}
