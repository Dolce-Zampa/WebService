<?php

declare(strict_types=1);

namespace PS\Webservice\Commands;

use PS\Webservice\Service\Withdrawal\WithdrawalService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:withdrawals:retry-mail', description: 'Invia le ricevute e le notifiche di recesso in attesa')]
final class RetryWithdrawalMailCommand extends Command
{
    public function __construct(private readonly WithdrawalService $withdrawals) { parent::__construct(); }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_OPTIONAL, 'Numero massimo di email', '100');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        if ($limit === false) return Command::INVALID;
        $this->withdrawals->deliverPending((int) $limit);
        $output->writeln('Elaborazione email di recesso completata. Verificare le consegne ancora in attesa nella coda operatori.');
        return Command::SUCCESS;
    }
}
