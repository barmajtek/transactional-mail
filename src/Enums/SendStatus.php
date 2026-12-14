<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Enums;

enum SendStatus: string
{
    case Accepted = 'accepted';
    case PermanentRejection = 'permanent_rejection';
    case TransientRejection = 'transient_rejection';
    case Throttled = 'throttled';
    case QuotaExhausted = 'quota_exhausted';
    case Suppressed = 'suppressed';
    case ConfigurationFailure = 'configuration_failure';
    case Ambiguous = 'ambiguous';

    public function permitsCrossProviderFallback(bool $provenPreAcceptance): bool
    {
        if (! $provenPreAcceptance) {
            return false;
        }

        return match ($this) {
            self::TransientRejection,
            self::Throttled,
            self::QuotaExhausted,
            self::ConfigurationFailure => true,
            default => false,
        };
    }

    public function consumesReservation(): bool
    {
        return in_array($this, [self::Accepted, self::Ambiguous], true);
    }
}
