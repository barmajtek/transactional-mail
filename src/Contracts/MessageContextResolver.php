<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Contracts;

use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use Symfony\Component\Mime\RawMessage;

interface MessageContextResolver
{
    public function resolve(RawMessage $message): ?MessageContext;
}
