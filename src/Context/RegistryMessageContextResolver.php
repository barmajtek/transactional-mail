<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Context;

use BarmajTek\TransactionalMail\Contracts\MessageContextResolver;
use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

final readonly class RegistryMessageContextResolver implements MessageContextResolver
{
    public function __construct(
        private MessageContextRegistry $registry,
    ) {}

    public function resolve(RawMessage $message): ?MessageContext
    {
        if (! $message instanceof Email) {
            return null;
        }

        return $this->registry->get($message) ?? MessageContextHeaders::resolve($message);
    }
}
