<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Context;

use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use Symfony\Component\Mime\Email;
use WeakMap;

final class MessageContextRegistry
{
    /**
     * @var WeakMap<Email, MessageContext>
     */
    private WeakMap $contexts;

    public function __construct(
        private readonly string $messageIdDomain = 'transactional-mail.invalid',
    ) {
        $this->contexts = new WeakMap;
    }

    public function attach(Email $email, MessageContext $context): void
    {
        $this->contexts[$email] = $context;
        MessageContextHeaders::apply($email, $context, $this->messageIdDomain);
    }

    public function get(Email $email): ?MessageContext
    {
        return $this->contexts[$email] ?? null;
    }
}
