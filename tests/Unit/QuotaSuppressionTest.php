<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Contracts\QuotaLedger;
use BarmajTek\TransactionalMail\Quotas\InMemoryQuotaLedger;
use BarmajTek\TransactionalMail\Quotas\RedisQuotaLedger;
use BarmajTek\TransactionalMail\Testing\FakeRedisStore;
use BarmajTek\TransactionalMail\Testing\FrozenClock;

it('releases an in-memory recipient suppression', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-15T10:00:00+00:00'));
    $ledger = new InMemoryQuotaLedger($clock);
    $recipientHash = hash('sha256', 'private@example.com');

    $ledger->suppress($recipientHash, $clock->now()->modify('+1 day'), 'hard_bounce');

    expect($ledger->anySuppressed([$recipientHash]))->toBeTrue();

    $ledger->releaseSuppression($recipientHash);

    expect($ledger->anySuppressed([$recipientHash]))->toBeFalse();
});

it('releases a Redis recipient suppression without storing plaintext recipients', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-15T10:00:00+00:00'));
    $redis = new FakeRedisStore;
    $ledger = new RedisQuotaLedger($redis, $clock, 'transactional-mail');
    $recipient = 'private@example.com';
    $recipientHash = hash('sha256', $recipient);

    $ledger->suppress($recipientHash, $clock->now()->modify('+1 day'), 'hard_bounce');

    expect($ledger->anySuppressed([$recipientHash]))->toBeTrue()
        ->and(implode('|', array_keys($redis->values())))->not->toContain($recipient);

    $ledger->releaseSuppression($recipientHash);

    expect($ledger->anySuppressed([$recipientHash]))->toBeFalse()
        ->and($redis->values())->toBe([]);
});

it('validates recipient hashes before releasing suppressions', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-15T10:00:00+00:00'));
    $ledgers = [
        new InMemoryQuotaLedger($clock),
        new RedisQuotaLedger(new FakeRedisStore, $clock, 'transactional-mail'),
    ];

    foreach ($ledgers as $ledger) {
        expect($ledger)->toBeInstanceOf(QuotaLedger::class)
            ->and(fn () => $ledger->releaseSuppression(str_repeat('A', 64)))
            ->toThrow(InvalidArgumentException::class, 'Suppression keys must be SHA-256 hashes.');
    }
});
