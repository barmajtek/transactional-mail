<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Enums;

enum ReceiptStatus: string
{
    case Delivered = 'delivered';
    case Deferred = 'deferred';
    case Bounced = 'bounced';
    case Complained = 'complained';
    case Opened = 'opened';
    case Clicked = 'clicked';
    case Unsubscribed = 'unsubscribed';
    case Unknown = 'unknown';
}
