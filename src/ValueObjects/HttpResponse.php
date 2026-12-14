<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use JsonException;

final readonly class HttpResponse
{
    /**
     * @param  array<string, string|list<string>>  $headers
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
    ) {}

    public function header(string $name): ?string
    {
        foreach ($this->headers as $headerName => $value) {
            if (strcasecmp($headerName, $name) !== 0) {
                continue;
            }

            return is_array($value) ? ($value[0] ?? null) : $value;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws JsonException
     */
    public function json(): array
    {
        if ($this->body === '') {
            return [];
        }

        $decoded = json_decode($this->body, true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
