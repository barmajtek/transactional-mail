<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use InvalidArgumentException;

final readonly class ProviderMessage
{
    /**
     * @param  list<Mailbox>  $to
     * @param  list<Mailbox>  $cc
     * @param  list<Mailbox>  $bcc
     * @param  list<Mailbox>  $replyTo
     * @param  array<string, list<string>>  $headers
     * @param  list<ProviderAttachment>  $attachments
     */
    public function __construct(
        public MessageContext $context,
        public Mailbox $from,
        public ?Mailbox $sender,
        public array $to,
        public array $cc,
        public array $bcc,
        public array $replyTo,
        public string $subject,
        public ?string $text,
        public ?string $html,
        public array $headers,
        public array $attachments,
        public string $messageId,
        public string $rawMime,
    ) {
        if ($this->recipientCount() < 1) {
            throw new InvalidArgumentException('A provider message needs at least one recipient.');
        }

        if ($this->text === null && $this->html === null) {
            throw new InvalidArgumentException('A provider message needs a text or HTML body.');
        }

        if (trim($this->messageId) === '') {
            throw new InvalidArgumentException('messageId must not be empty.');
        }
    }

    public function recipientCount(): int
    {
        return count($this->to) + count($this->cc) + count($this->bcc);
    }

    public function attachmentBytes(): int
    {
        return array_sum(array_map(
            static fn (ProviderAttachment $attachment): int => $attachment->bytes(),
            $this->attachments,
        ));
    }

    public function messageBytes(): int
    {
        return strlen($this->rawMime);
    }
}
