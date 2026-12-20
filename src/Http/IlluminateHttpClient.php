<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Http;

use BarmajTek\TransactionalMail\Contracts\HttpClient;
use BarmajTek\TransactionalMail\ValueObjects\HttpRequest;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;
use Illuminate\Http\Client\Factory;

final readonly class IlluminateHttpClient implements HttpClient
{
    public function __construct(
        private Factory $http,
    ) {}

    public function send(HttpRequest $request): HttpResponse
    {
        $pending = $this->http
            ->withHeaders($request->headers)
            ->acceptJson()
            ->timeout($request->timeoutSeconds)
            ->connectTimeout($request->connectTimeoutSeconds);

        // A signed request must reach the provider byte for byte, so a raw body
        // bypasses the JSON encoder that would otherwise serialize the payload.
        $response = $request->body === null
            ? $pending->asJson()->send($request->method, $request->url, ['json' => $request->json])
            : $pending->withBody($request->body, 'application/json')->send($request->method, $request->url);

        return new HttpResponse(
            status: $response->status(),
            headers: $response->headers(),
            body: $response->body(),
        );
    }
}
