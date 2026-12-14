<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Adapters\AdapterRegistry;
use BarmajTek\TransactionalMail\Enums\SendStatus;
use BarmajTek\TransactionalMail\Ledgers\InMemoryDeliveryLedger;
use BarmajTek\TransactionalMail\Privacy\RecipientHasher;
use BarmajTek\TransactionalMail\Quotas\InMemoryQuotaLedger;
use BarmajTek\TransactionalMail\Routing\QuotaAwareRoutingPolicy;
use BarmajTek\TransactionalMail\Routing\SmartRouter;
use BarmajTek\TransactionalMail\Testing\FrozenClock;
use BarmajTek\TransactionalMail\Testing\InMemoryTelemetrySink;
use BarmajTek\TransactionalMail\Tests\Support\ArrayProfileRepository;
use BarmajTek\TransactionalMail\Tests\Support\StubProviderAdapter;
use BarmajTek\TransactionalMail\Tests\Support\TestFactory;
use BarmajTek\TransactionalMail\ValueObjects\SendOutcome;

it('falls back only after a proven pre-acceptance failure', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T10:00:00+00:00'));
    $primaryProfile = TestFactory::profile('primary', 'primary', weight: 2);
    $secondaryProfile = TestFactory::profile('secondary', 'secondary', weight: 1);
    $primary = new StubProviderAdapter('primary', SendOutcome::rejected(
        SendStatus::Throttled,
        'rate_limited',
        true,
        occurredAt: $clock->now(),
    ));
    $secondary = new StubProviderAdapter(
        'secondary',
        SendOutcome::accepted('secondary-message-id', occurredAt: $clock->now()),
    );
    $ledger = new InMemoryQuotaLedger($clock);
    $deliveries = new InMemoryDeliveryLedger;
    $telemetry = new InMemoryTelemetrySink;
    $router = new SmartRouter(
        new QuotaAwareRoutingPolicy(
            new ArrayProfileRepository([$primaryProfile, $secondaryProfile]),
            $ledger,
            $clock,
        ),
        new AdapterRegistry([$primary, $secondary]),
        $ledger,
        $deliveries,
        $telemetry,
        new RecipientHasher(str_repeat('h', 32)),
        $clock,
        true,
    );

    $message = TestFactory::message();
    $outcome = $router->send($message);
    $duplicate = $router->send($message);

    expect($outcome->status)->toBe(SendStatus::Accepted)
        ->and($outcome->providerMessageId)->toBe('secondary-message-id')
        ->and($duplicate->providerMessageId)->toBe('secondary-message-id')
        ->and($primary->attempts())->toHaveCount(1)
        ->and($secondary->attempts())->toHaveCount(1)
        ->and($ledger->snapshot($primaryProfile)->dailyUsed)->toBe(0)
        ->and($ledger->snapshot($secondaryProfile)->dailyUsed)->toBe(1)
        ->and($telemetry->events())->toHaveCount(2);
});

it('halts cross-provider fallback when the first outcome is ambiguous', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T10:00:00+00:00'));
    $primaryProfile = TestFactory::profile('primary', 'primary', weight: 2);
    $secondaryProfile = TestFactory::profile('secondary', 'secondary');
    $primary = new StubProviderAdapter('primary', SendOutcome::rejected(
        SendStatus::Ambiguous,
        'network_outcome_unknown',
        false,
        occurredAt: $clock->now(),
    ));
    $secondary = new StubProviderAdapter(
        'secondary',
        SendOutcome::accepted('must-not-send', occurredAt: $clock->now()),
    );
    $ledger = new InMemoryQuotaLedger($clock);
    $router = new SmartRouter(
        new QuotaAwareRoutingPolicy(
            new ArrayProfileRepository([$primaryProfile, $secondaryProfile]),
            $ledger,
            $clock,
        ),
        new AdapterRegistry([$primary, $secondary]),
        $ledger,
        new InMemoryDeliveryLedger,
        new InMemoryTelemetrySink,
        new RecipientHasher(str_repeat('h', 32)),
        $clock,
        true,
    );

    $outcome = $router->send(TestFactory::message());

    expect($outcome->status)->toBe(SendStatus::Ambiguous)
        ->and($primary->attempts())->toHaveCount(1)
        ->and($secondary->attempts())->toHaveCount(0)
        ->and($ledger->snapshot($primaryProfile)->dailyUsed)->toBe(1);
});

it('rejects suppressed recipients before any provider attempt', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T10:00:00+00:00'));
    $profile = TestFactory::profile('resend', 'resend');
    $adapter = new StubProviderAdapter(
        'resend',
        SendOutcome::accepted('must-not-send', occurredAt: $clock->now()),
    );
    $ledger = new InMemoryQuotaLedger($clock);
    $hasher = new RecipientHasher(str_repeat('h', 32));
    $message = TestFactory::message();
    $ledger->suppress(
        $hasher->message($message)[0],
        $clock->now()->modify('+1 year'),
        'hard_bounce',
    );
    $router = new SmartRouter(
        new QuotaAwareRoutingPolicy(new ArrayProfileRepository([$profile]), $ledger, $clock),
        new AdapterRegistry([$adapter]),
        $ledger,
        new InMemoryDeliveryLedger,
        new InMemoryTelemetrySink,
        $hasher,
        $clock,
        true,
    );

    expect($router->send($message)->status)->toBe(SendStatus::Suppressed)
        ->and($adapter->attempts())->toHaveCount(0);
});
