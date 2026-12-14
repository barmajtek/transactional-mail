<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Exceptions;

final class MissingMessageContextException extends TransactionalMailException
{
    public function __construct()
    {
        parent::__construct('Transactional mail context is required in strict mode.');
    }
}
