# Architecture

## Send path

1. An application Mailable or Notification adds `MessageContext` through internal
   headers and selects the `smart` Laravel mailer.
2. `SmartTransport` converts the Symfony `Email` into a normalized
   `ProviderMessage`. Internal context headers are removed from provider
   payloads.
3. `QuotaAwareRoutingPolicy` excludes disabled, unhealthy, incompatible,
   expired, or capacity-constrained profiles and scores the remainder.
4. `RedisQuotaLedger` atomically reserves global and per-application capacity.
5. `SmartRouter` records an attempt, invokes one provider adapter, records the
   normalized outcome, and commits or releases the reservation.
6. Only a proven pre-acceptance transient/configuration/quota outcome may move
   to another provider.
7. Accepted and ambiguous attempts consume capacity. Ambiguous attempts stop.
8. Redacted outcome events are appended to the shared Redis stream, where an
   optional control plane (for example, the service that receives provider
   webhooks) can consume them.

## Outcome model

- `accepted`: provider returned a message identifier.
- `permanent_rejection`: invalid recipient or request; do not retry.
- `transient_rejection`: proven non-acceptance that may retry.
- `throttled`: proven non-acceptance; another eligible profile may be used.
- `quota_exhausted`: no capacity remains in the provider profile.
- `suppressed`: the recipient hash is globally suppressed.
- `configuration_failure`: provider profile cannot send.
- `ambiguous`: request may have been accepted; never cross-provider retry.

## State ownership

Shared Redis owns short-lived routing state:

- Daily and monthly counters.
- Per-application weighted shares.
- Reservation leases.
- Circuit state.
- HMAC recipient suppression keys.
- Redacted telemetry and receipt streams.

Each host application owns durable business delivery state. The optional
package ledger stores only attempt identifiers, provider/profile IDs,
idempotency hashes, counts, status, provider-message-ID hashes, and timestamps.
It stores no recipient, subject, or body.

The package does not ship a control plane. A deployment that runs several
applications against the same provider accounts typically adds one service
that owns:

- Authenticated provider webhook ingress.
- Provider-message-to-application mapping.
- Redacted normalized event history.
- Global hard-bounce and complaint suppression (through
  `QuotaLedger::suppress()` and `QuotaLedger::releaseSuppression()`).
- An operational dashboard and audited quarantine actions.

Normalized receipts are published to per-application Redis streams and read
back by each application with `transactional-mail:consume-receipts`.

## Provider behavior

- Resend: API idempotency header and provider message ID.
- Brevo: deterministic UUID idempotency header and provider message ID.
- Mailjet: API v3.1 response IDs, but no native idempotency claim. Any timeout
  or malformed success response is ambiguous.

## Failure behavior

- Redis unavailable before send: fail closed; queue retries according to the
  message deadline.
- Ledger unavailable before send: do not contact a provider.
- Provider timeout after request submission: ambiguous.
- Telemetry unavailable after a known provider outcome: preserve the known
  outcome; local durable state remains authoritative.
- Reservation cleanup unavailable: leave capacity conservatively consumed
  until reconciliation.
