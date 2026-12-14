<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Quotas;

use BarmajTek\TransactionalMail\Contracts\Clock;
use BarmajTek\TransactionalMail\Contracts\QuotaLedger;
use BarmajTek\TransactionalMail\Contracts\RedisStore;
use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\Enums\SendStatus;
use BarmajTek\TransactionalMail\Exceptions\QuotaUnavailableException;
use BarmajTek\TransactionalMail\Support\Assert;
use BarmajTek\TransactionalMail\Support\Redactor;
use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use BarmajTek\TransactionalMail\ValueObjects\ProviderCapabilities;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use BarmajTek\TransactionalMail\ValueObjects\QuotaReservation;
use BarmajTek\TransactionalMail\ValueObjects\QuotaSnapshot;
use BarmajTek\TransactionalMail\ValueObjects\SendOutcome;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

final readonly class RedisQuotaLedger implements QuotaLedger
{
    private const RESERVE_SCRIPT = <<<'LUA'
local count = tonumber(ARGV[1])
local daily_limit = tonumber(ARGV[2])
local monthly_limit = tonumber(ARGV[3])
local app_daily_limit = tonumber(ARGV[4])
local app_monthly_limit = tonumber(ARGV[5])
local reserve = tonumber(ARGV[6])
local daily = tonumber(redis.call('GET', KEYS[1]) or '0')
local monthly = tonumber(redis.call('GET', KEYS[2]) or '0')
local app_daily = tonumber(redis.call('GET', KEYS[3]) or '0')
local app_monthly = tonumber(redis.call('GET', KEYS[4]) or '0')

if daily_limit >= 0 and daily + count > math.max(0, daily_limit - reserve) then return 0 end
if monthly_limit >= 0 and monthly + count > math.max(0, monthly_limit - reserve) then return 0 end
if app_daily_limit >= 0 and app_daily + count > app_daily_limit then return 0 end
if app_monthly_limit >= 0 and app_monthly + count > app_monthly_limit then return 0 end

redis.call('INCRBY', KEYS[1], count)
redis.call('INCRBY', KEYS[2], count)
redis.call('INCRBY', KEYS[3], count)
redis.call('INCRBY', KEYS[4], count)
redis.call('EXPIRE', KEYS[1], tonumber(ARGV[7]))
redis.call('EXPIRE', KEYS[2], tonumber(ARGV[8]))
redis.call('EXPIRE', KEYS[3], tonumber(ARGV[7]))
redis.call('EXPIRE', KEYS[4], tonumber(ARGV[8]))
redis.call('SETEX', KEYS[5], tonumber(ARGV[9]), ARGV[10])
return 1
LUA;

    private const RELEASE_SCRIPT = <<<'LUA'
if redis.call('EXISTS', KEYS[5]) == 0 then return 0 end
redis.call('DEL', KEYS[5])
local count = tonumber(ARGV[1])
for index = 1, 4 do
    local value = tonumber(redis.call('GET', KEYS[index]) or '0')
    redis.call('SET', KEYS[index], math.max(0, value - count), 'KEEPTTL')
end
return 1
LUA;

    private const CIRCUIT_FAILURE_SCRIPT = <<<'LUA'
local failures = redis.call('INCR', KEYS[1])
redis.call('EXPIRE', KEYS[1], tonumber(ARGV[1]))
if failures >= tonumber(ARGV[2]) then
    redis.call('SETEX', KEYS[2], tonumber(ARGV[3]), ARGV[4])
end
return failures
LUA;

    public function __construct(
        private RedisStore $redis,
        private Clock $clock,
        private string $namespace = 'transactional-mail',
        private int $streamMaxLength = 10_000,
        private Redactor $redactor = new Redactor,
    ) {
        if (preg_match('/\A[a-zA-Z0-9._:-]{1,80}\z/', $this->namespace) !== 1) {
            throw new InvalidArgumentException('Redis namespace contains invalid characters.');
        }

        Assert::positive($this->streamMaxLength, 'streamMaxLength');
    }

    public function snapshot(ProviderProfile $profile, ?string $applicationId = null): QuotaSnapshot
    {
        try {
            $now = $this->clock->now();
            $dailyBucket = QuotaWindow::dailyBucket($now, $profile->resetTimezone);
            $monthlyBucket = QuotaWindow::monthlyBucket($now, $profile->resetTimezone);
            $perApplicationDaily = [];
            $perApplicationMonthly = [];

            if ($applicationId !== null) {
                $perApplicationDaily[$applicationId] = $this->integer(
                    $this->redis->get($this->appDailyKey($profile, $applicationId, $dailyBucket)),
                );
                $perApplicationMonthly[$applicationId] = $this->integer(
                    $this->redis->get($this->appMonthlyKey($profile, $applicationId, $monthlyBucket)),
                );
            }

            $openUntilTimestamp = $this->integer($this->redis->get($this->circuitOpenKey($profile)));
            if ($this->redis->exists($this->manualQuarantineKey($profile))) {
                $openUntilTimestamp = (new DateTimeImmutable('9999-12-31T23:59:59+00:00'))
                    ->getTimestamp();
            }

            return new QuotaSnapshot(
                profileId: $profile->id,
                dailyUsed: $this->integer($this->redis->get($this->dailyKey($profile, $dailyBucket))),
                monthlyUsed: $this->integer($this->redis->get($this->monthlyKey($profile, $monthlyBucket))),
                dailyLimit: $profile->usableDailyLimit(),
                monthlyLimit: $profile->usableMonthlyLimit(),
                perApplicationDaily: $perApplicationDaily,
                perApplicationMonthly: $perApplicationMonthly,
                dailyResetsAt: QuotaWindow::dailyReset($now, $profile->resetTimezone),
                monthlyResetsAt: QuotaWindow::monthlyReset($now, $profile->resetTimezone),
                circuitFailures: $this->integer($this->redis->get($this->circuitFailuresKey($profile))),
                circuitOpenUntil: $openUntilTimestamp > 0
                    ? (new DateTimeImmutable)->setTimestamp($openUntilTimestamp)
                    : null,
            );
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    public function reserve(
        ProviderProfile $profile,
        MessageContext $context,
        int $recipientCount,
    ): ?QuotaReservation {
        Assert::positive($recipientCount, 'recipientCount');

        try {
            $now = $this->clock->now();
            $dailyBucket = QuotaWindow::dailyBucket($now, $profile->resetTimezone);
            $monthlyBucket = QuotaWindow::monthlyBucket($now, $profile->resetTimezone);
            $reservation = new QuotaReservation(
                id: 'r'.bin2hex(random_bytes(16)),
                profileId: $profile->id,
                applicationId: $context->applicationId,
                recipientCount: $recipientCount,
                dailyBucket: $dailyBucket,
                monthlyBucket: $monthlyBucket,
                expiresAt: $now->modify('+15 minutes'),
            );
            [$appDailyLimit, $appMonthlyLimit] = $this->applicationLimits($profile, $context);
            $dailyReset = QuotaWindow::dailyReset($now, $profile->resetTimezone);
            $monthlyReset = QuotaWindow::monthlyReset($now, $profile->resetTimezone);
            $reserve = $context->priority === Priority::Critical ? 0 : $profile->priorityReserve;
            $payload = json_encode([
                'profile' => $this->segment($profile->id),
                'application' => $this->segment($context->applicationId),
                'count' => $recipientCount,
            ], JSON_THROW_ON_ERROR);

            $result = $this->redis->evaluate(self::RESERVE_SCRIPT, [
                $this->dailyKey($profile, $dailyBucket),
                $this->monthlyKey($profile, $monthlyBucket),
                $this->appDailyKey($profile, $context->applicationId, $dailyBucket),
                $this->appMonthlyKey($profile, $context->applicationId, $monthlyBucket),
                $this->reservationKey($reservation),
            ], [
                $recipientCount,
                $profile->usableDailyLimit() ?? -1,
                $profile->usableMonthlyLimit() ?? -1,
                $appDailyLimit,
                $appMonthlyLimit,
                $reserve,
                max(60, $dailyReset->getTimestamp() - $now->getTimestamp() + 3600),
                max(60, $monthlyReset->getTimestamp() - $now->getTimestamp() + 3600),
                900,
                $payload,
            ]);

            return (int) $result === 1 ? $reservation : null;
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    public function commit(QuotaReservation $reservation): void
    {
        try {
            $this->redis->delete($this->reservationKey($reservation));
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    public function release(QuotaReservation $reservation): void
    {
        try {
            $profile = $this->profileStub($reservation->profileId);
            $this->redis->evaluate(self::RELEASE_SCRIPT, [
                $this->dailyKey($profile, $reservation->dailyBucket),
                $this->monthlyKey($profile, $reservation->monthlyBucket),
                $this->appDailyKey($profile, $reservation->applicationId, $reservation->dailyBucket),
                $this->appMonthlyKey($profile, $reservation->applicationId, $reservation->monthlyBucket),
                $this->reservationKey($reservation),
            ], [$reservation->recipientCount]);
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    public function recordCircuitOutcome(ProviderProfile $profile, SendOutcome $outcome): void
    {
        try {
            if ($outcome->status === SendStatus::Accepted) {
                $this->redis->delete($this->circuitFailuresKey($profile));
                $this->redis->delete($this->circuitOpenKey($profile));

                return;
            }

            if (! in_array($outcome->status, [SendStatus::TransientRejection, SendStatus::Ambiguous], true)) {
                return;
            }

            $now = $this->clock->now();
            $this->redis->evaluate(self::CIRCUIT_FAILURE_SCRIPT, [
                $this->circuitFailuresKey($profile),
                $this->circuitOpenKey($profile),
            ], [
                max(3600, $profile->circuitCooldownSeconds * 2),
                $profile->circuitFailureThreshold,
                $profile->circuitCooldownSeconds,
                $now->getTimestamp() + $profile->circuitCooldownSeconds,
            ]);
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    public function quarantine(ProviderProfile $profile, string $reason): void
    {
        Assert::nonEmpty($reason, 'reason');

        try {
            $this->redis->set(
                $this->manualQuarantineKey($profile),
                hash('sha256', $reason),
                315_360_000,
            );
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    public function releaseQuarantine(ProviderProfile $profile): void
    {
        try {
            $this->redis->delete($this->manualQuarantineKey($profile));
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    public function anySuppressed(array $recipientHashes): bool
    {
        try {
            foreach ($recipientHashes as $hash) {
                $this->validateRecipientHash($hash);

                if ($this->redis->exists($this->suppressionKey($hash))) {
                    return true;
                }
            }

            return false;
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    public function suppress(string $recipientHash, DateTimeImmutable $until, string $reason): void
    {
        $this->validateRecipientHash($recipientHash);
        Assert::identifier($reason, 'reason');

        try {
            $ttl = max(1, $until->getTimestamp() - $this->clock->now()->getTimestamp());
            $this->redis->set(
                $this->suppressionKey($recipientHash),
                json_encode(['reason' => $reason], JSON_THROW_ON_ERROR),
                $ttl,
            );
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    public function releaseSuppression(string $recipientHash): void
    {
        $this->validateRecipientHash($recipientHash);

        try {
            $this->redis->delete($this->suppressionKey($recipientHash));
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    public function publish(string $event, array $fields): void
    {
        Assert::identifier($event, 'event');

        try {
            $this->redis->appendToStream(
                $this->key('events'),
                [
                    'event' => $event,
                    'occurred_at' => $this->clock->now()->format(DATE_ATOM),
                    ...$this->redactor->fields($fields),
                ],
                $this->streamMaxLength,
            );
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    /**
     * @return array{int, int}
     */
    private function applicationLimits(ProviderProfile $profile, MessageContext $context): array
    {
        if ($profile->allowBorrowing || $profile->applicationWeights === []) {
            return [-1, -1];
        }

        $weight = $profile->applicationWeight($context->applicationId);
        $totalWeight = $profile->totalApplicationWeight()
            + (array_key_exists($context->applicationId, $profile->applicationWeights) ? 0.0 : 1.0);

        return [
            $profile->usableDailyLimit() === null
                ? -1
                : (int) floor($profile->usableDailyLimit() * ($weight / $totalWeight)),
            $profile->usableMonthlyLimit() === null
                ? -1
                : (int) floor($profile->usableMonthlyLimit() * ($weight / $totalWeight)),
        ];
    }

    private function dailyKey(ProviderProfile $profile, string $bucket): string
    {
        return $this->key('profile', $this->segment($profile->id), 'daily', $bucket, 'total');
    }

    private function monthlyKey(ProviderProfile $profile, string $bucket): string
    {
        return $this->key('profile', $this->segment($profile->id), 'monthly', $bucket, 'total');
    }

    private function appDailyKey(ProviderProfile $profile, string $applicationId, string $bucket): string
    {
        return $this->key(
            'profile',
            $this->segment($profile->id),
            'daily',
            $bucket,
            'app',
            $this->segment($applicationId),
        );
    }

    private function appMonthlyKey(ProviderProfile $profile, string $applicationId, string $bucket): string
    {
        return $this->key(
            'profile',
            $this->segment($profile->id),
            'monthly',
            $bucket,
            'app',
            $this->segment($applicationId),
        );
    }

    private function reservationKey(QuotaReservation $reservation): string
    {
        return $this->key('reservation', $reservation->id);
    }

    private function circuitFailuresKey(ProviderProfile $profile): string
    {
        return $this->key('profile', $this->segment($profile->id), 'circuit', 'failures');
    }

    private function circuitOpenKey(ProviderProfile $profile): string
    {
        return $this->key('profile', $this->segment($profile->id), 'circuit', 'open-until');
    }

    private function manualQuarantineKey(ProviderProfile $profile): string
    {
        return $this->key('profile', $this->segment($profile->id), 'circuit', 'manual');
    }

    private function suppressionKey(string $recipientHash): string
    {
        return $this->key('suppression', $recipientHash);
    }

    private function key(string ...$segments): string
    {
        return implode(':', [$this->namespace, 'v1', ...$segments]);
    }

    private function segment(string $value): string
    {
        return substr(hash('sha256', $value), 0, 20);
    }

    private function integer(?string $value): int
    {
        return $value === null ? 0 : max(0, (int) $value);
    }

    private function validateRecipientHash(string $hash): void
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $hash) !== 1) {
            throw new InvalidArgumentException('Suppression keys must be SHA-256 hashes.');
        }
    }

    private function unavailable(Throwable $exception): QuotaUnavailableException
    {
        if ($exception instanceof QuotaUnavailableException) {
            return $exception;
        }

        return new QuotaUnavailableException(
            'The Redis quota ledger is unavailable; delivery is closed.',
            previous: $exception,
        );
    }

    private function profileStub(string $profileId): ProviderProfile
    {
        return new ProviderProfile(
            id: $profileId,
            provider: 'internal',
            credentialId: 'internal',
            enabled: true,
            capabilities: new ProviderCapabilities,
            dailyLimit: null,
            monthlyLimit: null,
        );
    }
}
