<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use BarmajTek\TransactionalMail\Support\Assert;
use DateTimeImmutable;

final readonly class TelemetryEvent
{
    /**
     * @param  array<string, bool|float|int|string|null>  $fields
     */
    public function __construct(
        public string $name,
        public DateTimeImmutable $occurredAt,
        public array $fields = [],
    ) {
        Assert::identifier($this->name, 'name');
    }
}
