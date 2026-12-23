<?php

declare(strict_types=1);

namespace PS\Webservice\Commands\Scheduler;

use Illuminate\Support\Facades\Log;
use PS\Webservice\Commands\SendOrderDelayMailCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class SendOrderDelayMailMessageHandler
{
    public function __construct(private readonly SendOrderDelayMailCommand $command, private readonly bool $enabled = false)
    {
    }

    public function __invoke(SendOrderDelayMailMessage $message): void
    {
        if (!$this->enabled) {
            return;
        }

        $output = new BufferedOutput();
        $exitCode = $this->command->run(new ArrayInput([]), $output);
        $context = ['exitCode' => $exitCode, 'output' => $output->fetch()];
        if ($exitCode !== 0) {
            Log::error('Scheduler: app:orders:send-delay-notice failed', $context);
        } else {
            Log::info('Scheduler: eseguito app:orders:send-delay-notice', $context);
        }
    }
}
