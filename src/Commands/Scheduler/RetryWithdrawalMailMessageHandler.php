<?php

declare(strict_types=1);
namespace PS\Webservice\Commands\Scheduler;

use PS\Webservice\Service\Withdrawal\WithdrawalService;

final class RetryWithdrawalMailMessageHandler
{
    public function __construct(private readonly WithdrawalService $withdrawals) {}
    public function __invoke(RetryWithdrawalMailMessage $message): void { $this->withdrawals->deliverPending(); }
}
