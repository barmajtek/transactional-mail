# Recipes

Short, copy-ready patterns for the first hour with the package. They assume
the `smart` mailer from the [README](../README.md#quickstart) is configured.
The patterns on this page are exercised by `tests/Feature/RecipesTest.php`, so
they are checked on every CI run.

## Derive the idempotency key

The key must identify one logical message and stay the same across retries.
Build it from something that already exists before the send and never changes:
the id of the record that caused the mail.

| Mail | Key | Why it is stable |
|---|---|---|
| Password reset | `'password-reset/'.$resetRequest->id` | One reset request, one mail |
| Receipt | `'receipt/'.$payment->id` | One payment, one receipt |
| Invoice reminder | `'invoice-reminder/'.$invoice->id.'/'.$reminderNumber` | A second reminder is a new message |
| Welcome mail | `'welcome/'.$user->id` | Sent once per account |

Avoid keys that change between attempts: `Str::uuid()`, `now()->timestamp`, the
queue job id, or anything read at send time that can differ on a retry. If a
key is wrong in this direction, a retried job becomes a second email.

The key is scoped by the application id, so two applications can use the same
key text without colliding.

When a delivery ledger is configured (`TRANSACTIONAL_MAIL_LEDGER=database`),
a repeated send with the same key returns the earlier accepted or ambiguous
outcome and does not call a provider again. With the default `null` ledger
there is no history to consult, so the key only protects retries inside the
provider's own idempotency window (Resend and Brevo).

## A queued Mailable

Put the context in the envelope so it is rebuilt from the Mailable's own data
every time the job runs, including retries.

```php
use BarmajTek\TransactionalMail\Context\MessageContextHeaders;
use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Mime\Email;

final class ReceiptMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public readonly Payment $payment) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your receipt',
            using: [
                function (Email $email): void {
                    MessageContextHeaders::apply($email, new MessageContext(
                        applicationId: 'billing-app',
                        purpose: 'receipt',
                        priority: Priority::Normal,
                        idempotencyKey: 'receipt/'.$this->payment->id,
                    ), 'example.com');
                },
            ],
        );
    }

    // content() and the rest as usual
}
```

Send it through the smart mailer:

```php
Mail::mailer('smart')->to($payment->email)->send(new ReceiptMail($payment));
```

Two things to keep in mind:

- Set the mailer on the send call, or make `smart` the default mailer. A
  queued Mailable keeps the mailer name it was sent with.
- Set a `deadline` on mail that is worthless late (a login code valid for 10
  minutes). A job that starts after its deadline is rejected instead of sent.
  Use `now()->addMinutes(10)->toDateTimeImmutable()`.

## A Notification

A Notification builds its mail in `toMail()`. Select the mailer and attach the
context with `withSymfonyMessage()`:

```php
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class InvoiceReady extends Notification
{
    public function __construct(public readonly Invoice $invoice) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->mailer('smart')
            ->subject('Your invoice is ready')
            ->line('Your invoice is ready.')
            ->withSymfonyMessage(function (Email $email): void {
                MessageContextHeaders::apply($email, new MessageContext(
                    applicationId: 'billing-app',
                    purpose: 'invoice_ready',
                    priority: Priority::Normal,
                    idempotencyKey: 'invoice-ready/'.$this->invoice->id,
                ), 'example.com');
            });
    }
}
```

A queued Notification (`implements ShouldQueue`) works the same way. In
strict mode (the default), a Notification that does not attach a context is
rejected with `message_context_required` instead of being routed blind.

## Test your application with FakeHttpClient

`FakeHttpClient` replaces the HTTP layer, so tests exercise the real routing
and adapters without a network call. Use the in-memory quota and ledger
drivers so no Redis is needed.

In `phpunit.xml` (or your test environment):

```xml
<env name="TRANSACTIONAL_MAIL_ENABLED" value="true"/>
<env name="TRANSACTIONAL_MAIL_QUOTA_DRIVER" value="memory"/>
<env name="TRANSACTIONAL_MAIL_LEDGER" value="memory"/>
<env name="TRANSACTIONAL_MAIL_RECIPIENT_HASH_KEY" value="test-key-test-key-test-key-test-key"/>
<env name="TRANSACTIONAL_MAIL_RESEND_ENABLED" value="true"/>
<env name="TRANSACTIONAL_MAIL_RESEND_API_KEY" value="test-api-key"/>
```

In the test, bind the fake before the first send and queue one response per
expected provider call:

```php
use BarmajTek\TransactionalMail\Contracts\HttpClient;
use BarmajTek\TransactionalMail\Testing\FakeHttpClient;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;

it('sends the receipt once', function () {
    config(['mail.mailers.smart' => ['transport' => 'smart']]);

    $http = (new FakeHttpClient)
        ->queue(new HttpResponse(200, [], '{"id":"provider-message-1"}'));
    $this->app->instance(HttpClient::class, $http);

    Mail::mailer('smart')->to('customer@example.com')->send(new ReceiptMail($payment));

    expect($http->requests())->toHaveCount(1)
        ->and($http->lastRequest()->headers['Idempotency-Key'])->toBeString();
});
```

The response body above is the Resend shape. Each adapter parses its own
provider's response, so queue a body that provider would return. To simulate a
failure, queue a response with the status the provider would send, for
example `new HttpResponse(429, [], '{}')` for a throttle. `queue()` also
accepts a closure that receives the `HttpRequest`, which is useful to assert on
the payload or to return a different response per call.

`FakeHttpClient` throws if more requests are made than responses were queued.
That is intentional: an unexpected extra provider call fails the test.

Do not use `Mail::fake()` to test routing. It replaces the mailer entirely, so
the context, quota and provider code never run. Use it only for tests that
care that "some mail was sent".

## See also

- [Comparison with failover and roundrobin](comparison.md)
- [Operations](operations.md) for what to do when mail is ambiguous or a quota runs out
