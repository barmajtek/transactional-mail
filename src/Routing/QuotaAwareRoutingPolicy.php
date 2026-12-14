<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Routing;

use BarmajTek\TransactionalMail\Contracts\Clock;
use BarmajTek\TransactionalMail\Contracts\ProviderProfileRepository;
use BarmajTek\TransactionalMail\Contracts\QuotaLedger;
use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use BarmajTek\TransactionalMail\ValueObjects\QuotaSnapshot;
use BarmajTek\TransactionalMail\ValueObjects\RouteCandidate;

final readonly class QuotaAwareRoutingPolicy
{
    public function __construct(
        private ProviderProfileRepository $profiles,
        private QuotaLedger $quotas,
        private Clock $clock,
    ) {}

    /**
     * @return list<RouteCandidate>
     */
    public function candidates(ProviderMessage $message): array
    {
        $candidates = array_map(
            fn (ProviderProfile $profile): RouteCandidate => $this->candidate($profile, $message),
            $this->profiles->all(),
        );

        usort($candidates, static function (RouteCandidate $left, RouteCandidate $right): int {
            if ($left->eligible !== $right->eligible) {
                return $left->eligible ? -1 : 1;
            }

            $byScore = $right->score <=> $left->score;

            return $byScore !== 0 ? $byScore : $left->profile->id <=> $right->profile->id;
        });

        return $candidates;
    }

    private function candidate(ProviderProfile $profile, ProviderMessage $message): RouteCandidate
    {
        $quota = $this->quotas->snapshot($profile, $message->context->applicationId);
        $reasons = [];

        if (! $profile->enabled) {
            $reasons[] = 'profile_disabled';
        }

        if ($message->context->deadline !== null && $message->context->deadline <= $this->clock->now()) {
            $reasons[] = 'deadline_expired';
        }

        if ($quota->isCircuitOpen($this->clock->now())) {
            $reasons[] = 'circuit_open';
        }

        $capabilities = $profile->capabilities;
        if ($message->html !== null && ! $capabilities->html) {
            $reasons[] = 'html_unsupported';
        }
        if ($message->text !== null && ! $capabilities->text) {
            $reasons[] = 'text_unsupported';
        }
        if ($message->replyTo !== [] && ! $capabilities->replyTo) {
            $reasons[] = 'reply_to_unsupported';
        }
        if ($message->headers !== [] && ! $capabilities->customHeaders) {
            $reasons[] = 'headers_unsupported';
        }
        if ($message->attachments !== [] && ! $capabilities->attachments) {
            $reasons[] = 'attachments_unsupported';
        }
        if ($message->recipientCount() > $capabilities->maxRecipients) {
            $reasons[] = 'recipient_limit_exceeded';
        }
        if ($message->attachmentBytes() > $capabilities->maxAttachmentBytes) {
            $reasons[] = 'attachment_limit_exceeded';
        }
        if ($message->messageBytes() > $capabilities->maxMessageBytes) {
            $reasons[] = 'message_limit_exceeded';
        }

        $reserve = $message->context->priority === Priority::Critical
            ? 0
            : $profile->priorityReserve;
        $recipientCount = $message->recipientCount();
        if (
            $quota->dailyRemaining() !== null
            && $quota->dailyRemaining() < $recipientCount + $reserve
        ) {
            $reasons[] = 'daily_quota_unavailable';
        }
        if (
            $quota->monthlyRemaining() !== null
            && $quota->monthlyRemaining() < $recipientCount + $reserve
        ) {
            $reasons[] = 'monthly_quota_unavailable';
        }

        return new RouteCandidate(
            profile: $profile,
            quota: $quota,
            eligible: $reasons === [],
            score: $this->score($profile, $quota, $message),
            reasons: $reasons,
        );
    }

    private function score(
        ProviderProfile $profile,
        QuotaSnapshot $quota,
        ProviderMessage $message,
    ): float {
        $now = $this->clock->now();
        $score = $profile->routingWeight * 100;

        if ($quota->dailyLimit !== null && $quota->dailyLimit > 0) {
            $secondsUntilReset = max(0, $quota->dailyResetsAt->getTimestamp() - $now->getTimestamp());
            $elapsedRatio = max(0.0, min(1.0, 1 - ($secondsUntilReset / 86400)));
            $score += (($quota->dailyRemaining() ?? 0) / $quota->dailyLimit) * $elapsedRatio * 100;
        }

        if ($quota->monthlyLimit !== null && $quota->monthlyLimit > 0) {
            $secondsUntilReset = max(0, $quota->monthlyResetsAt->getTimestamp() - $now->getTimestamp());
            $elapsedRatio = max(0.0, min(1.0, 1 - ($secondsUntilReset / (31 * 86400))));
            $score += (($quota->monthlyRemaining() ?? 0) / $quota->monthlyLimit) * $elapsedRatio * 25;
        }

        if (
            $profile->capabilities->nativeIdempotency
            && $message->context->priority->rank() >= Priority::High->rank()
        ) {
            $score += 5;
        }

        $tie = hexdec(substr(hash(
            'sha256',
            $message->context->idempotencyHash().'|'.$profile->id,
        ), 0, 8)) / 0xFFFFFFFF;

        return $score + $tie;
    }
}
