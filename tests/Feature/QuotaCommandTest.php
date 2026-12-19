<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Contracts\QuotaLedger;
use Illuminate\Support\Facades\Artisan;
use Mockery\Expectation;

it('prints quota and circuit state as JSON', function (): void {
    $exitCode = Artisan::call('transactional-mail:quota', ['--json' => true]);

    /** @var array{profiles: list<array<string, mixed>>} $data */
    $data = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(0)
        ->and($data['profiles'])->not->toBeEmpty();

    $profile = $data['profiles'][0];

    expect($profile)->toHaveKeys(['id', 'enabled', 'status', 'daily', 'monthly', 'circuit'])
        ->and($profile['status'])->toBe('ok')
        ->and($profile['daily'])->toHaveKeys(['used', 'limit', 'remaining', 'resets_at'])
        ->and($profile['monthly'])->toHaveKeys(['used', 'limit', 'remaining', 'resets_at'])
        ->and($profile['circuit'])->toMatchArray(['state' => 'closed', 'failures' => 0, 'open_until' => null]);
});

it('keeps the table output without the JSON flag', function (): void {
    $exitCode = Artisan::call('transactional-mail:quota');

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('Profile', 'Circuit');
});

it('marks an unreadable profile as unavailable in JSON and exits non-zero', function (): void {
    $broken = Mockery::mock(QuotaLedger::class);
    /** @var Expectation $expectation */
    $expectation = $broken->shouldReceive('snapshot');
    $expectation->andThrow(new RuntimeException('redis down'));
    app()->instance(QuotaLedger::class, $broken);

    $exitCode = Artisan::call('transactional-mail:quota', ['--json' => true]);
    $output = trim(Artisan::output());

    /** @var array{profiles: list<array<string, mixed>>} $data */
    $data = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(1)
        ->and($data['profiles'][0])->toMatchArray(['status' => 'unavailable', 'daily' => null, 'circuit' => null])
        ->and($output)->not->toContain('redis down');
});
