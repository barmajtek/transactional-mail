<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use BarmajTek\TransactionalMail\Support\Assert;
use DateTimeImmutable;

final readonly class QuotaReservation
{
    public function __construct(
        public string $id,
        public string $profileId,
        public string $applicationId,
        public int $recipientCount,
        public string $dailyBucket,
        public string $monthlyBucket,
        public DateTimeImmutable $expiresAt,
    ) {
        Assert::identifier($this->id, 'id');
        Assert::identifier($this->profileId, 'profileId');
        Assert::identifier($this->applicationId, 'applicationId');
        Assert::positive($this->recipientCount, 'recipientCount');
        Assert::nonEmpty($this->dailyBucket, 'dailyBucket');
        Assert::nonEmpty($this->monthlyBucket, 'monthlyBucket');
    }
}
