<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Contracts;

use BarmajTek\TransactionalMail\ValueObjects\ProviderCredentials;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;

interface CredentialResolver
{
    public function resolve(ProviderProfile $profile): ProviderCredentials;
}
