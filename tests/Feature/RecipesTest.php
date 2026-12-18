<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Context\MessageContextHeaders;
use BarmajTek\TransactionalMail\Contracts\HttpClient;
use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\Testing\FakeHttpClient;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;
use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

/*
 * These tests keep docs/recipes.md honest: each one runs the pattern the
 * recipe shows, through the real smart transport and a FakeHttpClient.
 */

function recipeHttp(): FakeHttpClient
{
    config(['mail.mailers.smart' => ['transport' => 'smart']]);
    $http = new FakeHttpClient;
    app()->instance(HttpClient::class, $http);

    return $http;
}

function recipeContext(string $key): MessageContext
{
    return new MessageContext(
        applicationId: 'test-application',
        purpose: 'recipe_test',
        priority: Priority::Critical,
        idempotencyKey: $key,
    );
}

final class RecipeResetMail extends Mailable
{
    public function __construct(public readonly string $resetRequestId) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Reset your password',
            using: [
                function (Email $email): void {
                    MessageContextHeaders::apply(
                        $email,
                        recipeContext('password-reset/'.$this->resetRequestId),
                        'example.com',
                    );
                },
            ],
        );
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>Reset</p>');
    }
}

final class RecipeInvoiceNotification extends Notification
{
    public function __construct(public readonly int $invoiceId) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->mailer('smart')
            ->subject('Invoice')
            ->line('Your invoice is ready.')
            ->withSymfonyMessage(function (Email $email): void {
                MessageContextHeaders::apply(
                    $email,
                    recipeContext('invoice-ready/'.$this->invoiceId),
                    'example.com',
                );
            });
    }
}

final class RecipeNotifiable
{
    use Notifiable;

    public function routeNotificationForMail(): string
    {
        return 'customer@example.com';
    }
}

it('derives the idempotency header from a stable property of the mailable', function () {
    $http = recipeHttp();
    $http->queue(new HttpResponse(200, [], '{"id":"m1"}'));

    Mail::mailer('smart')->to('customer@example.com')->send(new RecipeResetMail('req-42'));

    expect($http->requests())->toHaveCount(1)
        ->and($http->lastRequest()->headers['Idempotency-Key'])
        ->toBe(recipeContext('password-reset/req-42')->idempotencyHash());
});

it('does not call a provider again when a retry reuses the key and a ledger is configured', function () {
    $http = recipeHttp();
    $http->queue(new HttpResponse(200, [], '{"id":"m1"}'));

    Mail::mailer('smart')->to('customer@example.com')->send(new RecipeResetMail('req-42'));
    Mail::mailer('smart')->to('customer@example.com')->send(new RecipeResetMail('req-42'));

    expect($http->requests())->toHaveCount(1);
});

it('sends a notification through the smart mailer with its own context', function () {
    $http = recipeHttp();
    $http->queue(new HttpResponse(200, [], '{"id":"n1"}'));

    (new RecipeNotifiable)->notifyNow(new RecipeInvoiceNotification(7));

    expect($http->requests())->toHaveCount(1)
        ->and($http->lastRequest()->headers['Idempotency-Key'])
        ->toBe(recipeContext('invoice-ready/7')->idempotencyHash());
});

it('rejects a notification without a context in strict mode', function () {
    $http = recipeHttp();
    $notification = new class extends Notification
    {
        /** @return list<string> */
        public function via(object $notifiable): array
        {
            return ['mail'];
        }

        public function toMail(object $notifiable): MailMessage
        {
            return (new MailMessage)->mailer('smart')->line('No context.');
        }
    };

    (new RecipeNotifiable)->notifyNow($notification);
})->throws(Exception::class);
