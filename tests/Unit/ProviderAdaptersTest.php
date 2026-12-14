<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Adapters\BrevoAdapter;
use BarmajTek\TransactionalMail\Adapters\MailjetAdapter;
use BarmajTek\TransactionalMail\Adapters\ResendAdapter;
use BarmajTek\TransactionalMail\Credentials\ConfigCredentialResolver;
use BarmajTek\TransactionalMail\Enums\SendStatus;
use BarmajTek\TransactionalMail\Testing\FakeHttpClient;
use BarmajTek\TransactionalMail\Testing\FrozenClock;
use BarmajTek\TransactionalMail\Tests\Support\TestFactory;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;
use BarmajTek\TransactionalMail\ValueObjects\SendAttempt;
use Illuminate\Config\Repository;

it('sends Resend requests with provider idempotency and parses acceptance', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T10:00:00+00:00'));
    $http = (new FakeHttpClient)->queue(new HttpResponse(
        200,
        [
            'x-ratelimit-remaining' => '9',
            'x-resend-daily-quota' => '12',
            'x-resend-monthly-quota' => '250',
        ],
        '{"id":"resend-message-1"}',
    ));
    $credentials = new ConfigCredentialResolver(new Repository([
        'transactional-mail' => [
            'credentials' => ['resend' => ['api_key' => 'private-resend-key']],
        ],
    ]));
    $profile = TestFactory::profile('resend', 'resend', nativeIdempotency: true);
    $message = TestFactory::message('resend-idempotency');
    $attempt = adapterAttempt($profile->id, 'resend', $message->context->idempotencyHash(), $clock);

    $outcome = (new ResendAdapter($http, $credentials, $clock))
        ->send($profile, $message, $attempt);
    $request = $http->lastRequest();

    expect($outcome->status)->toBe(SendStatus::Accepted)
        ->and($outcome->providerMessageId)->toBe('resend-message-1')
        ->and($outcome->quota?->genericRemaining)->toBe(9)
        ->and($outcome->quota?->dailyRemaining)->toBe(88)
        ->and($outcome->quota?->monthlyRemaining)->toBe(750)
        ->and($request->headers['Authorization'])->toBe('Bearer private-resend-key')
        ->and($request->headers['Idempotency-Key'])->toBe($message->context->idempotencyHash())
        ->and($request->__debugInfo()['headers']['Authorization'])->toBe('[REDACTED]');
});

it('adds a deterministic Brevo UUID idempotency header to the payload', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T10:00:00+00:00'));
    $http = (new FakeHttpClient)->queue(new HttpResponse(
        201,
        [],
        '{"messageId":"brevo-message-1"}',
    ));
    $credentials = new ConfigCredentialResolver(new Repository([
        'transactional-mail' => [
            'credentials' => ['brevo' => ['api_key' => 'private-brevo-key']],
        ],
    ]));
    $profile = TestFactory::profile('brevo', 'brevo', nativeIdempotency: true);
    $message = TestFactory::message('brevo-idempotency');
    $attempt = adapterAttempt($profile->id, 'brevo', $message->context->idempotencyHash(), $clock);

    $outcome = (new BrevoAdapter($http, $credentials, $clock))
        ->send($profile, $message, $attempt);
    $request = $http->lastRequest();
    $idempotency = $request->json['headers']['Idempotency-Key'] ?? null;

    expect($outcome->status)->toBe(SendStatus::Accepted)
        ->and($idempotency)->toBeString()
        ->and($idempotency)->toMatch(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[45][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
        )
        ->and($request->headers['api-key'])->toBe('private-brevo-key');
});

