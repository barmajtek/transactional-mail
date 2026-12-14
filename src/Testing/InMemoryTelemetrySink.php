<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Testing;

use BarmajTek\TransactionalMail\Contracts\TelemetrySink;
use BarmajTek\TransactionalMail\Support\Redactor;
use BarmajTek\TransactionalMail\ValueObjects\TelemetryEvent;

final class InMemoryTelemetrySink implements TelemetrySink
{
    /**
     * @var list<TelemetryEvent>
     */
    private array $events = [];

    public function __construct(
        private readonly Redactor $redactor = new Redactor,
    ) {}

    public function emit(TelemetryEvent $event): void
    {
        $this->events[] = new TelemetryEvent(
            $event->name,
            $event->occurredAt,
            $this->redactor->fields($event->fields),
        );
    }

    /**
     * @return list<TelemetryEvent>
     */
    public function events(): array
    {
        return $this->events;
    }
}
