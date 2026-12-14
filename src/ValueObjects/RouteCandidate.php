<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

final readonly class RouteCandidate
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(
        public ProviderProfile $profile,
        public QuotaSnapshot $quota,
        public bool $eligible,
        public float $score,
        public array $reasons = [],
    ) {}
}
