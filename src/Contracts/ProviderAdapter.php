<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Contracts;

use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use BarmajTek\TransactionalMail\ValueObjects\SendAttempt;
use BarmajTek\TransactionalMail\ValueObjects\SendOutcome;

interface ProviderAdapter
{
    public function provider(): string;

    public function send(
        ProviderProfile $profile,
        ProviderMessage $message,
        SendAttempt $attempt,
    ): SendOutcome;
}
