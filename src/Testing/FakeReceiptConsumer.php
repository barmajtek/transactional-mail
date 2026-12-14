<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Testing;

use BarmajTek\TransactionalMail\Contracts\ReceiptConsumer;
use BarmajTek\TransactionalMail\ValueObjects\NormalizedReceipt;

final class FakeReceiptConsumer implements ReceiptConsumer
{
    /**
     * @var list<NormalizedReceipt>
     */
    private array $receipts = [];

    public function consume(NormalizedReceipt $receipt): void
    {
        $this->receipts[] = $receipt;
    }

    /**
     * @return list<NormalizedReceipt>
     */
    public function receipts(): array
    {
        return $this->receipts;
    }
}
