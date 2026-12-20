<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Adapters\SesAdapter;
use BarmajTek\TransactionalMail\Credentials\ConfigCredentialResolver;
use BarmajTek\TransactionalMail\Enums\SendStatus;
use BarmajTek\TransactionalMail\Http\IlluminateHttpClient;
use BarmajTek\TransactionalMail\Testing\FakeHttpClient;
use BarmajTek\TransactionalMail\Testing\FrozenClock;
use BarmajTek\TransactionalMail\Tests\Support\TestFactory;
use BarmajTek\TransactionalMail\ValueObjects\HttpRequest;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;
use BarmajTek\TransactionalMail\ValueObjects\SendOutcome;
use Illuminate\Config\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;

/**
 * @param  array<string, string>  $extra
 * @return array{SendOutcome, FakeHttpClient}
 */
function sesFixture(FakeHttpClient $http, array $extra = []): array
{
    $clock = new FrozenClock(new DateTimeImmutable('2026-12-20T10:00:00+00:00'));
    $credentials = new ConfigCredentialResolver(new Repository([
        'transactional-mail' => [
            'credentials' => ['ses' => array_merge([
                'access_key_id' => 'AKIDEXAMPLE',
                'secret_access_key' => 'private-ses-secret',
                'region' => 'eu-west-1',
            ], $extra)],
        ],
    ]));
    $profile = TestFactory::profile('ses', 'ses');
    $message = TestFactory::message('ses-message');

    return [
        (new SesAdapter($http, $credentials, $clock))->send(
            $profile,
            $message,
            adapterAttempt($profile->id, 'ses', $message->context->idempotencyHash(), $clock),
        ),
        $http,
    ];
}

function sesError(int $status, string $type, string $message = 'Rejected.'): HttpResponse
{
    return new HttpResponse(
        $status,
        ['x-amzn-ErrorType' => $type],
        json_encode(['message' => $message], JSON_THROW_ON_ERROR),
    );
}

it('sends a signed SES v2 raw message and parses the message id', function () {
    [$outcome, $http] = sesFixture((new FakeHttpClient)->queue(
        new HttpResponse(200, [], '{"MessageId":"ses-message-1"}'),
    ));
    $request = $http->lastRequest();
    $body = json_decode((string) $request->body, true, flags: JSON_THROW_ON_ERROR);

    expect($outcome->status)->toBe(SendStatus::Accepted)
        ->and($outcome->providerMessageId)->toBe('ses-message-1')
        ->and($request->method)->toBe('POST')
        ->and($request->url)->toBe('https://email.eu-west-1.amazonaws.com/v2/email/outbound-emails')
        ->and($request->headers['Host'])->toBe('email.eu-west-1.amazonaws.com')
        ->and($request->headers['X-Amz-Date'])->toBe('20261220T100000Z')
        ->and($request->headers['Authorization'])->toStartWith(
            'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20261220/eu-west-1/ses/aws4_request, '
            .'SignedHeaders=accept;content-type;host;x-amz-date, Signature=',
        )
        ->and($body['Destination']['ToAddresses'])->toBe(['recipient-1@example.com'])
        ->and(base64_decode($body['Content']['Raw']['Data'], true))->toBe('test-message')
        ->and($request->__debugInfo()['headers']['Authorization'])->toBe('[REDACTED]');
});

it('includes the session token in the signed headers when configured', function () {
    [, $http] = sesFixture(
        (new FakeHttpClient)->queue(new HttpResponse(200, [], '{"MessageId":"ses-message-2"}')),
        ['session_token' => 'temporary-token'],
    );
    $headers = $http->lastRequest()->headers;

    expect($headers['X-Amz-Security-Token'])->toBe('temporary-token')
        ->and($headers['Authorization'])->toContain('x-amz-security-token');
});

it('treats a success without a message id as ambiguous', function () {
    [$outcome] = sesFixture((new FakeHttpClient)->queue(new HttpResponse(200, [], '{}')));

    expect($outcome->status)->toBe(SendStatus::Ambiguous)
        ->and($outcome->permitsFallback())->toBeFalse();
});

