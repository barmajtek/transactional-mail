<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Exceptions;

use BarmajTek\TransactionalMail\Enums\SendStatus;
use Symfony\Component\Mailer\Exception\TransportException;

final class SmartTransportException extends TransportException
{
    public function __construct(
        public readonly SendStatus $status,
        public readonly ?string $errorCode,
    ) {
        parent::__construct(sprintf(
            'Transactional mail was not accepted (status: %s, code: %s).',
            $status->value,
            $errorCode ?? 'none',
        ));
    }
}
