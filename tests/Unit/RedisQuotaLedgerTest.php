<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Exceptions\QuotaUnavailableException;
use BarmajTek\TransactionalMail\Quotas\RedisQuotaLedger;
use BarmajTek\TransactionalMail\Testing\FakeRedisStore;
use BarmajTek\TransactionalMail\Testing\FrozenClock;
use BarmajTek\TransactionalMail\Tests\Support\TestFactory;

it('uses atomic namespaced reservations without placing application IDs or PII in keys', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T10:00:00+00:00'));
    $redis = new FakeRedisStore;
    $ledger = new RedisQuotaLedger(
        $redis,
        $clock,
        'transactional-mail',
    );
    $profile = TestFactory::profile('shared-resend-profile', 'resend');
    $message = TestFactory::message();

    $reservation = $ledger->reserve($profile, $message->context, 1);
    $evaluation = $redis->evaluations()[0];
    $keys = implode('|', $evaluation['keys']);

    expect($reservation)->not->toBeNull()
        ->and($keys)->toContain('transactional-mail:v1:')
        ->and($keys)->not->toContain('test-app')
        ->and($keys)->not->toContain('recipient-1@example.com')
        ->and($keys)->not->toContain('shared-resend-profile');
});

it('redacts sensitive telemetry fields before appending to Redis streams', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T10:00:00+00:00'));
    $redis = new FakeRedisStore;
    $ledger = new RedisQuotaLedger($redis, $clock, 'transactional-mail');

    $ledger->publish('delivery_outcome', [
        'provider' => 'resend',
        'recipient_email' => 'private@example.com',
        'subject' => 'Private subject',
        'status' => 'accepted',
    ]);

    $fields = $redis->streams()[0]['fields'];
    expect($fields['provider'])->toBe('resend')
        ->and($fields['status'])->toBe('accepted')
        ->and($fields['recipient_email'])->toBe('[REDACTED]')
        ->and($fields['subject'])->toBe('[REDACTED]');
});

it('fails closed when the Redis reservation cannot be evaluated', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T10:00:00+00:00'));
    $redis = (new FakeRedisStore)->evaluateUsing(
        static fn () => throw new RuntimeException('connection failed with private@example.com'),
    );
    $ledger = new RedisQuotaLedger($redis, $clock, 'transactional-mail');

    expect(fn () => $ledger->reserve(
        TestFactory::profile('resend', 'resend'),
        TestFactory::message()->context,
        1,
    ))->toThrow(
        QuotaUnavailableException::class,
        'The Redis quota ledger is unavailable; delivery is closed.',
    );
});
