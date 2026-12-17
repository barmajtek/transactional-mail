# Comparison with Laravel's failover and roundrobin mailers

Laravel ships two composite mailers, `failover` and `roundrobin`, built on the
Symfony Mailer transports of the same names. This page explains what they do,
where this package behaves differently, and when the built-in mailers are the
better choice. Check the current Laravel and Symfony Mailer documentation for
the exact options of your framework version.

## What the built-in mailers do

- `failover` sends through the first listed mailer. If that mailer throws a
  transport exception, it tries the next one, and so on.
- `roundrobin` picks a mailer from the list for each send, spreading mail
  across them, and moves on to another one when a send throws.

Both decide only on one signal: did the call throw. Neither one knows what the
provider did with the request, and neither one knows how much of a provider's
quota is left.

## Side by side

| Question | `failover` / `roundrobin` | This package |
|---|---|---|
| When does it try another provider? | When the current transport throws | Only after a proven pre-acceptance failure (throttle, quota, transient rejection, configuration failure) |
| A timeout after the request was sent | Treated as a failure, next provider is tried | Recorded as `ambiguous`; delivery stops for reconciliation |
| Malformed "success" response | Depends on the transport | Recorded as `ambiguous` |
| Provider daily or monthly limits | Not tracked | Reserved atomically in Redis before the call |
| Several apps or workers on one provider account | Each counts on its own | One shared counter, with per-application shares |
| Idempotency | Not provided | Stable key per logical message; native header on Resend and Brevo |
| Unhealthy provider | Retried on every send | Circuit state, with a cooldown per profile |
| Redis or ledger unavailable | Not applicable | Fails closed; no provider is contacted |
| Setup cost | Two lines of mail config | Redis, a profile per provider, a message context on each mail |

## Worked example: a timeout

A password reset is sent through two providers, A first and B second. The
request to A leaves your server, A accepts it and queues the message, and the
response is lost on the way back. Your HTTP client times out after 10 seconds.

With `failover`:

1. The timeout surfaces as a transport exception.
2. The mailer moves to B and sends the same reset email.
3. The user receives two emails, from two providers, with two different reset
   links or the same link twice. If the link is single-use, the second email
   can arrive already spent.

With this package:

1. The provider adapter sees the exception and returns
   `SendStatus::Ambiguous` with the code `network_outcome_unknown`. The code
   is in `AbstractApiAdapter::send()`.
2. The router does not try B. The attempt keeps its capacity consumed, because
   the message may have been accepted.
3. The job fails with a clear status. Your queue retries it later with the
   same idempotency key, or an operator checks the provider's history with
   `php artisan transactional-mail:reconcile`.

On Resend and Brevo the retry in step 3 is safe: the provider returns the
original result for a repeated idempotency key instead of sending twice.
Mailjet has no native idempotency, so a retry there needs a manual check first.

The trade-off is deliberate. After an ambiguous outcome a message can be late;
it is not sent twice by the routing layer.

## Worked example: a quota

A free plan allows 100 messages a day. Four queue workers and a second
application all send through it.

With `failover`, every sender keeps calling the provider until it starts
rejecting mail. Mail that fails late in the day falls through to the next
mailer only after the first one has already rejected it, and the provider may
suspend or throttle the account for the rest of the day.

With this package, each send reserves capacity in Redis first. The profile
keeps a safety margin and a reserve for critical mail. When the reserve is
all that is left, normal and background mail is routed to another profile or
waits until its deadline, and password resets still go out.

## When the built-in mailers are enough

Stay with `failover` or `roundrobin` when all of these hold:

- One application, one provider account on a paid plan, no quota pressure.
- A duplicate email is acceptable, or the message is idempotent for the
  reader (a newsletter digest, a notification that repeats the same fact).
- You do not run Redis, and do not want to.

Use this package when a duplicate is harmful (password resets, one-time codes,
receipts, invoices), when several applications share free or low-tier
provider accounts, or when you need to know after the fact why a message did
or did not move to another provider.

## Moving from one to the other

The package registers a `smart` mailer. Keep your existing mailers in
`config/mail.php`, add `smart` beside them, and point one Mailable at it:

```php
Mail::mailer('smart')->to($user)->send(new PasswordResetMail($resetRequestId));
```

Mail without a message context is rejected in strict mode, so migrate one
purpose at a time, starting with the mail where a duplicate costs the most.
See the [README](../README.md#quickstart) for the context and
[provider setup](provider-setup.md) for the activation checklist.
