<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use BarmajTek\TransactionalMail\Support\Assert;
use DateTimeImmutable;

final readonly class ProviderQuotaSignal
{
    public function __construct(
        public ?int $dailyRemaining = null,
        public ?int $monthlyRemaining = null,
        public ?int $genericRemaining = null,
        public ?DateTimeImmutable $resetAt = null,
        public ?int $retryAfterSeconds = null,
    ) {
        foreach ([
            'dailyRemaining' => $this->dailyRemaining,
            'monthlyRemaining' => $this->monthlyRemaining,
            'genericRemaining' => $this->genericRemaining,
            'retryAfterSeconds' => $this->retryAfterSeconds,
        ] as $name => $value) {
            if ($value !== null) {
                Assert::nonNegative($value, $name);
            }
        }
    }
}
