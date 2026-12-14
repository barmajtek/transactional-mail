<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Tests\Support;

use BarmajTek\TransactionalMail\Contracts\ProviderAdapter;
use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use BarmajTek\TransactionalMail\ValueObjects\SendAttempt;
use BarmajTek\TransactionalMail\ValueObjects\SendOutcome;
use RuntimeException;

final class StubProviderAdapter implements ProviderAdapter
{
    /** @var list<SendOutcome> */
    private array $outcomes;

    /** @var list<SendAttempt> */
    private array $attempts = [];

    public function __construct(
        private readonly string $name,
        SendOutcome ...$outcomes,
    ) {
        $this->outcomes = array_values($outcomes);
    }

    public function provider(): string
    {
        return $this->name;
    }

    public function send(
        ProviderProfile $profile,
        ProviderMessage $message,
        SendAttempt $attempt,
    ): SendOutcome {
        $this->attempts[] = $attempt;

        return array_shift($this->outcomes)
            ?? throw new RuntimeException('No stub outcome is queued.');
    }

    /** @return list<SendAttempt> */
    public function attempts(): array
    {
        return $this->attempts;
    }
}
