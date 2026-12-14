<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Enums;

enum Priority: string
{
    case Background = 'background';
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
    case Critical = 'critical';

    public function rank(): int
    {
        return match ($this) {
            self::Background, self::Low => 0,
            self::Normal => 1,
            self::High => 2,
            self::Critical => 3,
        };
    }
}
