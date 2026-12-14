<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Routing;

use BarmajTek\TransactionalMail\Adapters\AdapterRegistry;
use BarmajTek\TransactionalMail\Contracts\Clock;
use BarmajTek\TransactionalMail\Contracts\DeliveryLedger;
use BarmajTek\TransactionalMail\Contracts\QuotaLedger;
use BarmajTek\TransactionalMail\Contracts\TelemetrySink;
use BarmajTek\TransactionalMail\Enums\SendStatus;
use BarmajTek\TransactionalMail\Exceptions\ConfigurationException;
use BarmajTek\TransactionalMail\Privacy\RecipientHasher;
use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use BarmajTek\TransactionalMail\ValueObjects\QuotaReservation;
use BarmajTek\TransactionalMail\ValueObjects\SendAttempt;
use BarmajTek\TransactionalMail\ValueObjects\SendOutcome;
use BarmajTek\TransactionalMail\ValueObjects\TelemetryEvent;
use Throwable;

final readonly class SmartRouter
{
    public function __construct(
        private QuotaAwareRoutingPolicy $policy,
        private AdapterRegistry $adapters,
        private QuotaLedger $quotas,
        private DeliveryLedger $deliveries,
        private TelemetrySink $telemetry,
        private RecipientHasher $recipients,
        private Clock $clock,
        private bool $enabled,
    ) {}

    public function send(ProviderMessage $message): SendOutcome
    {
        if (! $this->enabled) {
            return SendOutcome::rejected(
                SendStatus::ConfigurationFailure,
                'transactional_mail_disabled',
                true,
                occurredAt: $this->clock->now(),
            );
        }

        $priorOutcome = $this->deliveries->priorOutcome($message->context->idempotencyHash());
        if ($priorOutcome !== null) {
            return $priorOutcome;
        }

        if ($message->context->deadline !== null && $message->context->deadline <= $this->clock->now()) {
            return SendOutcome::rejected(
                SendStatus::PermanentRejection,
                'delivery_deadline_expired',
                true,
                occurredAt: $this->clock->now(),
            );
        }

        if ($this->quotas->anySuppressed($this->recipients->message($message))) {
            return SendOutcome::rejected(
                SendStatus::Suppressed,
                'recipient_suppressed',
                true,
                occurredAt: $this->clock->now(),
            );
        }

        $lastOutcome = null;
        $sequence = 0;

        foreach ($this->policy->candidates($message) as $candidate) {
            if (! $candidate->eligible) {
                continue;
            }

            $reservation = $this->quotas->reserve(
                $candidate->profile,
                $message->context,
                $message->recipientCount(),
            );
            if ($reservation === null) {
                continue;
            }

            $sequence++;
            $attempt = new SendAttempt(
                id: 'attempt_'.substr(hash(
                    'sha256',
                    $message->context->idempotencyHash().'|'.$candidate->profile->id.'|'.$sequence,
                ), 0, 40),
                profileId: $candidate->profile->id,
                provider: $candidate->profile->provider,
                applicationId: $message->context->applicationId,
                idempotencyHash: $message->context->idempotencyHash(),
                sequence: $sequence,
                recipientCount: $message->recipientCount(),
                startedAt: $this->clock->now(),
            );

            try {
                $this->deliveries->recordAttempt($attempt, $message);
            } catch (Throwable $exception) {
                $this->safeRelease($reservation);
                throw $exception;
            }

            try {
                $outcome = $this->adapters
                    ->get($candidate->profile->provider)
                    ->send($candidate->profile, $message, $attempt);
            } catch (ConfigurationException) {
                $outcome = SendOutcome::rejected(
                    SendStatus::ConfigurationFailure,
                    'provider_adapter_not_configured',
                    true,
                    occurredAt: $this->clock->now(),
                );
            } catch (Throwable) {
                $outcome = SendOutcome::rejected(
                    SendStatus::Ambiguous,
                    'adapter_outcome_unknown',
                    false,
                    occurredAt: $this->clock->now(),
                );
            }

            try {
                $this->deliveries->recordOutcome($attempt, $outcome);
            } catch (Throwable) {
                $outcome = SendOutcome::rejected(
                    SendStatus::Ambiguous,
                    'delivery_ledger_outcome_unknown',
                    false,
                    occurredAt: $this->clock->now(),
                );
            }

            if ($outcome->status->consumesReservation()) {
                $this->safeCommit($reservation);
            } else {
                $this->safeRelease($reservation);
            }

            $this->safeRecordCircuit($candidate->profile, $outcome);
            $this->safeTelemetry($message, $attempt, $outcome);
            $lastOutcome = $outcome;

            if ($outcome->status === SendStatus::Accepted || ! $outcome->permitsFallback()) {
                return $outcome;
            }
        }

        return $lastOutcome ?? SendOutcome::rejected(
            SendStatus::QuotaExhausted,
            'no_provider_capacity',
            true,
            occurredAt: $this->clock->now(),
        );
    }

    private function safeCommit(QuotaReservation $reservation): void
    {
        try {
            $this->quotas->commit($reservation);
        } catch (Throwable) {
            // The reservation expires; accepted or ambiguous sends still consume quota.
        }
    }

    private function safeRelease(QuotaReservation $reservation): void
    {
        try {
            $this->quotas->release($reservation);
        } catch (Throwable) {
            // Fail closed: an unreleased reservation reduces available capacity.
        }
    }

    private function safeRecordCircuit(
        ProviderProfile $profile,
        SendOutcome $outcome,
    ): void {
        try {
            $this->quotas->recordCircuitOutcome($profile, $outcome);
        } catch (Throwable) {
            // Delivery outcome is already known; observability failure must not rewrite it.
        }
    }

    private function safeTelemetry(
        ProviderMessage $message,
        SendAttempt $attempt,
        SendOutcome $outcome,
    ): void {
        $fields = [
            'application_id' => $message->context->applicationId,
            'delivery_id' => $message->context->idempotencyHash(),
            'purpose' => $message->context->purpose,
            'profile_id' => $attempt->profileId,
            'provider' => $attempt->provider,
            'attempt_id' => $attempt->id,
            'status' => $outcome->status->value,
            'error_code' => $outcome->errorCode,
            'provider_message_id' => $outcome->providerMessageId,
        ];

        try {
            $this->telemetry->emit(new TelemetryEvent(
                'delivery_outcome',
                $outcome->occurredAt ?? $this->clock->now(),
                $fields,
            ));
        } catch (Throwable) {
            // Telemetry is intentionally non-authoritative.
        }

        try {
            $this->quotas->publish('delivery_outcome', $fields);
        } catch (Throwable) {
            // The delivery result remains authoritative in the local ledger.
        }
    }
}
