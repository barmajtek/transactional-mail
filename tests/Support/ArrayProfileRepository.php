<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Tests\Support;

use BarmajTek\TransactionalMail\Contracts\ProviderProfileRepository;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;

final readonly class ArrayProfileRepository implements ProviderProfileRepository
{
    /** @param list<ProviderProfile> $profiles */
    public function __construct(private array $profiles) {}

    public function all(): array
    {
        return $this->profiles;
    }

    public function find(string $profileId): ?ProviderProfile
    {
        foreach ($this->profiles as $profile) {
            if ($profile->id === $profileId) {
                return $profile;
            }
        }

        return null;
    }
}
