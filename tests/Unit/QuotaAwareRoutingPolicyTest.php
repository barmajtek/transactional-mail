<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\Quotas\InMemoryQuotaLedger;
use BarmajTek\TransactionalMail\Routing\QuotaAwareRoutingPolicy;
use BarmajTek\TransactionalMail\Testing\FrozenClock;
use BarmajTek\TransactionalMail\Tests\Support\ArrayProfileRepository;
use BarmajTek\TransactionalMail\Tests\Support\TestFactory;

it('selects deterministically and prefers healthy capacity that expires soon', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T20:00:00+00:00'));
    $brevo = TestFactory::profile('brevo', 'brevo', daily: 300, monthly: null, weight: 1.1);
    $resend = TestFactory::profile('resend', 'resend', daily: 100, monthly: 3000);
    $ledger = new InMemoryQuotaLedger($clock);
    $policy = new QuotaAwareRoutingPolicy(
        new ArrayProfileRepository([$resend, $brevo]),
        $ledger,
        $clock,
    );
    $message = TestFactory::message('stable-route-key');

    $first = $policy->candidates($message);
    $second = $policy->candidates($message);

    expect(array_map(fn ($candidate) => $candidate->profile->id, $first))
        ->toBe(array_map(fn ($candidate) => $candidate->profile->id, $second))
        ->and($first[0]->profile->id)->toBe('brevo')
        ->and($first[0]->eligible)->toBeTrue();
});

it('preserves critical capacity and rejects expired messages', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T10:00:00+00:00'));
    $profile = TestFactory::profile(
        'resend',
        'resend',
        daily: 10,
        monthly: 100,
        reserve: 3,
    );
    $ledger = new InMemoryQuotaLedger($clock);
    $policy = new QuotaAwareRoutingPolicy(
        new ArrayProfileRepository([$profile]),
        $ledger,
        $clock,
    );

    for ($index = 0; $index < 7; $index++) {
        $reservation = $ledger->reserve(
            $profile,
            TestFactory::message('normal-'.$index)->context,
            1,
        );
        expect($reservation)->not->toBeNull();
        if ($reservation === null) {
            throw new RuntimeException('Expected a quota reservation.');
        }
        $ledger->commit($reservation);
    }

    $normal = $policy->candidates(TestFactory::message('normal-overflow'));
    $critical = $policy->candidates(TestFactory::message(
        'critical',
        Priority::Critical,
    ));
    $expired = $policy->candidates(TestFactory::message(
        'expired',
        deadline: $clock->now()->modify('-1 second'),
    ));

    expect($normal[0]->eligible)->toBeFalse()
        ->and($normal[0]->reasons)->toContain('daily_quota_unavailable')
        ->and($critical[0]->eligible)->toBeTrue()
        ->and($expired[0]->eligible)->toBeFalse()
        ->and($expired[0]->reasons)->toContain('deadline_expired');
});

it('enforces configured application fairness when borrowing is disabled', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T10:00:00+00:00'));
    $profile = TestFactory::profile(
        'mailjet',
        'mailjet',
        daily: 10,
        monthly: 100,
        applicationWeights: ['test-app' => 1, 'other-app' => 1],
        allowBorrowing: false,
    );
    $ledger = new InMemoryQuotaLedger($clock);

    for ($index = 0; $index < 5; $index++) {
        $reservation = $ledger->reserve(
            $profile,
            TestFactory::message('fair-'.$index)->context,
            1,
        );
        expect($reservation)->not->toBeNull();
        if ($reservation === null) {
            throw new RuntimeException('Expected a quota reservation.');
        }
        $ledger->commit($reservation);
    }

    expect($ledger->reserve(
        $profile,
        TestFactory::message('fair-overflow')->context,
        1,
    ))->toBeNull();
});
