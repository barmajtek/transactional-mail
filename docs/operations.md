# Operations

## Normal checks

```bash
php artisan transactional-mail:doctor
php artisan transactional-mail:doctor --remote
php artisan transactional-mail:quota
php artisan transactional-mail:quota --json
php artisan transactional-mail:route --purpose=receipt --priority=normal
```

`--remote` is non-sending. For enabled Mailjet profiles it authenticates with the
account API, checks the configured sender, and reads the domain SPF/DKIM status.
Output is intentionally limited to profile IDs, normalized readiness codes,
non-secret status labels, the sender domain, and verification timestamps. It never
prints credentials, provider response bodies, DNS record values, sender IDs, or
account details. A blocked result such as `sender_not_validated`,
`spf_not_ready`, or `dkim_not_ready` requires the account/DNS owner to remediate
Mailjet before activation.

`quota --json` prints one JSON document for scripts and monitoring agents:

```json
{"profiles":[{"id":"resend","enabled":true,"status":"ok",
  "daily":{"used":12,"limit":100,"remaining":88,"resets_at":"2026-12-20T00:00:00+00:00"},
  "monthly":{"used":340,"limit":3000,"remaining":2660,"resets_at":"2027-01-01T00:00:00+00:00"},
  "circuit":{"state":"closed","failures":0,"open_until":null}}]}
```

A `limit` or `remaining` of `null` means unlimited. When a profile's ledger cannot
be read, its entry has `"status":"unavailable"` with `null` quota and circuit
fields, and the command exits with a non-zero code. The output contains no
credentials or recipient data.

Monitor:

- Daily and monthly quota headroom.
- Provider circuit state and latency.
- Webhook freshness.
- Ambiguous attempts.
- Hard bounces, complaints, and active suppressions.
- Shared Redis availability and persistence.

Receipt consumers reclaim entries left pending by interrupted workers before
reading new entries. Keep the default 60-second minimum idle time unless the
normal processing latency requires a larger value:

```bash
php artisan transactional-mail:consume-receipts --limit=250 --min-idle=60000
```

Control-plane releases must call `QuotaLedger::releaseSuppression()` as well as
updating their audit database; deleting only the database record leaves the
recipient blocked in shared Redis.

## Quota exhaustion

- Critical messages may use the configured reserve.
- Normal/background messages wait only when their deadline permits.
- Expired OTPs and security links fail; never deliver them hours later.
- Do not enable the `log` transport or report a logged message as delivered.
- If free capacity is routinely insufficient, approve a paid emergency profile
  rather than creating extra free accounts.

## Ambiguous delivery

1. Stop cross-provider retries.
2. Inspect the provider event/message history using the local attempt and
   provider profile.
3. Wait for the signed/authenticated provider webhook when appropriate.
4. Apply the normalized receipt to the originating application.
5. Resend only after non-acceptance is proven or the application owner
   explicitly accepts duplicate risk.

Mailjet uncertainty requires special care because it has no native send
idempotency key.

## Provider quarantine

Quarantine a provider profile (for example by setting its
`TRANSACTIONAL_MAIL_<PROVIDER>_ENABLED` flag to `false`, or through your own
audited control plane) and record the reason. Release it only after:

- Credentials and domain status are valid.
- Bounce/complaint cause is understood.
- Provider quota and account status are reconciled.
- A canary succeeds.

## Credential rotation

1. Create a replacement per-application key.
2. Update the deployment secret store.
3. Reload configuration and gracefully restart queue workers.
4. Run `transactional-mail:doctor`.
5. Send an allowlisted canary.
6. Revoke the old key.

The resolver reads credentials on every send, but Laravel configuration caching
still requires a config rebuild/reload after environment changes.

## Redis loss

If shared quota state is missing or corrupt:

1. Disable smart sending in all applications.
2. Restore Redis persistence if available.
3. Compare local attempt ledgers and provider usage dashboards/APIs.
4. Reconstruct conservative counters with safety headroom.
5. Re-enable one low-risk application and purpose.

Never assume the full free quota remains after state loss.

## Webhook replay

Provider webhooks are at-least-once and may arrive out of order. The webhook
receiver should deduplicate provider event IDs/hashes and records occurrence timestamps.
If receipt stream publication fails, keep the event unrelayed and retry safely;
do not duplicate business side effects.

## Rollback

- Disable `TRANSACTIONAL_MAIL_ENABLED`.
- Switch only to a previously verified real provider mailer.
- Preserve local delivery records and shared Redis for reconciliation.
- Do not clear application Redis broadly because it may contain user sessions.
- Roll back each application through its normal deployment process.
