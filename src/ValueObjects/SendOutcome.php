<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use BarmajTek\TransactionalMail\Enums\SendStatus;
use DateTimeImmutable;

final readonly class SendOutcome
{
    public function __construct(
        public SendStatus $status,
        public bool $provenPreAcceptance,
        public ?string $providerMessageId = null,
        public ?string $errorCode = null,
        public ?ProviderQuotaSignal $quota = null,
        public ?DateTimeImmutable $occurredAt = null,
    ) {}

    public static function accepted(
        string $providerMessageId,
        ?ProviderQuotaSignal $quota = null,
        ?DateTimeImmutable $occurredAt = null,
    ): self {
        return new self(
            status: SendStatus::Accepted,
            provenPreAcceptance: false,
            providerMessageId: $providerMessageId,
            quota: $quota,
            occurredAt: $occurredAt,
        );
    }

    public static function rejected(
        SendStatus $status,
        string $errorCode,
        bool $provenPreAcceptance,
        ?ProviderQuotaSignal $quota = null,
        ?DateTimeImmutable $occurredAt = null,
    ): self {
        return new self(
            status: $status,
            provenPreAcceptance: $provenPreAcceptance,
            errorCode: $errorCode,
            quota: $quota,
            occurredAt: $occurredAt,
        );
    }

    public function permitsFallback(): bool
    {
        return $this->status->permitsCrossProviderFallback($this->provenPreAcceptance);
    }
}
