<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use BarmajTek\TransactionalMail\Support\Assert;

final readonly class ProviderAttachment
{
    public function __construct(
        public string $filename,
        public string $contentType,
        public string $content,
        public string $disposition = 'attachment',
        public ?string $contentId = null,
    ) {
        Assert::nonEmpty($this->filename, 'filename');
        Assert::nonEmpty($this->contentType, 'contentType');
        Assert::nonEmpty($this->disposition, 'disposition');
    }

    public function bytes(): int
    {
        return strlen($this->content);
    }
}
