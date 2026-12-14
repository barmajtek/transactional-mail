<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use BarmajTek\TransactionalMail\Enums\ReceiptStatus;
use BarmajTek\TransactionalMail\Support\Assert;
use DateTimeImmutable;

final readonly class NormalizedReceipt
{
    /**
     * @param  array<string, bool|float|int|string|null>  $metadata
     */
    public function __construct(
        public string $eventId,
        public string $provider,
        public string $profileId,
        public ReceiptStatus $status,
        public string $providerMessageId,
        public ?string $recipientHash,
        public DateTimeImmutable $occurredAt,
        public array $metadata = [],
    ) {
        Assert::nonEmpty($this->eventId, 'eventId');
        Assert::identifier($this->provider, 'provider');
        Assert::identifier($this->profileId, 'profileId');
        Assert::nonEmpty($this->providerMessageId, 'providerMessageId');
    }
}
