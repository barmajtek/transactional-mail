<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Ledgers;

use BarmajTek\TransactionalMail\Contracts\DeliveryLedger;
use BarmajTek\TransactionalMail\Enums\SendStatus;
use BarmajTek\TransactionalMail\ValueObjects\NormalizedReceipt;
use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;
use BarmajTek\TransactionalMail\ValueObjects\SendAttempt;
use BarmajTek\TransactionalMail\ValueObjects\SendOutcome;

final class InMemoryDeliveryLedger implements DeliveryLedger
{
    /**
     * @var array<string, array<string, bool|float|int|string|null>>
     */
    private array $attempts = [];

    /**
     * @var array<string, array<string, bool|float|int|string|null>>
     */
    private array $receipts = [];

    public function priorOutcome(string $idempotencyHash): ?SendOutcome
    {
        foreach (array_reverse($this->attempts) as $attempt) {
            if (($attempt['idempotency_hash'] ?? null) !== $idempotencyHash) {
                continue;
            }

            $statusValue = $attempt['status'] ?? null;
            if (! is_string($statusValue)) {
                continue;
            }
            $status = SendStatus::tryFrom($statusValue);
            if (! in_array($status, [SendStatus::Accepted, SendStatus::Ambiguous], true)) {
                continue;
            }

            return new SendOutcome(
                status: $status,
                provenPreAcceptance: false,
                providerMessageId: is_string($attempt['provider_message_id'] ?? null)
                    ? $attempt['provider_message_id']
                    : null,
                errorCode: is_string($attempt['error_code'] ?? null)
                    ? $attempt['error_code']
                    : null,
            );
        }

        return null;
    }

    public function recordAttempt(SendAttempt $attempt, ProviderMessage $message): void
    {
        $this->attempts[$attempt->id] = [
            'attempt_id' => $attempt->id,
            'profile_id' => $attempt->profileId,
            'provider' => $attempt->provider,
            'application_id' => $attempt->applicationId,
            'purpose' => $message->context->purpose,
            'idempotency_hash' => $attempt->idempotencyHash,
            'recipient_count' => $attempt->recipientCount,
            'sequence' => $attempt->sequence,
            'status' => null,
            'provider_message_id' => null,
            'provider_message_id_hash' => null,
            'error_code' => null,
            'started_at' => $attempt->startedAt->format(DATE_ATOM),
        ];
    }

    public function recordOutcome(SendAttempt $attempt, SendOutcome $outcome): void
    {
        $record = $this->attempts[$attempt->id] ?? [
            'attempt_id' => $attempt->id,
        ];
        $record['status'] = $outcome->status->value;
        $record['provider_message_id'] = $outcome->providerMessageId;
        $record['provider_message_id_hash'] = $outcome->providerMessageId === null
            ? null
            : hash('sha256', $outcome->providerMessageId);
        $record['error_code'] = $outcome->errorCode;
        $record['occurred_at'] = $outcome->occurredAt?->format(DATE_ATOM);
        $this->attempts[$attempt->id] = $record;
    }

    public function recordReceipt(NormalizedReceipt $receipt): void
    {
        $this->receipts[$receipt->eventId] = [
            'event_id_hash' => hash('sha256', $receipt->eventId),
            'profile_id' => $receipt->profileId,
            'provider' => $receipt->provider,
            'status' => $receipt->status->value,
            'provider_message_id_hash' => hash('sha256', $receipt->providerMessageId),
            'recipient_hash' => $receipt->recipientHash,
            'occurred_at' => $receipt->occurredAt->format(DATE_ATOM),
        ];
    }

    /**
     * @return array<string, array<string, bool|float|int|string|null>>
     */
    public function attempts(): array
    {
        return $this->attempts;
    }

    /**
     * @return array<string, array<string, bool|float|int|string|null>>
     */
    public function receipts(): array
    {
        return $this->receipts;
    }
}
