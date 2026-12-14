<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use DateTimeImmutable;

final readonly class RemoteReadinessReport
{
    /**
     * @param  array<string, string|bool|null>  $evidence
     */
    public function __construct(
        public string $profileId,
        public string $provider,
        public bool $ready,
        public string $code,
        public array $evidence,
        public DateTimeImmutable $checkedAt,
    ) {}
}
