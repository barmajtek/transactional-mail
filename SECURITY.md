# Security policy

## Supported versions

| Version | Supported |
|---|---|
| 1.x | Yes |

## Reporting a vulnerability

Report vulnerabilities privately through GitHub Security Advisories:
<https://github.com/barmajtek/transactional-mail/security/advisories/new>

Do not open a public issue or discussion for a security problem, and never
include real credentials, recipient addresses, message bodies, provider message
IDs or production URLs in any report. Redacted reproductions are enough.

In scope, for example:

- Credential exposure through logs, exceptions, Redis, the ledger or telemetry.
- Plaintext recipients, subjects or bodies reaching operational state.
- A failover path that can send the same message through two providers after
  the first may have accepted it.
- Quota reservations that let concurrent workers or applications exceed a
  configured limit.
- Cross-application leakage through shared Redis keys or streams.

You should get an acknowledgement within 5 working days. Fixes are released as
patch versions and credited in the advisory unless you ask otherwise.

## If you suspect an incident in your deployment

1. Disable the affected provider profiles (`TRANSACTIONAL_MAIL_<PROVIDER>_ENABLED=false`).
2. Revoke exposed provider and webhook credentials and issue new ones.
3. Preserve redacted attempt and audit records.
4. Inspect provider activity and suppression state.
5. Rotate Redis credentials and client certificates if shared coordination may
   be affected.
6. Re-enable only after verified canaries.
