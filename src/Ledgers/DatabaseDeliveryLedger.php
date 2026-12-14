<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Ledgers;

use BarmajTek\TransactionalMail\Contracts\DeliveryLedger;
use BarmajTek\TransactionalMail\Enums\SendStatus;
use BarmajTek\TransactionalMail\ValueObjects\NormalizedReceipt;
use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;
use BarmajTek\TransactionalMail\ValueObjects\SendAttempt;
use BarmajTek\TransactionalMail\ValueObjects\SendOutcome;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

final readonly class DatabaseDeliveryLedger implements DeliveryLedger
{
    public function __construct(
        private ConnectionInterface $database,
        private string $attemptsTable = 'transactional_mail_attempts',
        private string $receiptsTable = 'transactional_mail_receipts',
    ) {
        foreach ([$this->attemptsTable, $this->receiptsTable] as $table) {
            if (preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $table) !== 1) {
                throw new InvalidArgumentException('Delivery ledger table names are invalid.');
            }
        }
    }

    public function priorOutcome(string $idempotencyHash): ?SendOutcome
    {
        $row = $this->database->table($this->attemptsTable)
            ->where('idempotency_hash', $idempotencyHash)
            ->whereIn('status', [SendStatus::Accepted->value, SendStatus::Ambiguous->value])
            ->orderByDesc('started_at')
            ->first();
        if ($row === null || ! is_string($row->status ?? null)) {
            return null;
        }

        $status = SendStatus::tryFrom($row->status);
        if ($status === null) {
            return null;
        }

        return new SendOutcome(
            status: $status,
            provenPreAcceptance: false,
            providerMessageId: is_string($row->provider_message_id ?? null)
                ? $row->provider_message_id
                : null,
            errorCode: is_string($row->error_code ?? null) ? $row->error_code : null,
        );
    }

    public function recordAttempt(SendAttempt $attempt, ProviderMessage $message): void
    {
        $this->database->table($this->attemptsTable)->updateOrInsert(
            ['attempt_id' => $attempt->id],
            [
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
                'started_at' => $attempt->startedAt,
                'occurred_at' => null,
                'created_at' => $attempt->startedAt,
                'updated_at' => $attempt->startedAt,
            ],
        );
    }

    public function recordOutcome(SendAttempt $attempt, SendOutcome $outcome): void
    {
        $occurredAt = $outcome->occurredAt ?? $attempt->startedAt;
        $this->database->table($this->attemptsTable)
            ->where('attempt_id', $attempt->id)
            ->update([
                'status' => $outcome->status->value,
                'provider_message_id' => $outcome->providerMessageId,
                'provider_message_id_hash' => $outcome->providerMessageId === null
                    ? null
                    : hash('sha256', $outcome->providerMessageId),
                'error_code' => $outcome->errorCode,
                'occurred_at' => $occurredAt,
                'updated_at' => $occurredAt,
            ]);
    }

    public function recordReceipt(NormalizedReceipt $receipt): void
    {
        $this->database->table($this->receiptsTable)->updateOrInsert(
            ['event_id_hash' => hash('sha256', $receipt->eventId)],
            [
                'profile_id' => $receipt->profileId,
                'provider' => $receipt->provider,
                'status' => $receipt->status->value,
                'provider_message_id_hash' => hash('sha256', $receipt->providerMessageId),
                'recipient_hash' => $receipt->recipientHash,
                'occurred_at' => $receipt->occurredAt,
                'updated_at' => $receipt->occurredAt,
                'created_at' => $receipt->occurredAt,
            ],
        );
    }
}
