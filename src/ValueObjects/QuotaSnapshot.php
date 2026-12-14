<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use BarmajTek\TransactionalMail\Support\Assert;
use DateTimeImmutable;

final readonly class QuotaSnapshot
{
    /**
     * @param  array<string, int>  $perApplicationDaily
     * @param  array<string, int>  $perApplicationMonthly
     */
    public function __construct(
        public string $profileId,
        public int $dailyUsed,
        public int $monthlyUsed,
        public ?int $dailyLimit,
        public ?int $monthlyLimit,
        public array $perApplicationDaily,
        public array $perApplicationMonthly,
        public DateTimeImmutable $dailyResetsAt,
        public DateTimeImmutable $monthlyResetsAt,
        public int $circuitFailures = 0,
        public ?DateTimeImmutable $circuitOpenUntil = null,
    ) {
        Assert::identifier($this->profileId, 'profileId');
        Assert::nonNegative($this->dailyUsed, 'dailyUsed');
        Assert::nonNegative($this->monthlyUsed, 'monthlyUsed');
    }

    public function dailyRemaining(): ?int
    {
        return $this->dailyLimit === null ? null : max(0, $this->dailyLimit - $this->dailyUsed);
    }

    public function monthlyRemaining(): ?int
    {
        return $this->monthlyLimit === null ? null : max(0, $this->monthlyLimit - $this->monthlyUsed);
    }

    public function isCircuitOpen(DateTimeImmutable $now): bool
    {
        return $this->circuitOpenUntil !== null && $this->circuitOpenUntil > $now;
    }
}
