<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Privacy;

use BarmajTek\TransactionalMail\Exceptions\ConfigurationException;
use BarmajTek\TransactionalMail\ValueObjects\Mailbox;
use BarmajTek\TransactionalMail\ValueObjects\ProviderMessage;

final readonly class RecipientHasher
{
    public function __construct(
        private string $key,
    ) {
        if (strlen($this->key) < 32) {
            throw new ConfigurationException('The suppression hash key must contain at least 32 characters.');
        }
    }

    public function hash(string $address): string
    {
        return hash_hmac('sha256', strtolower(trim($address)), $this->key);
    }

    /**
     * @return list<string>
     */
    public function message(ProviderMessage $message): array
    {
        $mailboxes = [...$message->to, ...$message->cc, ...$message->bcc];

        return array_values(array_unique(array_map(
            fn (Mailbox $mailbox): string => $this->hash($mailbox->address),
            $mailboxes,
        )));
    }
}
