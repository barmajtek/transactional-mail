<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Tests\Support;

use BarmajTek\TransactionalMail\Contracts\RedisStore;
use Redis;

final readonly class NativeRedisStore implements RedisStore
{
    public function __construct(private Redis $redis) {}

    public function evaluate(string $script, array $keys, array $arguments): mixed
    {
        return $this->redis->eval(
            $script,
            [...$keys, ...array_map($this->stringValue(...), $arguments)],
            count($keys),
        );
    }

    public function get(string $key): ?string
    {
        $value = $this->redis->get($key);

        return is_string($value) ? $value : null;
    }

    public function set(string $key, string $value, int $ttlSeconds): void
    {
        $this->redis->setex($key, $ttlSeconds, $value);
    }

    public function delete(string $key): void
    {
        $this->redis->del($key);
    }

    public function exists(string $key): bool
    {
        return $this->redis->exists($key) > 0;
    }

    public function appendToStream(string $stream, array $fields, int $maxLength): void
    {
        $values = array_map($this->stringValue(...), $fields);
        $this->redis->xAdd($stream, '*', $values, $maxLength, true);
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
