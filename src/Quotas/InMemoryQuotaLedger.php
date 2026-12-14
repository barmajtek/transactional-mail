<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Quotas;

use BarmajTek\TransactionalMail\Contracts\Clock;
use BarmajTek\TransactionalMail\Contracts\QuotaLedger;
use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\Enums\SendStatus;
use BarmajTek\TransactionalMail\Support\Assert;
use BarmajTek\TransactionalMail\Support\Redactor;
use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use BarmajTek\TransactionalMail\ValueObjects\QuotaReservation;
use BarmajTek\TransactionalMail\ValueObjects\QuotaSnapshot;
use BarmajTek\TransactionalMail\ValueObjects\SendOutcome;
use DateTimeImmutable;
use InvalidArgumentException;

final class InMemoryQuotaLedger implements QuotaLedger
{
    /**
     * @var array<string, array<string, array{total: int, apps: array<string, int>}>>
     */
    private array $daily = [];

    /**
     * @var array<string, array<string, array{total: int, apps: array<string, int>}>>
     */
    private array $monthly = [];

    /**
     * @var array<string, QuotaReservation>
     */
    private array $reservations = [];

    /**
     * @var array<string, array{failures: int, open_until: DateTimeImmutable|null}>
     */
    private array $circuits = [];

    /**
     * @var array<string, string>
     */
    private array $quarantines = [];

    /**
     * @var array<string, array{until: DateTimeImmutable, reason: string}>
     */
    private array $suppressions = [];

    /**
     * @var list<array{event: string, fields: array<string, bool|float|int|string|null>}>
     */
    private array $events = [];

    public function __construct(
        private readonly Clock $clock,
        private readonly Redactor $redactor = new Redactor,
    ) {}

    public function snapshot(ProviderProfile $profile, ?string $applicationId = null): QuotaSnapshot
    {
        $this->releaseExpiredReservations();
        $now = $this->clock->now();
        $dailyBucket = QuotaWindow::dailyBucket($now, $profile->resetTimezone);
        $monthlyBucket = QuotaWindow::monthlyBucket($now, $profile->resetTimezone);
        $daily = $this->daily[$profile->id][$dailyBucket] ?? ['total' => 0, 'apps' => []];
        $monthly = $this->monthly[$profile->id][$monthlyBucket] ?? ['total' => 0, 'apps' => []];
        $circuit = $this->circuits[$profile->id] ?? ['failures' => 0, 'open_until' => null];
        if (isset($this->quarantines[$profile->id])) {
            $circuit['open_until'] = new DateTimeImmutable('9999-12-31T23:59:59+00:00');
        }

        return new QuotaSnapshot(
            profileId: $profile->id,
            dailyUsed: $daily['total'],
            monthlyUsed: $monthly['total'],
            dailyLimit: $profile->usableDailyLimit(),
            monthlyLimit: $profile->usableMonthlyLimit(),
            perApplicationDaily: $daily['apps'],
            perApplicationMonthly: $monthly['apps'],
            dailyResetsAt: QuotaWindow::dailyReset($now, $profile->resetTimezone),
            monthlyResetsAt: QuotaWindow::monthlyReset($now, $profile->resetTimezone),
            circuitFailures: $circuit['failures'],
            circuitOpenUntil: $circuit['open_until'],
        );
    }

    public function reserve(
        ProviderProfile $profile,
        MessageContext $context,
        int $recipientCount,
    ): ?QuotaReservation {
        Assert::positive($recipientCount, 'recipientCount');
        $snapshot = $this->snapshot($profile, $context->applicationId);

        if (! $this->fits($profile, $context, $snapshot, $recipientCount)) {
            return null;
        }

        $now = $this->clock->now();
        $dailyBucket = QuotaWindow::dailyBucket($now, $profile->resetTimezone);
        $monthlyBucket = QuotaWindow::monthlyBucket($now, $profile->resetTimezone);
        $this->increment($this->daily, $profile->id, $dailyBucket, $context->applicationId, $recipientCount);
        $this->increment($this->monthly, $profile->id, $monthlyBucket, $context->applicationId, $recipientCount);

        $reservation = new QuotaReservation(
            id: 'r'.bin2hex(random_bytes(16)),
            profileId: $profile->id,
            applicationId: $context->applicationId,
            recipientCount: $recipientCount,
            dailyBucket: $dailyBucket,
            monthlyBucket: $monthlyBucket,
            expiresAt: $now->modify('+15 minutes'),
        );
        $this->reservations[$reservation->id] = $reservation;

        return $reservation;
    }

    public function commit(QuotaReservation $reservation): void
    {
        unset($this->reservations[$reservation->id]);
    }

    public function release(QuotaReservation $reservation): void
    {
        if (! isset($this->reservations[$reservation->id])) {
            return;
        }

        unset($this->reservations[$reservation->id]);
        $this->decrement(
            $this->daily,
            $reservation->profileId,
            $reservation->dailyBucket,
            $reservation->applicationId,
            $reservation->recipientCount,
        );
        $this->decrement(
            $this->monthly,
            $reservation->profileId,
            $reservation->monthlyBucket,
            $reservation->applicationId,
            $reservation->recipientCount,
        );
    }

