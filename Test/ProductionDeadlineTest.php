<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Domain\Orders\ProductionDeadline;

final class ProductionDeadlineTest extends TestCase
{
    #[DataProvider('descriptions')]
    public function test_parses_days_conservatively(string $description, ?int $expected): void
    {
        self::assertSame($expected, ProductionDeadline::days($description));
    }

    public static function descriptions(): iterable
    {
        yield ['5', 5];
        yield ['1 giorno', 1];
        yield [' 5 giorni lavorativi ', 5];
        yield ['3-7 giorni', 7];
        yield ['da 3 a 7 giorni lavorativi', 7];
        yield ['tra 3 e 7 gg.', 7];
        yield ['5–10 giorni', 10];
        yield ['entro 10 giorni', 10];
        yield ['', null];
        yield ['0 giorni', null];
        yield ['7-3 giorni', null];
        yield ['disponibile', null];
        yield ['2 settimane', null];
        yield ['5 giorni + 3 di spedizione', null];
        yield ['-5 giorni', null];
    }

    #[DataProvider('deadlines')]
    public function test_allows_the_whole_last_workday(string $orderedAt, string $days, string $now, bool $expected): void
    {
        self::assertSame($expected, ProductionDeadline::isOverdue($orderedAt, $days, new DateTimeImmutable($now)));
    }

    public static function deadlines(): iterable
    {
        yield ['2026-12-18 15:00:00', '3 giorni', '2026-12-23 23:59:59 Europe/Rome', false];
        yield ['2026-12-18 15:00:00', '3 giorni', '2026-12-24 00:00:00 Europe/Rome', true];
        yield ['2026-12-19 15:00:00', '1 giorno', '2026-12-21 23:59:59 Europe/Rome', false];
        yield ['2026-12-19 15:00:00', '1 giorno', '2026-12-22 00:00:00 Europe/Rome', true];
        yield ['2026-03-27 15:00:00', '1 giorno', '2026-03-30 21:59:59 UTC', false];
        yield ['2026-03-27 15:00:00', '1 giorno', '2026-03-30 22:00:00 UTC', true];
        yield ['2026-12-18 15:00:00', '3-7 giorni', '2026-12-24 09:00:00 Europe/Rome', false];
        yield ['2026-02-31 00:00:00', '1 giorno', '2026-12-22 09:00:00 Europe/Rome', false];
        yield ['invalid date', '1 giorno', '2026-12-22 09:00:00 Europe/Rome', false];
    }
}
