<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use BarmajTek\TransactionalMail\Support\Assert;
use DateTimeImmutable;

final readonly class SendAttempt
{
    public function __construct(
        public string $id,
        public string $profileId,
        public string $provider,
        public string $applicationId,
        public string $idempotencyHash,
        public int $sequence,
        public int $recipientCount,
        public DateTimeImmutable $startedAt,
    ) {
        Assert::identifier($this->id, 'id');
        Assert::identifier($this->profileId, 'profileId');
        Assert::identifier($this->provider, 'provider');
        Assert::identifier($this->applicationId, 'applicationId');
        Assert::positive($this->sequence, 'sequence');
        Assert::positive($this->recipientCount, 'recipientCount');
        Assert::nonEmpty($this->idempotencyHash, 'idempotencyHash');
    }
}
