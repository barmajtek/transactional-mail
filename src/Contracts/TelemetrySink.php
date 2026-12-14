<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Contracts;

use BarmajTek\TransactionalMail\ValueObjects\TelemetryEvent;

interface TelemetrySink
{
    public function emit(TelemetryEvent $event): void;
}
