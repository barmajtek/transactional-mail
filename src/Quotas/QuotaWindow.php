<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Quotas;

use DateTimeImmutable;
use DateTimeZone;

final class QuotaWindow
{
    public static function dailyBucket(DateTimeImmutable $now, string $timezone): string
    {
        return $now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
    }

    public static function monthlyBucket(DateTimeImmutable $now, string $timezone): string
    {
        return $now->setTimezone(new DateTimeZone($timezone))->format('Y-m');
    }

    public static function dailyReset(DateTimeImmutable $now, string $timezone): DateTimeImmutable
    {
        $zone = new DateTimeZone($timezone);

        return $now->setTimezone($zone)->setTime(0, 0)->modify('+1 day');
    }

    public static function monthlyReset(DateTimeImmutable $now, string $timezone): DateTimeImmutable
    {
        $zone = new DateTimeZone($timezone);

        return $now->setTimezone($zone)->modify('first day of next month')->setTime(0, 0);
    }
}
