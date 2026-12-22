# Transactional Mail for Laravel

[![CI](https://github.com/barmajtek/transactional-mail/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/barmajtek/transactional-mail/actions/workflows/ci.yml)
[![Packagist Version](https://img.shields.io/packagist/v/barmajtek/transactional-mail)](https://packagist.org/packages/barmajtek/transactional-mail)
[![Packagist Downloads](https://img.shields.io/packagist/dt/barmajtek/transactional-mail)](https://packagist.org/packages/barmajtek/transactional-mail)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE.md)
[![PHP 8.3+](https://img.shields.io/badge/php-8.3%2B-777bb4.svg)](composer.json)

Send Laravel transactional mail through Brevo, Resend, Mailjet and Amazon SES with shared
Redis quota reservations, and fail over to another provider only when the first
one provably did not accept the message.

## The problem

Laravel's built-in `failover` mailer tries the next transport whenever the
current one throws. That is fine for a single app on a paid plan. It goes wrong
in two common situations:

- **Duplicate sends.** A timeout after the request left your server does not
  mean the provider rejected it. Failing over at that point can deliver the same
  password reset or receipt twice, from two providers.
- **Blown quotas.** Free and low tiers cap sends per day and per month. Several
  apps or queue workers sharing one provider account cannot see each other's
  usage, so together they overrun the limit and the provider starts rejecting
  mail, often for the rest of the day.

This package replaces the "try the next one" loop with a router that reserves
capacity atomically in Redis before it calls a provider, and classifies every
provider response before it decides whether a second provider is safe.

## Safety guarantees

- **Redis quota reservations.** Daily and monthly capacity is reserved with an
  atomic Lua script before any HTTP call, so concurrent workers and separate
  applications sharing one provider account cannot oversubscribe it. To, Cc and
  Bcc recipients are each counted.
- **Pre-acceptance-only failover.** The router moves to another provider only
  after a proven pre-acceptance failure (an explicit throttle, quota, transient
  or configuration rejection). Timeouts and malformed success responses are
  recorded as `ambiguous`, and delivery stops for reconciliation.
- **Idempotency.** Every message carries a stable idempotency key. Resend and
  Brevo receive a native idempotency header; Mailjet has none, so any
  uncertainty with Mailjet is treated as ambiguous.
- **No credential or PII persistence.** Credentials are resolved on every send
  and never stored. Redis keys, streams and the optional database ledger hold
  hashes, counts, statuses and timestamps only: no recipient address, subject
  or body. Suppressions use an HMAC of the recipient.
- **Fail closed.** If Redis or the ledger is unavailable before a send, no
  provider is contacted. The `log` transport is never used as a fallback.

Exactly-once email delivery is not promised by any provider, and this package
does not claim it. It removes the duplicate sends and quota overruns that come
from the routing layer itself.

## Requirements

- PHP 8.3, 8.4 or 8.5
- Laravel 12.52+ or 13
- Redis (PhpRedis or Predis) for shared quota state
- An account with at least one of Brevo, Resend, Mailjet or Amazon SES

## Quickstart

Install the package:

```bash
composer require barmajtek/transactional-mail
```

Publish the configuration (and, optionally, the attempt ledger migration):

```bash
php artisan vendor:publish --tag=transactional-mail-config
php artisan vendor:publish --tag=transactional-mail-migrations
```

Add a Redis connection named `transactional_mail` in `config/database.php`
(every application that shares the provider accounts must point at the same
Redis), and a `smart` mailer in `config/mail.php`:

```php
// config/database.php
'redis' => [
    // ...
    'transactional_mail' => [
        'url' => env('TRANSACTIONAL_MAIL_REDIS_URL'),
        'host' => env('REDIS_HOST', '127.0.0.1'),
        'port' => env('REDIS_PORT', '6379'),
        'database' => env('TRANSACTIONAL_MAIL_REDIS_DB', '3'),
    ],
],

// config/mail.php
'mailers' => [
    // ...
    'smart' => ['transport' => 'smart'],
],
```

Enable the providers you have accounts for in `.env`:

```dotenv
TRANSACTIONAL_MAIL_ENABLED=true
TRANSACTIONAL_MAIL_APP_ID=billing-app
TRANSACTIONAL_MAIL_RECIPIENT_HASH_KEY=   # 32+ random bytes, not your APP_KEY

TRANSACTIONAL_MAIL_RESEND_ENABLED=true
TRANSACTIONAL_MAIL_RESEND_API_KEY=

TRANSACTIONAL_MAIL_BREVO_ENABLED=true
TRANSACTIONAL_MAIL_BREVO_API_KEY=

TRANSACTIONAL_MAIL_MAILJET_ENABLED=false
TRANSACTIONAL_MAIL_MAILJET_API_KEY=
TRANSACTIONAL_MAIL_MAILJET_SECRET_KEY=

TRANSACTIONAL_MAIL_SES_ENABLED=false
TRANSACTIONAL_MAIL_SES_ACCESS_KEY_ID=
TRANSACTIONAL_MAIL_SES_SECRET_ACCESS_KEY=
TRANSACTIONAL_MAIL_SES_REGION=
```

Daily and monthly limits, safety margins, routing weights and the reserve kept
for critical mail live per profile in `config/transactional-mail.php`. The
defaults match each provider's free tier at the time of writing; set them to
your plan.

Classify a message and send it:

```php
use BarmajTek\TransactionalMail\Context\MessageContextHeaders;
use BarmajTek\TransactionalMail\Enums\Priority;
use BarmajTek\TransactionalMail\ValueObjects\MessageContext;
use Illuminate\Mail\Mailables\Envelope;
use Symfony\Component\Mime\Email;

public function envelope(): Envelope
{
    return new Envelope(
        subject: 'Reset your password',
        using: [
            function (Email $email): void {
                MessageContextHeaders::apply($email, new MessageContext(
                    applicationId: 'billing-app',
                    purpose: 'password_reset',
                    priority: Priority::Critical,
                    idempotencyKey: 'password-reset/'.$this->resetRequestId,
                    deadline: now()->addMinutes(15)->toDateTimeImmutable(),
                ), 'example.com');
            },
        ],
    );
}
```

```php
Mail::mailer('smart')->to($user)->send(new PasswordResetMail($resetRequestId));
```

The idempotency key must identify one logical message and stay the same across
retries. Never generate a random key per attempt. In strict mode (the default)
mail without a context is rejected instead of being routed blind.

Check the setup before turning it on in production:

```bash
php artisan transactional-mail:doctor --remote
```

## How routing works

```mermaid
flowchart TD
    A[Mailable sent through the smart mailer] --> B[SmartTransport<br/>reads MessageContext, strips internal headers]
    B --> C{Recipient suppressed?}
    C -- yes --> X[Stop: suppressed]
    C -- no --> D[QuotaAwareRoutingPolicy<br/>drops disabled, open-circuit, incompatible<br/>and exhausted profiles, scores the rest]
    D --> E[Next candidate profile]
    E --> F[(Redis Lua script<br/>atomic reserve of daily, monthly<br/>and per-app capacity)]
    F -- no capacity --> E
    F -- reserved --> G[Provider adapter<br/>Resend / Brevo / Mailjet / SES]
    G --> H{Normalized outcome}
    H -- accepted --> I[Commit reservation<br/>record attempt, publish redacted event]
    H -- "throttled / quota / transient /<br/>configuration (pre-acceptance)" --> J[Release reservation] --> E
    H -- ambiguous --> K[Keep capacity consumed<br/>stop and reconcile]
    H -- permanent rejection --> L[Stop: do not retry]
    E -- no candidates left --> M[Fail: no provider could accept]
```

Each attempt is recorded before the provider is called. Accepted and ambiguous
attempts both consume capacity, so a crash between "sent" and "recorded" can
only under-use a quota, never overrun it.

## Supported providers

| Provider | Status | Native idempotency | Notes |
|---|---|---|---|
| [Resend](https://resend.com) | Supported | Yes | `Idempotency-Key` header |
| [Brevo](https://www.brevo.com) | Supported | Yes | Deterministic UUID idempotency header |
| [Mailjet](https://www.mailjet.com) | Supported | No | Send API v3.1; timeouts are ambiguous; `doctor --remote` checks sender and SPF/DKIM |
| [Amazon SES](https://aws.amazon.com/ses/) | Supported | No | SES v2 raw MIME, signed with built-in AWS Signature V4 (no AWS SDK); timeouts are ambiguous |
| Postmark | Planned | | [Roadmap](https://github.com/barmajtek/transactional-mail/issues) |
| Mailgun | Planned | | [Roadmap](https://github.com/barmajtek/transactional-mail/issues) |

New adapters implement `BarmajTek\TransactionalMail\Contracts\ProviderAdapter`.
See [CONTRIBUTING.md](CONTRIBUTING.md).

## Artisan commands

```bash
php artisan transactional-mail:doctor [--remote]
php artisan transactional-mail:quota [--json]
php artisan transactional-mail:route --purpose=password_reset --priority=critical
php artisan transactional-mail:consume-receipts --limit=100
php artisan transactional-mail:reconcile --provider=resend --attempt=<attempt-id>
php artisan transactional-mail:canary --to=you@example.com --confirm=SEND
```

`route` is a dry run that shows which profile would be picked. `canary` sends
one real message, only to addresses in `TRANSACTIONAL_MAIL_CANARY_ALLOWLIST`,
and only with `--confirm=SEND`.

## Documentation

- [Comparison with failover and roundrobin](docs/comparison.md): what differs and when the built-in mailers are enough
- [Recipes](docs/recipes.md): idempotency keys, queued Mailables, Notifications, testing with `FakeHttpClient`
- [Architecture](docs/architecture.md): send path, outcome model, state ownership, failure behaviour
- [Provider setup](docs/provider-setup.md): accounts, DNS, webhooks, secrets, activation checklist
- [Operations](docs/operations.md): monitoring, quota exhaustion, ambiguous delivery, Redis loss, rollback

## Testing

```bash
composer check   # composer validate --strict, Pint, Larastan (level 8), Pest
```

The Redis concurrency test forks 20 workers against a real Redis. It runs when
`TRANSACTIONAL_MAIL_TEST_REDIS_PORT` is set and the `redis` and `pcntl`
extensions are loaded:

```bash
TRANSACTIONAL_MAIL_TEST_REDIS_PORT=6379 composer test
```

## Contributing and security

Contributions are welcome; read [CONTRIBUTING.md](CONTRIBUTING.md) first and
follow the [Code of Conduct](CODE_OF_CONDUCT.md). For questions, see
[SUPPORT.md](SUPPORT.md).
Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md),
never in a public issue.

## License

MIT. See [LICENSE.md](LICENSE.md).
