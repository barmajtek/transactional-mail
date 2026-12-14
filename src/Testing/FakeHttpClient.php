<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Testing;

use BarmajTek\TransactionalMail\Contracts\HttpClient;
use BarmajTek\TransactionalMail\ValueObjects\HttpRequest;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;
use Closure;
use RuntimeException;

final class FakeHttpClient implements HttpClient
{
    /**
     * @var list<HttpRequest>
     */
    private array $requests = [];

    /**
     * @var list<HttpResponse|Closure(HttpRequest): HttpResponse>
     */
    private array $responses = [];

    public function queue(HttpResponse|Closure $response): self
    {
        $this->responses[] = $response;

        return $this;
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        $response = array_shift($this->responses);

        if ($response === null) {
            throw new RuntimeException('The fake HTTP client has no queued response.');
        }

        return $response instanceof Closure ? $response($request) : $response;
    }

    /**
     * @return list<HttpRequest>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    public function lastRequest(): HttpRequest
    {
        return $this->requests[array_key_last($this->requests)]
            ?? throw new RuntimeException('No HTTP request was recorded.');
    }
}
