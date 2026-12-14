<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Quotas\RedisQuotaLedger;
use BarmajTek\TransactionalMail\Testing\FrozenClock;
use BarmajTek\TransactionalMail\Tests\Support\NativeRedisStore;
use BarmajTek\TransactionalMail\Tests\Support\TestFactory;

$validatedRedisPort = filter_var(getenv('TRANSACTIONAL_MAIL_TEST_REDIS_PORT'), FILTER_VALIDATE_INT);
$redisPort = is_int($validatedRedisPort) ? $validatedRedisPort : 0;
$canRunRedisConcurrency = $redisPort > 0
    && extension_loaded('redis')
    && function_exists('pcntl_fork');

it('atomically caps concurrent reservations across workers', function () use ($redisPort) {
    $namespace = 'transactional-mail-test:'.bin2hex(random_bytes(8));
    $profile = TestFactory::profile('shared-resend', 'resend', daily: 10, monthly: 100);
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T10:00:00+00:00'));
    $children = [];

    for ($worker = 0; $worker < 20; $worker++) {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('Unable to fork Redis reservation worker.');
        }
        if ($pid === 0) {
            $redis = new Redis;
            $redis->connect('127.0.0.1', $redisPort, 2.0);
            $ledger = new RedisQuotaLedger(
                new NativeRedisStore($redis),
                $clock,
                $namespace,
            );
            $reservation = $ledger->reserve(
                $profile,
                TestFactory::message('worker-'.$worker)->context,
                1,
            );
            exit($reservation === null ? 2 : 0);
        }
        $children[] = $pid;
    }

    $accepted = 0;
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        if (pcntl_wexitstatus($status) === 0) {
            $accepted++;
        }
    }

    $redis = new Redis;
    $redis->connect('127.0.0.1', $redisPort, 2.0);
    $ledger = new RedisQuotaLedger(new NativeRedisStore($redis), $clock, $namespace);
    $snapshot = $ledger->snapshot($profile);

    expect($accepted)->toBe(10)
        ->and($snapshot->dailyUsed)->toBe(10)
        ->and($snapshot->monthlyUsed)->toBe(10);

    $iterator = null;
    do {
        $keys = $redis->scan($iterator, $namespace.':*', 100);
        if (is_array($keys) && $keys !== []) {
            $redis->del($keys);
        }
    } while ($iterator !== 0);
})->skip(
    ! $canRunRedisConcurrency,
    'Set TRANSACTIONAL_MAIL_TEST_REDIS_PORT for the isolated Redis test.',
);
