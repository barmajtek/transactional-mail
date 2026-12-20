# Provider setup

Provider and DNS changes require the account owner. Never paste credentials
into tickets, chat or logs; if a key has ever been exposed, revoke it and issue
a new one before activation.

## Account policy

- Use one legitimate account for each provider.
- Create a distinct send-only API key per application where the provider
  supports it. All keys still share one account-level quota profile.
- Do not create or rotate through extra accounts to bypass free-plan limits.
- Review provider terms before changing account topology.

## Sender and DNS

1. Replace Gmail/free-mailbox sender identities with an address on your own
   authenticated domain.
2. Keep application-specific display names and reply-to addresses.
3. Configure unique DKIM selectors per provider.
4. Use provider-specific return-path and tracking subdomains to avoid DNS
   record conflicts.
5. Validate the SPF 10-lookup limit.
6. Start DMARC in monitoring mode, inspect reports, then tighten policy only
   after every legitimate provider aligns.
7. Disable click/open tracking for security-sensitive mail unless a product
   requirement justifies it.

The Resend free plan supports one domain, so applications that share a free
Resend account must share one sending domain.

## Documented free-tier metadata

These values are configuration defaults and must be rechecked before rollout:

- Brevo: 300 recipient-sends per day.
- Resend: 100 per day and 3,000 per month; inbound usage also counts.
- Mailjet: 200 per day and 6,000 per month, with a free-plan contact cap.

The router keeps a safety margin and counts To, Cc, and Bcc recipients
individually. Free tiers are not a delivery SLA.

## Webhooks

The package does not ship webhook routes. Point each provider's account-level
webhook at the service that owns receipts in your deployment (see
[architecture](architecture.md#state-ownership)), for example:

```text
POST https://mail-control.example.com/webhooks/transactional-mail/resend
POST https://mail-control.example.com/webhooks/transactional-mail/brevo
POST https://mail-control.example.com/webhooks/transactional-mail/mailjet/{private-path-token}
```

- Resend: configure the Svix signing secret.
- Brevo: configure a dedicated bearer token/custom authorization header.
- Mailjet: configure HTTPS basic authentication plus the private path token.
  Mailjet does not provide a cryptographic event signature, so also apply
  provider IP restrictions where operationally safe.

Never reuse a provider API key as a webhook credential.

## Secret names

Each Laravel consumer sets only the key issued to that application:

```text
TRANSACTIONAL_MAIL_BREVO_API_KEY
TRANSACTIONAL_MAIL_RESEND_API_KEY
TRANSACTIONAL_MAIL_MAILJET_API_KEY
TRANSACTIONAL_MAIL_MAILJET_SECRET_KEY
TRANSACTIONAL_MAIL_SES_ACCESS_KEY_ID
TRANSACTIONAL_MAIL_SES_SECRET_ACCESS_KEY
TRANSACTIONAL_MAIL_SES_REGION
TRANSACTIONAL_MAIL_SES_SESSION_TOKEN
TRANSACTIONAL_MAIL_RECIPIENT_HASH_KEY
```

The shared recipient HMAC key must be at least 32 random bytes and must differ
from every Laravel `APP_KEY`, provider credential, and webhook secret.

## Amazon SES

The SES adapter calls the SES v2 `SendEmail` API with raw MIME content, so
attachments, inline images and custom headers reach SES unchanged. Requests are
signed with AWS Signature Version 4 inside the package; the AWS SDK is not
required.

1. Verify the sending domain or address in SES for the region you use, with
   DKIM enabled.
2. Create an IAM user (or role) limited to `ses:SendRawEmail` on your verified
   identity, and issue an access key for it. Use a distinct key for each
   application.
3. Set `TRANSACTIONAL_MAIL_SES_ACCESS_KEY_ID`,
   `TRANSACTIONAL_MAIL_SES_SECRET_ACCESS_KEY` and
   `TRANSACTIONAL_MAIL_SES_REGION` (for example `eu-west-1`). Set
   `TRANSACTIONAL_MAIL_SES_SESSION_TOKEN` only for temporary credentials.
4. Set `TRANSACTIONAL_MAIL_SES_ENABLED=true`.
5. Copy your real sending limits from the SES account dashboard into the
   profile's `quota` block. New accounts start in the sandbox (200 messages per
   24 hours, verified recipients only); ask AWS for production access before
   relying on the profile.

SES offers no idempotency token for `SendEmail`, so the profile declares
`native_idempotency => false`: a timeout, a 5xx response or an acceptance
without a `MessageId` is ambiguous and stops fallback, as with Mailjet.
Throttling and sending-rate errors, daily quota errors, unverified identities
or sandbox recipients, and invalid input are mapped to the pre-acceptance
statuses described in `docs/architecture.md`.

## Activation checklist

1. `transactional-mail:doctor --remote` succeeds. This is a non-sending check.
2. DNS authentication passes in all provider dashboards. For Mailjet, retain only
   the non-secret SPF/DKIM status and provider `LastCheckAt` timestamp as evidence;
   never copy DNS record values, account metadata, or credentials into tickets/logs.
3. Shared Redis uses TLS, ACLs, persistence, and the expected namespace.
4. Webhook authentication and replay tests pass.
5. Add one private test mailbox to the canary allowlist.
6. Send exactly one explicitly confirmed canary through each enabled profile.
7. Confirm provider ID, webhook receipt, DKIM/SPF/DMARC alignment, and no
   duplicate.
8. Remove or narrow the canary allowlist after verification.
