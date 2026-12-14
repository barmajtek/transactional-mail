<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use BarmajTek\TransactionalMail\Support\Assert;

final readonly class ProviderCapabilities
{
    public function __construct(
        public bool $html = true,
        public bool $text = true,
        public bool $replyTo = true,
        public bool $customHeaders = true,
        public bool $attachments = true,
        public bool $nativeIdempotency = false,
        public int $maxRecipients = 50,
        public int $maxAttachmentBytes = 10_000_000,
        public int $maxMessageBytes = 20_000_000,
    ) {
        Assert::positive($this->maxRecipients, 'maxRecipients');
        Assert::nonNegative($this->maxAttachmentBytes, 'maxAttachmentBytes');
        Assert::positive($this->maxMessageBytes, 'maxMessageBytes');
    }
}
