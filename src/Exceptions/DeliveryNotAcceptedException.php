<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Exceptions;

use BarmajTek\TransactionalMail\Enums\SendStatus;

final class DeliveryNotAcceptedException extends TransactionalMailException
{
    public function __construct(
        public readonly SendStatus $status,
        public readonly ?string $errorCode = null,
    ) {
        parent::__construct(sprintf(
            'Transactional mail was not accepted (status: %s, code: %s).',
            $status->value,
            $errorCode ?? 'none',
        ));
    }
}
