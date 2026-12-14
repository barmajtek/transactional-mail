<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Testing;

use BarmajTek\TransactionalMail\Contracts\Clock;
use DateInterval;
use DateTimeImmutable;

final class FrozenClock implements Clock
{
    public function __construct(
        private DateTimeImmutable $current,
    ) {}

    public function now(): DateTimeImmutable
    {
        return $this->current;
    }

    public function advance(DateInterval|string $interval): void
    {
        $this->current = $this->current->add(
            is_string($interval) ? new DateInterval($interval) : $interval,
        );
    }

    public function set(DateTimeImmutable $current): void
    {
        $this->current = $current;
    }
}
