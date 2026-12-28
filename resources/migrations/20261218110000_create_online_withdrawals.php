<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateOnlineWithdrawals extends AbstractMigration
{
    public function up(): void
    {
        $p = (string) env('PS_TABLE_PREFIX', '');
        $this->table($p . 'dz_withdrawals', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'char', ['limit' => 32, 'null' => false])
            ->addColumn('order_id', 'integer', ['signed' => false])
            ->addColumn('idempotency_key', 'char', ['limit' => 64])
            ->addColumn('payload_hash', 'char', ['limit' => 64])
            ->addColumn('payload_ciphertext', 'text', ['limit' => \Phinx\Db\Adapter\MysqlAdapter::TEXT_LONG])
            ->addColumn('status', 'string', ['limit' => 24, 'default' => 'received'])
            ->addColumn('submitted_at', 'datetime')->addColumn('updated_at', 'datetime')
            ->addIndex(['order_id', 'idempotency_key'], ['unique' => true, 'name' => 'uniq_dz_withdrawal_request'])
            ->create();
        $this->table($p . 'dz_withdrawal_items', ['id' => false, 'primary_key' => ['withdrawal_id', 'order_detail_id']])
            ->addColumn('withdrawal_id', 'char', ['limit' => 32, 'null' => false])
            ->addColumn('order_detail_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('quantity', 'integer', ['signed' => false])
            ->addColumn('seller_id', 'integer', ['signed' => false, 'null' => true])
            ->addIndex(['order_detail_id'])->addIndex(['seller_id', 'withdrawal_id'])->create();
        $this->table($p . 'dz_withdrawal_sellers', ['id' => false, 'primary_key' => ['withdrawal_id', 'seller_id']])
            ->addColumn('withdrawal_id', 'char', ['limit' => 32, 'null' => false])->addColumn('seller_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('status', 'string', ['limit' => 24, 'default' => 'received'])
            ->addColumn('updated_at', 'datetime')->create();
        $this->table($p . 'dz_withdrawal_events')
            ->addColumn('withdrawal_id', 'char', ['limit' => 32])
            ->addColumn('seller_id', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('type', 'string', ['limit' => 32])
            ->addColumn('details_ciphertext', 'text')->addColumn('created_at', 'datetime')
            ->addIndex(['withdrawal_id', 'seller_id'])->create();
        $this->table($p . 'dz_withdrawal_deliveries')
            ->addColumn('withdrawal_id', 'char', ['limit' => 32, 'null' => true])
            ->addColumn('delivery_key', 'char', ['limit' => 64])
            ->addColumn('kind', 'string', ['limit' => 24])
            ->addColumn('payload_ciphertext', 'text', ['limit' => \Phinx\Db\Adapter\MysqlAdapter::TEXT_LONG])
            ->addColumn('status', 'string', ['limit' => 16, 'default' => 'pending'])
            ->addColumn('attempts', 'integer', ['default' => 0])
            ->addColumn('available_at', 'datetime')->addColumn('lease_until', 'datetime', ['null' => true])
            ->addColumn('last_error', 'string', ['limit' => 191, 'null' => true])
            ->addColumn('created_at', 'datetime')->addColumn('updated_at', 'datetime')
            ->addIndex(['delivery_key'], ['unique' => true, 'name' => 'uniq_dz_withdrawal_delivery'])
            ->addIndex(['status', 'available_at'])->create();
        $this->table($p . 'dz_withdrawal_tokens', ['id' => false, 'primary_key' => ['token_hash']])
            ->addColumn('token_hash', 'char', ['limit' => 64, 'null' => false])->addColumn('order_id', 'integer', ['signed' => false])
            ->addColumn('expires_at', 'datetime')->addColumn('created_at', 'datetime')->create();
        $this->table($p . 'dz_withdrawal_rate_limits', ['id' => false, 'primary_key' => ['bucket_key', 'bucket_at']])
            ->addColumn('bucket_key', 'char', ['limit' => 64, 'null' => false])->addColumn('bucket_at', 'datetime', ['null' => false])
            ->addColumn('attempts', 'integer', ['default' => 0])->create();
    }

    public function down(): void
    {
        $p = (string) env('PS_TABLE_PREFIX', '');
        foreach (['rate_limits', 'tokens', 'deliveries', 'events', 'sellers', 'items'] as $suffix) {
            $this->table($p . 'dz_withdrawal_' . $suffix)->drop()->save();
        }
        $this->table($p . 'dz_withdrawals')->drop()->save();
    }
}
