<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Receipts;

use BarmajTek\TransactionalMail\Contracts\DeliveryLedger;
use BarmajTek\TransactionalMail\Contracts\ReceiptConsumer;
use BarmajTek\TransactionalMail\ValueObjects\NormalizedReceipt;

final readonly class LedgerReceiptConsumer implements ReceiptConsumer
{
    public function __construct(
        private DeliveryLedger $ledger,
    ) {}

    public function consume(NormalizedReceipt $receipt): void
    {
        $this->ledger->recordReceipt($receipt);
    }
}
