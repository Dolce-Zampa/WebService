<?php

declare(strict_types=1);

namespace PS\Webservice\Commands;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Log;
use PS\Webservice\Domain\Orders\ProductionDeadline;
use PS\Webservice\Repositories\OrderDelayNotificationRepository;
use PS\Webservice\Service\MailerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:orders:send-delay-notice', description: 'Avvisa i clienti degli ordini oltre i tempi di produzione e ancora da spedire')]
final class SendOrderDelayMailCommand extends Command
{
    private readonly \Closure $clock;

    public function __construct(
        private readonly OrderDelayNotificationRepository $orders,
        private readonly MailerInterface $mailer,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('Europe/Rome'));
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simula senza inviare email o modificare il registro')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Numero massimo di avvisi per esecuzione', 50);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit === false) {
            $output->writeln('<error>Il limite deve essere un intero positivo.</error>');
            return Command::INVALID;
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $processed = $sent = $failed = 0;
        foreach ($this->orders->candidates() as $candidate) {
            $orderId = (int) $candidate->id_order;
            $order = $this->orders->findEligible($orderId);
            if ($order === null || !filter_var($order->email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $products = $this->overdueProducts($order, ($this->clock)());
            if ($products === []) {
                continue;
            }
            if ($dryRun) {
                $output->writeln(sprintf('[DRY-RUN] Ordine #%d: %d prodotti oltre i tempi di produzione.', $orderId, count($products)));
                if (++$processed >= $limit) break;
                continue;
            }

            $token = $this->orders->claim($orderId, ($this->clock)());
            if ($token === null) {
                continue;
            }
            try {
                // Recheck shipment status and current product times after claiming.
                $order = $this->orders->findEligible($orderId);
                $products = $order === null ? [] : $this->overdueProducts($order, ($this->clock)());
                if ($products === [] || !filter_var($order->email, FILTER_VALIDATE_EMAIL)) {
                    $this->orders->finish($orderId, $token, 'pending', ($this->clock)());
                    continue;
                }
                $this->mailer->sendOrderDelayMail((string) $order->email, (string) $order->firstname, (string) $order->reference, $products);
                $this->orders->finish($orderId, $token, 'sent', ($this->clock)());
                $sent++;
            } catch (\Throwable $exception) {
                $code = (new \ReflectionClass($exception))->getShortName();
                $this->orders->finish($orderId, $token, 'failed', ($this->clock)(), $code);
                Log::warning('Order delay notice delivery failed.', ['order_id' => $orderId, 'failure_code' => $code]);
                $failed++;
            }
            if (++$processed >= $limit) break;
        }

        $output->writeln(sprintf('Avvisi %s: %d; errori: %d.', $dryRun ? 'simulati' : 'inviati', $dryRun ? $processed : $sent, $failed));
        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /** @return list<string> */
    private function overdueProducts(object $order, DateTimeImmutable $now): array
    {
        $products = [];
        foreach ($this->orders->products($order) as $product) {
            if (ProductionDeadline::isOverdue((string) $order->date_add, (string) $product->available_now, $now)) {
                $products[] = (string) $product->product_name;
            }
        }
        return $products;
    }
}
