<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Redis\IlluminateRedisStore;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\PhpRedisConnection;

it('uses the PhpRedis eval and stream method signatures', function () {
    $connection = new class extends PhpRedisConnection
    {
        /** @var list<array{method: string, parameters: array<array-key, mixed>}> */
        public array $commands = [];

        public function __construct() {}

        /** @param array<array-key, mixed> $parameters */
        public function command($method, array $parameters = []): mixed
        {
            $this->commands[] = [
                'method' => (string) $method,
                'parameters' => $parameters,
            ];

            return $method === 'eval' ? ['reserved'] : '1-0';
        }
    };
    $factory = new class($connection) implements Factory
    {
        public function __construct(
            private readonly PhpRedisConnection $connection,
        ) {}

        public function connection($name = null): PhpRedisConnection
        {
            return $this->connection;
        }
    };
    $store = new IlluminateRedisStore($factory, 'transactional_mail');

    $result = $store->evaluate(
        'return ARGV',
        ['quota-key', 'circuit-key'],
        [true, 12, null],
    );
    $store->appendToStream(
        'transactional-mail:v1:events',
        ['provider' => 'brevo', 'accepted' => true],
        1000,
    );

    expect($result)->toBe(['reserved'])
        ->and($connection->commands[0])->toBe([
            'method' => 'eval',
            'parameters' => [
                'return ARGV',
                ['quota-key', 'circuit-key', '1', '12', ''],
                2,
            ],
        ])
        ->and($connection->commands[1])->toBe([
            'method' => 'xadd',
            'parameters' => [
                'transactional-mail:v1:events',
                '*',
                ['provider' => 'brevo', 'accepted' => '1'],
                1000,
                true,
            ],
        ]);
});
