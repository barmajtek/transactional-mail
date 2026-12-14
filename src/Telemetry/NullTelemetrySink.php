<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Telemetry;

use BarmajTek\TransactionalMail\Contracts\TelemetrySink;
use BarmajTek\TransactionalMail\ValueObjects\TelemetryEvent;

final class NullTelemetrySink implements TelemetrySink
{
    public function emit(TelemetryEvent $event): void {}
}
