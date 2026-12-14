<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\Support\Assert;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class MessageContext
{
    /**
     * @param  array<string, bool|float|int|string|null>  $tenantContext
     */
    public function __construct(
        public string $applicationId,
        public string $purpose,
        public Priority $priority,
        public string $idempotencyKey,
        public ?DateTimeImmutable $deadline = null,
        public array $tenantContext = [],
    ) {
        Assert::identifier($this->applicationId, 'applicationId');
        Assert::identifier($this->purpose, 'purpose');
        Assert::nonEmpty($this->idempotencyKey, 'idempotencyKey');

        foreach (array_keys($this->tenantContext) as $key) {
            if (! is_string($key) || trim($key) === '') {
                throw new InvalidArgumentException('tenantContext keys must be non-empty strings.');
            }
        }
    }

    public function idempotencyHash(): string
    {
        return hash('sha256', $this->applicationId."\0".$this->idempotencyKey);
    }
}
