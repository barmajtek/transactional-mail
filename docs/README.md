# Transactional Mail documentation

Documentation for `barmajtek/transactional-mail`, a Laravel package for
deterministic, quota-aware transactional delivery through Brevo, Resend,
and Mailjet. Start with the [repository README](../README.md) for the safety
guarantees, installation, required message context, commands, and testing.

## Documents

| Document | Covers |
|---|---|
| [Architecture](architecture.md) | Send path, outcome model, state ownership, provider behavior, failure behavior |
| [Operations](operations.md) | Normal checks, quota exhaustion, ambiguous delivery, provider quarantine, credential rotation, Redis loss, webhook replay, rollback |
| [Provider setup](provider-setup.md) | Account policy, sender and DNS, documented free-tier metadata, webhooks, secret names, activation checklist |
| [Security policy](../SECURITY.md) | Where to report suspected exposure or unauthorized sending, and the immediate response steps |
