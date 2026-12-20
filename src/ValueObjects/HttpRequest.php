<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use BarmajTek\TransactionalMail\Support\Assert;

final readonly class HttpRequest
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $json
     * @param  string|null  $body  Exact request body bytes. When set it is sent as is
     *                             (JSON content) and `$json` is ignored by the transport. Needed by
     *                             providers that sign the body, such as Amazon SES.
     */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers,
        public array $json,
        public int $timeoutSeconds = 10,
        public int $connectTimeoutSeconds = 3,
        public ?string $body = null,
    ) {
        Assert::nonEmpty($this->method, 'method');
        Assert::nonEmpty($this->url, 'url');
        Assert::positive($this->timeoutSeconds, 'timeoutSeconds');
        Assert::positive($this->connectTimeoutSeconds, 'connectTimeoutSeconds');
    }

    /**
     * @return array{method: string, url: string, headers: array<string, string>, body: string}
     */
    public function __debugInfo(): array
    {
        $headers = [];

        foreach ($this->headers as $name => $value) {
            $headers[$name] = preg_match('/authorization|api[-_]?key|token/i', $name) === 1
                ? '[REDACTED]'
                : $value;
        }

        return [
            'method' => $this->method,
            'url' => $this->url,
            'headers' => $headers,
            'body' => '[REDACTED]',
        ];
    }
}
