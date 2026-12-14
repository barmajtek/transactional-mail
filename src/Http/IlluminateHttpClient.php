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
        $response = $this->http
            ->withHeaders($request->headers)
            ->acceptJson()
            ->asJson()
            ->timeout($request->timeoutSeconds)
            ->connectTimeout($request->connectTimeoutSeconds)
            ->send($request->method, $request->url, ['json' => $request->json]);

        return new HttpResponse(
            status: $response->status(),
            headers: $response->headers(),
            body: $response->body(),
        );
    }
}
