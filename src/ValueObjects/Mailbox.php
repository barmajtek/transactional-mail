<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use InvalidArgumentException;

final readonly class Mailbox
{
    public function __construct(
        public string $address,
        public string $name = '',
    ) {
        if (filter_var($this->address, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Mailbox address is invalid.');
        }
    }

    public function formatted(): string
    {
        if ($this->name === '') {
            return $this->address;
        }

        return sprintf('%s <%s>', $this->name, $this->address);
    }
}
