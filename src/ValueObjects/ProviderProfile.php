<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use BarmajTek\TransactionalMail\Support\Assert;
use DateTimeZone;
use InvalidArgumentException;

final readonly class ProviderProfile
{
    /**
     * @param  array<string, float|int>  $applicationWeights
     */
    public function __construct(
        public string $id,
        public string $provider,
        public string $credentialId,
        public bool $enabled,
        public ProviderCapabilities $capabilities,
        public ?int $dailyLimit,
        public ?int $monthlyLimit,
        public float $safetyMarginRatio = 0.05,
        public int $safetyMarginMinimum = 0,
        public int $priorityReserve = 0,
        public float $routingWeight = 1.0,
        public array $applicationWeights = [],
        public bool $allowBorrowing = true,
        public string $resetTimezone = 'UTC',
        public int $circuitFailureThreshold = 3,
        public int $circuitCooldownSeconds = 300,
        public ?string $endpoint = null,
    ) {
        Assert::identifier($this->id, 'id');
        Assert::identifier($this->provider, 'provider');
        Assert::identifier($this->credentialId, 'credentialId');

        if ($this->dailyLimit !== null) {
            Assert::positive($this->dailyLimit, 'dailyLimit');
        }

        if ($this->monthlyLimit !== null) {
            Assert::positive($this->monthlyLimit, 'monthlyLimit');
        }

        if ($this->safetyMarginRatio < 0 || $this->safetyMarginRatio >= 1) {
            throw new InvalidArgumentException('safetyMarginRatio must be at least 0 and less than 1.');
        }

        Assert::nonNegative($this->safetyMarginMinimum, 'safetyMarginMinimum');
        Assert::nonNegative($this->priorityReserve, 'priorityReserve');
        Assert::positive($this->circuitFailureThreshold, 'circuitFailureThreshold');
        Assert::positive($this->circuitCooldownSeconds, 'circuitCooldownSeconds');

        if ($this->routingWeight <= 0) {
            throw new InvalidArgumentException('routingWeight must be greater than zero.');
        }

        foreach ($this->applicationWeights as $applicationId => $weight) {
            Assert::identifier($applicationId, 'applicationWeights key');

            if ((float) $weight <= 0) {
                throw new InvalidArgumentException('Application weights must be greater than zero.');
            }
        }

        new DateTimeZone($this->resetTimezone);
    }

    public function usableDailyLimit(): ?int
    {
        return $this->usableLimit($this->dailyLimit);
    }

    public function usableMonthlyLimit(): ?int
    {
        return $this->usableLimit($this->monthlyLimit);
    }

    public function applicationWeight(string $applicationId): float
    {
        return (float) ($this->applicationWeights[$applicationId] ?? 1.0);
    }

    public function totalApplicationWeight(): float
    {
        return array_sum(array_map(
            static fn (float|int $weight): float => (float) $weight,
            $this->applicationWeights,
        )) ?: 1.0;
    }

    private function usableLimit(?int $limit): ?int
    {
        if ($limit === null) {
            return null;
        }

        $margin = max($this->safetyMarginMinimum, (int) ceil($limit * $this->safetyMarginRatio));

        return max(0, $limit - $margin);
    }
}
