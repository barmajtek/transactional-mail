<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Redis;

use BarmajTek\TransactionalMail\Contracts\RedisStore;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\PhpRedisConnection;

final readonly class IlluminateRedisStore implements RedisStore
{
    public function __construct(
        private Factory $redis,
        private ?string $connection = null,
    ) {}

    public function evaluate(string $script, array $keys, array $arguments): mixed
    {
        $connection = $this->redis->connection($this->connection);
        $values = [
            ...$keys,
            ...array_map($this->stringValue(...), $arguments),
        ];

        if ($connection instanceof PhpRedisConnection) {
            return $connection->command('eval', [$script, $values, count($keys)]);
        }

        return $connection->command('eval', [$script, count($keys), ...$values]);
    }

    public function get(string $key): ?string
    {
        $value = $this->redis->connection($this->connection)->command('get', [$key]);

        return is_string($value) ? $value : null;
    }

    public function set(string $key, string $value, int $ttlSeconds): void
    {
        $this->redis->connection($this->connection)->command('setex', [$key, $ttlSeconds, $value]);
    }

    public function delete(string $key): void
    {
        $this->redis->connection($this->connection)->command('del', [$key]);
    }

    public function exists(string $key): bool
    {
        return (int) $this->redis->connection($this->connection)->command('exists', [$key]) > 0;
    }

    public function appendToStream(string $stream, array $fields, int $maxLength): void
    {
        $connection = $this->redis->connection($this->connection);
        $normalizedFields = array_map($this->stringValue(...), $fields);

        if ($connection instanceof PhpRedisConnection) {
            $connection->command('xadd', [
                $stream,
                '*',
                $normalizedFields,
                $maxLength,
                true,
            ]);

            return;
        }

        $arguments = [$stream, 'MAXLEN', '~', $maxLength, '*'];

        foreach ($normalizedFields as $name => $value) {
            $arguments[] = $name;
            $arguments[] = $value;
        }

        $connection->command('xadd', $arguments);
    }

    private function stringValue(bool|float|int|string|null $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? '1' : '0',
            default => (string) $value,
        };
    }
}
