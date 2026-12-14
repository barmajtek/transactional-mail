<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Contracts;

use BarmajTek\TransactionalMail\ValueObjects\NormalizedReceipt;

interface ReceiptConsumer
{
    public function consume(NormalizedReceipt $receipt): void;
}
