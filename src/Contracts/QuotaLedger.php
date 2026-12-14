<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Contracts;

use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use BarmajTek\TransactionalMail\ValueObjects\QuotaReservation;
use BarmajTek\TransactionalMail\ValueObjects\QuotaSnapshot;
use BarmajTek\TransactionalMail\ValueObjects\SendOutcome;
use DateTimeImmutable;

interface QuotaLedger
{
    public function snapshot(ProviderProfile $profile, ?string $applicationId = null): QuotaSnapshot;

    public function reserve(
        ProviderProfile $profile,
        MessageContext $context,
        int $recipientCount,
    ): ?QuotaReservation;

    public function commit(QuotaReservation $reservation): void;

    public function release(QuotaReservation $reservation): void;

    public function recordCircuitOutcome(ProviderProfile $profile, SendOutcome $outcome): void;

    public function quarantine(ProviderProfile $profile, string $reason): void;

    public function releaseQuarantine(ProviderProfile $profile): void;

    /**
     * @param  list<string>  $recipientHashes
     */
    public function anySuppressed(array $recipientHashes): bool;

    public function suppress(string $recipientHash, DateTimeImmutable $until, string $reason): void;

    public function releaseSuppression(string $recipientHash): void;

    /**
     * @param  array<string, bool|float|int|string|null>  $fields
     */
    public function publish(string $event, array $fields): void;
}
