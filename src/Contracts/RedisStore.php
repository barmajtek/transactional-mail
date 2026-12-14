<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Contracts;

interface RedisStore
{
    /**
     * @param  list<string>  $keys
     * @param  list<bool|float|int|string|null>  $arguments
     */
    public function evaluate(string $script, array $keys, array $arguments): mixed;

    public function get(string $key): ?string;

    public function set(string $key, string $value, int $ttlSeconds): void;

    public function delete(string $key): void;

    public function exists(string $key): bool;

    /**
     * @param  array<string, bool|float|int|string|null>  $fields
     */
    public function appendToStream(string $stream, array $fields, int $maxLength): void;
}
