<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../resources/migrations/20261218110000_create_online_withdrawals.php';

final class WithdrawalMysqlMigrationTest extends TestCase
{
    public function test_mysql_primary_key_columns_are_not_nullable(): void
    {
        $statements = [];
        $adapter = $this->getMockBuilder(MysqlAdapter::class)
            ->setConstructorArgs([['connection' => new PDO('sqlite::memory:')]])
            ->onlyMethods(['execute', 'hasTable'])
            ->getMock();
        $adapter->method('hasTable')->willReturn(false);
        $adapter->method('execute')->willReturnCallback(static function (string $sql) use (&$statements): int {
            $statements[] = $sql;
            return 0;
        });
        $migration = new CreateOnlineWithdrawals('test', 20261218110000);
        $migration->setAdapter($adapter);
        $migration->up();

        $keysChecked = 0;
        foreach ($statements as $sql) {
            if (!preg_match('/PRIMARY KEY\s*\(([^)]+)\)/i', $sql, $key)) continue;
            preg_match_all('/`([^`]+)`/', $key[1], $columns);
            foreach ($columns[1] as $column) {
                self::assertMatchesRegularExpression('/`' . preg_quote($column, '/') . '`\s+[^,]+\s+NOT NULL\b/i', $sql, $sql);
                $keysChecked++;
            }
        }
        self::assertSame(10, $keysChecked, 'All custom and generated primary-key columns must be checked.');
    }
}