it('classifies SES failures', function (HttpResponse $response, SendStatus $status, bool $safe) {
    [$outcome] = sesFixture((new FakeHttpClient)->queue($response));

    expect($outcome->status)->toBe($status)
        ->and($outcome->provenPreAcceptance)->toBe($safe);
})->with([
    'sending rate' => [sesError(429, 'TooManyRequestsException', 'Maximum sending rate exceeded.'), SendStatus::Throttled, true],
    'daily quota' => [sesError(400, 'LimitExceededException', 'Daily message quota exceeded.'), SendStatus::QuotaExhausted, true],
    'daily quota as throttling' => [sesError(429, 'TooManyRequestsException', 'Daily message quota exceeded.'), SendStatus::QuotaExhausted, true],
    'unverified identity' => [sesError(400, 'MessageRejected', 'Email address is not verified.'), SendStatus::ConfigurationFailure, true],
    'sandbox recipient' => [sesError(400, 'MessageRejected', 'Account is in the sandbox.'), SendStatus::ConfigurationFailure, true],
    'unverified mail from domain' => [sesError(400, 'MailFromDomainNotVerifiedException'), SendStatus::ConfigurationFailure, true],
    'suspended account' => [sesError(400, 'AccountSuspendedException'), SendStatus::ConfigurationFailure, true],
    'bad signature' => [sesError(403, 'InvalidSignatureException'), SendStatus::ConfigurationFailure, true],
    'invalid input' => [sesError(400, 'BadRequestException', 'Invalid parameter.'), SendStatus::PermanentRejection, true],
    'content rejected' => [sesError(400, 'MessageRejected', 'Illegal address.'), SendStatus::PermanentRejection, true],
    'error type with namespace' => [new HttpResponse(400, ['x-amzn-ErrorType' => 'MessageRejected:http://internal.amazon.com/coral/'], '{"message":"Illegal address."}'), SendStatus::PermanentRejection, true],
    'type only in the body' => [new HttpResponse(429, [], '{"__type":"com.amazon#TooManyRequestsException","message":"Slow down."}'), SendStatus::Throttled, true],
    'server error' => [sesError(500, 'InternalFailure'), SendStatus::Ambiguous, false],
    'bad gateway' => [new HttpResponse(502, [], '<html>bad gateway</html>'), SendStatus::Ambiguous, false],
    'non-json 400' => [new HttpResponse(400, [], 'not json'), SendStatus::PermanentRejection, true],
]);

it('treats a transport failure as ambiguous', function () {
    [$outcome] = sesFixture(new FakeHttpClient);

    expect($outcome->status)->toBe(SendStatus::Ambiguous);
});

it('reports missing credentials as a configuration failure', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-12-20T10:00:00+00:00'));
    $credentials = new ConfigCredentialResolver(new Repository([
        'transactional-mail' => ['credentials' => ['ses' => ['access_key_id' => 'AKIDEXAMPLE']]],
    ]));
    $profile = TestFactory::profile('ses', 'ses');
    $message = TestFactory::message('ses-missing');
    $http = new FakeHttpClient;

    $outcome = (new SesAdapter($http, $credentials, $clock))->send(
        $profile,
        $message,
        adapterAttempt($profile->id, 'ses', $message->context->idempotencyHash(), $clock),
    );

    expect($outcome->status)->toBe(SendStatus::ConfigurationFailure)
        ->and($http->requests())->toBe([]);
});

it('keeps credentials out of outcomes', function () {
    [$outcome, $http] = sesFixture((new FakeHttpClient)->queue(
        sesError(403, 'InvalidSignatureException', 'Signature for private-ses-secret does not match.'),
    ));
    $encoded = json_encode($outcome, JSON_THROW_ON_ERROR);

    expect($encoded)->not->toContain('private-ses-secret')
        ->and($encoded)->not->toContain('AKIDEXAMPLE')
        ->and(print_r($http->lastRequest(), true))->not->toContain('private-ses-secret');
});

it('sends the signed body byte for byte through the Laravel HTTP client', function () {
    $factory = new Factory;
    $factory->fake(['*' => Factory::response('{"MessageId":"ses-live-1"}', 200)]);
    $body = '{"a":"/slash","b":"caf'."\u{e9}".'"}';

    $response = (new IlluminateHttpClient($factory))->send(new HttpRequest(
        method: 'POST',
        url: 'https://email.eu-west-1.amazonaws.com/v2/email/outbound-emails',
        headers: ['Content-Type' => 'application/json', 'Authorization' => 'signed'],
        json: [],
        body: $body,
    ));

    $factory->assertSent(static fn (Request $sent): bool => $sent->body() === $body
        && $sent->hasHeader('Authorization', 'signed')
        && $sent->hasHeader('Content-Type', 'application/json'));
    expect($response->status)->toBe(200);
});
