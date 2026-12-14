<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Testing;

use BarmajTek\TransactionalMail\Contracts\RedisStore;
use Closure;

final class FakeRedisStore implements RedisStore
{
    /**
     * @var array<string, string>
     */
    private array $values = [];

    /**
     * @var list<array{script: string, keys: list<string>, arguments: list<bool|float|int|string|null>}>
     */
    private array $evaluations = [];

    /**
     * @var list<mixed>
     */
    private array $evaluationResults = [];

    /**
     * @var list<array{stream: string, fields: array<string, bool|float|int|string|null>, max_length: int}>
     */
    private array $streams = [];

    /**
     * @var (Closure(string, list<string>, list<bool|float|int|string|null>): mixed)|null
     */
    private ?Closure $evaluator = null;

    public function queueEvaluation(mixed $result): self
    {
        $this->evaluationResults[] = $result;

        return $this;
    }

    /**
     * @param  Closure(string, list<string>, list<bool|float|int|string|null>): mixed  $evaluator
     */
    public function evaluateUsing(Closure $evaluator): self
    {
        $this->evaluator = $evaluator;

        return $this;
    }

    public function evaluate(string $script, array $keys, array $arguments): mixed
    {
        $this->evaluations[] = compact('script', 'keys', 'arguments');

        if ($this->evaluator !== null) {
            return ($this->evaluator)($script, $keys, $arguments);
        }

        return array_shift($this->evaluationResults) ?? 1;
    }

    public function get(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    public function set(string $key, string $value, int $ttlSeconds): void
    {
        $this->values[$key] = $value;
    }

    public function delete(string $key): void
    {
        unset($this->values[$key]);
    }

    public function exists(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    public function appendToStream(string $stream, array $fields, int $maxLength): void
    {
        $this->streams[] = [
            'stream' => $stream,
            'fields' => $fields,
            'max_length' => $maxLength,
        ];
    }

    /**
     * @return list<array{script: string, keys: list<string>, arguments: list<bool|float|int|string|null>}>
     */
    public function evaluations(): array
    {
        return $this->evaluations;
    }

    /**
     * @return list<array{stream: string, fields: array<string, bool|float|int|string|null>, max_length: int}>
     */
    public function streams(): array
    {
        return $this->streams;
    }

    /**
     * @return array<string, string>
     */
    public function values(): array
    {
        return $this->values;
    }
}
