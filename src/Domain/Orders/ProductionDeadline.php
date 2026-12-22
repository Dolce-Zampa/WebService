<?php

declare(strict_types=1);

namespace PS\Webservice\Domain\Orders;

use DateTimeImmutable;
use DateTimeZone;

final class ProductionDeadline
{
    /** Unknown descriptions must not turn into premature delay notices. */
    public static function days(string $description): ?int
    {
        $pattern = '/^(?:(?:da|tra|in|entro|circa)\s+)?(\d{1,4})(?:\s*[-–—\/ae]\s*(\d{1,4}))?'
            . '(?:\s*(?:giorn[oi]|gg\.?)(?:\s+lavorativ[oi])?)?$/iu';
        if (!preg_match($pattern, trim($description), $matches)) {
            return null;
        }

        $minimum = (int) $matches[1];
        $maximum = isset($matches[2]) && $matches[2] !== '' ? (int) $matches[2] : $minimum;

        return $minimum > 0 && $maximum >= $minimum ? $maximum : null;
    }

    public static function isOverdue(string $orderedAt, string $description, DateTimeImmutable $now): bool
    {
        $days = self::days($description);
        $orderDate = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $orderedAt, new DateTimeZone('Europe/Rome'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($days === null || $orderDate === false || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) {
            return false;
        }

        // The purchase date is day zero. Allow the whole final production day,
        // counting Monday-Friday; there is no public-holiday calendar here.
        $expiresAt = $orderDate->setTime(0, 0)->modify("+{$days} weekdays")->modify('+1 day');

        return $now >= $expiresAt;
    }
}