    public function recordCircuitOutcome(ProviderProfile $profile, SendOutcome $outcome): void
    {
        if ($outcome->status === SendStatus::Accepted) {
            $this->circuits[$profile->id] = ['failures' => 0, 'open_until' => null];

            return;
        }

        if (! in_array($outcome->status, [SendStatus::TransientRejection, SendStatus::Ambiguous], true)) {
            return;
        }

        $state = $this->circuits[$profile->id] ?? ['failures' => 0, 'open_until' => null];
        $failures = $state['failures'] + 1;
        $openUntil = $failures >= $profile->circuitFailureThreshold
            ? $this->clock->now()->modify(sprintf('+%d seconds', $profile->circuitCooldownSeconds))
            : null;
        $this->circuits[$profile->id] = ['failures' => $failures, 'open_until' => $openUntil];
    }

    public function quarantine(ProviderProfile $profile, string $reason): void
    {
        $this->quarantines[$profile->id] = Assert::nonEmpty($reason, 'reason');
    }

    public function releaseQuarantine(ProviderProfile $profile): void
    {
        unset($this->quarantines[$profile->id]);
    }

    public function anySuppressed(array $recipientHashes): bool
    {
        $now = $this->clock->now();

        foreach ($recipientHashes as $hash) {
            $this->validateRecipientHash($hash);
            $suppression = $this->suppressions[$hash] ?? null;

            if ($suppression === null) {
                continue;
            }

            if ($suppression['until'] <= $now) {
                unset($this->suppressions[$hash]);

                continue;
            }

            return true;
        }

        return false;
    }

    public function suppress(string $recipientHash, DateTimeImmutable $until, string $reason): void
    {
        $this->validateRecipientHash($recipientHash);
        Assert::identifier($reason, 'reason');
        $this->suppressions[$recipientHash] = ['until' => $until, 'reason' => $reason];
    }

    public function releaseSuppression(string $recipientHash): void
    {
        $this->validateRecipientHash($recipientHash);
        unset($this->suppressions[$recipientHash]);
    }

    public function publish(string $event, array $fields): void
    {
        Assert::identifier($event, 'event');
        $this->events[] = ['event' => $event, 'fields' => $this->redactor->fields($fields)];
    }

    /**
     * @return list<array{event: string, fields: array<string, bool|float|int|string|null>}>
     */
    public function events(): array
    {
        return $this->events;
    }

    private function fits(
        ProviderProfile $profile,
        MessageContext $context,
        QuotaSnapshot $snapshot,
        int $recipientCount,
    ): bool {
        if ($snapshot->isCircuitOpen($this->clock->now())) {
            return false;
        }

        $reserve = $context->priority === Priority::Critical ? 0 : $profile->priorityReserve;

        if ($snapshot->dailyLimit !== null
            && $snapshot->dailyUsed + $recipientCount > max(0, $snapshot->dailyLimit - $reserve)) {
            return false;
        }

        if ($snapshot->monthlyLimit !== null
            && $snapshot->monthlyUsed + $recipientCount > max(0, $snapshot->monthlyLimit - $reserve)) {
            return false;
        }

        if ($profile->allowBorrowing || $profile->applicationWeights === []) {
            return true;
        }

        $weight = $profile->applicationWeight($context->applicationId);
        $totalWeight = $profile->totalApplicationWeight()
            + (array_key_exists($context->applicationId, $profile->applicationWeights) ? 0.0 : 1.0);

        if ($snapshot->dailyLimit !== null) {
            $share = (int) floor($snapshot->dailyLimit * ($weight / $totalWeight));
            $used = $snapshot->perApplicationDaily[$context->applicationId] ?? 0;

            if ($used + $recipientCount > $share) {
                return false;
            }
        }

        if ($snapshot->monthlyLimit !== null) {
            $share = (int) floor($snapshot->monthlyLimit * ($weight / $totalWeight));
            $used = $snapshot->perApplicationMonthly[$context->applicationId] ?? 0;

            if ($used + $recipientCount > $share) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, array<string, array{total: int, apps: array<string, int>}>>  $windows
     */
    private function increment(
        array &$windows,
        string $profileId,
        string $bucket,
        string $applicationId,
        int $count,
    ): void {
        $windows[$profileId][$bucket] ??= ['total' => 0, 'apps' => []];
        $windows[$profileId][$bucket]['total'] += $count;
        $windows[$profileId][$bucket]['apps'][$applicationId] ??= 0;
        $windows[$profileId][$bucket]['apps'][$applicationId] += $count;
    }

    /**
     * @param  array<string, array<string, array{total: int, apps: array<string, int>}>>  $windows
     */
    private function decrement(
        array &$windows,
        string $profileId,
        string $bucket,
        string $applicationId,
        int $count,
    ): void {
        if (! isset($windows[$profileId][$bucket])) {
            return;
        }

        $windows[$profileId][$bucket]['total'] = max(
            0,
            $windows[$profileId][$bucket]['total'] - $count,
        );
        $windows[$profileId][$bucket]['apps'][$applicationId] = max(
            0,
            ($windows[$profileId][$bucket]['apps'][$applicationId] ?? 0) - $count,
        );
    }

    private function releaseExpiredReservations(): void
    {
        $now = $this->clock->now();

        foreach ($this->reservations as $reservation) {
            if ($reservation->expiresAt <= $now) {
                $this->release($reservation);
            }
        }
    }

    private function validateRecipientHash(string $hash): void
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $hash) !== 1) {
            throw new InvalidArgumentException('Suppression keys must be SHA-256 hashes.');
        }
    }
}
