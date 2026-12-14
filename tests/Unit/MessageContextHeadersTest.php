<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Context\MessageContextHeaders;
use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\Messages\ProviderMessageFactory;
use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use Symfony\Component\Mime\Email;

it('round trips a stable context while removing internal headers from provider payloads', function () {
    $email = (new Email)
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('Context test')
        ->text('Context test body');
    $context = new MessageContext(
        applicationId: 'example-app',
        purpose: 'password_reset',
        priority: Priority::Critical,
        idempotencyKey: 'password-reset/user-1/token-1',
        deadline: new DateTimeImmutable('2026-08-06T12:00:00+00:00'),
    );

    MessageContextHeaders::apply($email, $context, 'example.com');
    $resolved = MessageContextHeaders::resolve($email);
    $providerMessage = (new ProviderMessageFactory)->make($email, $context);

    expect($resolved)->not->toBeNull()
        ->and($resolved?->applicationId)->toBe($context->applicationId)
        ->and($resolved?->purpose)->toBe($context->purpose)
        ->and($resolved?->priority)->toBe(Priority::Critical)
        ->and($resolved?->idempotencyKey)->toBe($context->idempotencyKey)
        ->and($resolved?->idempotencyHash())->toBe($context->idempotencyHash())
        ->and($email->getHeaders()->get('Message-ID')?->getBodyAsString())
        ->toContain('@example.com')
        ->and($providerMessage->messageId)->toContain('@example.com')
        ->and($providerMessage->headers)->not->toHaveKey('Message-ID');
});
