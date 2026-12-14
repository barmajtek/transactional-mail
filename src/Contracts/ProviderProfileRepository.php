<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Contracts;

use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;

interface ProviderProfileRepository
{
    /**
     * @return list<ProviderProfile>
     */
    public function all(): array;

    public function find(string $profileId): ?ProviderProfile;
}
