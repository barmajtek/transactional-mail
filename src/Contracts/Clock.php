<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Contracts;

use DateTimeImmutable;

interface Clock
{
    public function now(): DateTimeImmutable;
}
