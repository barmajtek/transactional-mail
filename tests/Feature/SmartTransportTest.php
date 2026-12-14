<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Context\MessageContextRegistry;
use BarmajTek\TransactionalMail\Contracts\HttpClient;
use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\Exceptions\SmartTransportException;
use BarmajTek\TransactionalMail\Testing\FakeHttpClient;
use BarmajTek\TransactionalMail\Transport\SmartTransport;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;
use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use Symfony\Component\Mime\Email;

it('requires context in strict mode and sends through the registered smart transport', function () {
    $http = (new FakeHttpClient)->queue(new HttpResponse(
        200,
        [],
        '{"id":"provider-message-1"}',
    ));
    app()->instance(HttpClient::class, $http);
    $transport = app(SmartTransport::class);
    $email = transportEmail('first@example.com');

    expect(fn () => $transport->send($email))
        ->toThrow(SmartTransportException::class, 'message_context_required');

    app(MessageContextRegistry::class)->attach($email, transportContext('message-1'));
    $sent = $transport->send($email);

    expect($sent?->getMessageId())->toBe('provider-message-1')
        ->and($http->lastRequest()->headers['Authorization'])->toBe('Bearer test-api-key');
});

it('resolves credentials for every send on a long-lived transport', function () {
    $http = (new FakeHttpClient)
        ->queue(new HttpResponse(200, [], '{"id":"provider-message-1"}'))
        ->queue(new HttpResponse(200, [], '{"id":"provider-message-2"}'));
    app()->instance(HttpClient::class, $http);
    $transport = app(SmartTransport::class);

    $first = transportEmail('first@example.com');
    app(MessageContextRegistry::class)->attach($first, transportContext('message-1'));
    $transport->send($first);

    config(['transactional-mail.credentials.resend.api_key' => 'rotated-test-api-key']);
    $second = transportEmail('second@example.com');
    app(MessageContextRegistry::class)->attach($second, transportContext('message-2'));
    $transport->send($second);

    expect($http->requests()[0]->headers['Authorization'])->toBe('Bearer test-api-key')
        ->and($http->requests()[1]->headers['Authorization'])->toBe('Bearer rotated-test-api-key');
});

function transportEmail(string $recipient): Email
{
    return (new Email)
        ->from('sender@example.com')
        ->to($recipient)
        ->subject('Transport test')
        ->text('Transport test body');
}

function transportContext(string $key): MessageContext
{
    return new MessageContext(
        applicationId: 'test-application',
        purpose: 'transport_test',
        priority: Priority::Normal,
        idempotencyKey: $key,
        deadline: now()->addMinutes(5)->toDateTimeImmutable(),
    );
}
