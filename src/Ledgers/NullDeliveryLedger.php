<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Ledgers;

use BarmajTek\TransactionalMail\Contracts\DeliveryLedger;
use BarmajTek\TransactionalMail\ValueObjects\NormalizedReceipt;
use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;
use BarmajTek\TransactionalMail\ValueObjects\SendAttempt;
use BarmajTek\TransactionalMail\ValueObjects\SendOutcome;

final class NullDeliveryLedger implements DeliveryLedger
{
    public function priorOutcome(string $idempotencyHash): ?SendOutcome
    {
        return null;
    }

    public function recordAttempt(SendAttempt $attempt, ProviderMessage $message): void {}

    public function recordOutcome(SendAttempt $attempt, SendOutcome $outcome): void {}

    public function recordReceipt(NormalizedReceipt $receipt): void {}
}
