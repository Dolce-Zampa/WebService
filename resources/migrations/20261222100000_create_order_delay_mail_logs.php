<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateOrderDelayMailLogs extends AbstractMigration
{
    public function change(): void
    {
        $this->table((string) env('PS_TABLE_PREFIX', '') . 'order_delay_mail_logs', ['id' => false, 'primary_key' => ['id_order']])
            ->addColumn('id_order', 'integer', ['signed' => false])
            ->addColumn('status', 'string', ['limit' => 16, 'default' => 'pending'])
            ->addColumn('attempts', 'integer', ['signed' => false, 'default' => 0])
            ->addColumn('claim_token', 'char', ['limit' => 32, 'null' => true])
            ->addColumn('locked_until', 'datetime', ['null' => true])
            ->addColumn('failure_code', 'string', ['limit' => 80, 'null' => true])
            ->addColumn('sent_at', 'datetime', ['null' => true])
            ->addTimestamps()
            ->create();
    }
}