it('normalizes Mailjet sender validation rejection as a configuration failure', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T10:00:00+00:00'));
    $credentials = new ConfigCredentialResolver(new Repository([
        'transactional-mail' => [
            'credentials' => [
                'mailjet' => ['api_key' => 'mailjet-public', 'secret_key' => 'mailjet-private'],
            ],
        ],
    ]));
    $http = (new FakeHttpClient)->queue(new HttpResponse(403, [], json_encode([
        'Messages' => [[
            'Status' => 'error',
            'Errors' => [[
                'ErrorCode' => 'send-0008',
                'ErrorMessage' => 'sender@example.com is not an authorized sender email address for your account.',
                'ErrorRelatedTo' => ['From'],
                'ErrorIdentifier' => 'provider-private-id',
            ]],
        ]],
    ], JSON_THROW_ON_ERROR)));
    $profile = TestFactory::profile('mailjet', 'mailjet');
    $message = TestFactory::message('mailjet-sender-validation');

    $outcome = (new MailjetAdapter($http, $credentials, $clock))->send(
        $profile,
        $message,
        adapterAttempt($profile->id, 'mailjet', $message->context->idempotencyHash(), $clock),
    );

    expect($outcome->status)->toBe(SendStatus::ConfigurationFailure)
        ->and($outcome->errorCode)->toBe('sender_not_validated')
        ->and($outcome->provenPreAcceptance)->toBeTrue()
        ->and(json_encode($outcome, JSON_THROW_ON_ERROR))->not->toContain('provider-private-id');
});

it('turns off Mailjet open and click tracking on every message', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T10:00:00+00:00'));
    $http = (new FakeHttpClient)->queue(new HttpResponse(
        200,
        [],
        '{"Messages":[{"Status":"success","To":[{"MessageUUID":"mailjet-uuid-1"}]}]}',
    ));
    $credentials = new ConfigCredentialResolver(new Repository([
        'transactional-mail' => [
            'credentials' => [
                'mailjet' => ['api_key' => 'mailjet-public', 'secret_key' => 'mailjet-private'],
            ],
        ],
    ]));
    $profile = TestFactory::profile('mailjet', 'mailjet');
    $message = TestFactory::message('mailjet-tracking');

    $outcome = (new MailjetAdapter($http, $credentials, $clock))->send(
        $profile,
        $message,
        adapterAttempt($profile->id, 'mailjet', $message->context->idempotencyHash(), $clock),
    );
    $payload = $http->lastRequest()->json['Messages'][0];

    expect($outcome->status)->toBe(SendStatus::Accepted)
        ->and($outcome->providerMessageId)->toBe('mailjet-uuid-1')
        ->and($payload['TrackOpens'])->toBe('disabled')
        ->and($payload['TrackClicks'])->toBe('disabled');
});

it('classifies explicit quota rejection as safe and network uncertainty as ambiguous', function () {
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-06T10:00:00+00:00'));
    $credentials = new ConfigCredentialResolver(new Repository([
        'transactional-mail' => [
            'credentials' => [
                'mailjet' => ['api_key' => 'mailjet-public', 'secret_key' => 'mailjet-private'],
            ],
        ],
    ]));
    $profile = TestFactory::profile('mailjet', 'mailjet');
    $message = TestFactory::message('mailjet-idempotency');
    $attempt = adapterAttempt($profile->id, 'mailjet', $message->context->idempotencyHash(), $clock);

    $throttledHttp = (new FakeHttpClient)->queue(new HttpResponse(429, ['retry-after' => '60'], '{}'));
    $throttled = (new MailjetAdapter($throttledHttp, $credentials, $clock))
        ->send($profile, $message, $attempt);

    $ambiguous = (new MailjetAdapter(new FakeHttpClient, $credentials, $clock))
        ->send($profile, $message, $attempt);

    expect($throttled->status)->toBe(SendStatus::Throttled)
        ->and($throttled->provenPreAcceptance)->toBeTrue()
        ->and($throttled->permitsFallback())->toBeTrue()
        ->and($ambiguous->status)->toBe(SendStatus::Ambiguous)
        ->and($ambiguous->permitsFallback())->toBeFalse();
});

function adapterAttempt(
    string $profile,
    string $provider,
    string $idempotencyHash,
    FrozenClock $clock,
): SendAttempt {
    return new SendAttempt(
        id: 'attempt-test',
        profileId: $profile,
        provider: $provider,
        applicationId: 'test-app',
        idempotencyHash: $idempotencyHash,
        sequence: 1,
        recipientCount: 1,
        startedAt: $clock->now(),
    );
}
