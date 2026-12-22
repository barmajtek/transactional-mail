# Contributing

Thanks for helping. Bug reports, provider adapters, documentation fixes and
tests are all welcome.

## Local development

Requirements: PHP 8.3, 8.4 or 8.5 with the `json` extension, Composer 2, and
optionally Redis plus the `redis` and `pcntl` extensions for the concurrency
test.

```bash
git clone https://github.com/barmajtek/transactional-mail.git
cd transactional-mail
composer install
composer check
```

`composer check` runs, in order:

| Script | What it runs |
|---|---|
| `composer validate --strict` | Composer metadata validation |
| `composer lint` | Pint in test mode (`composer format` fixes style) |
| `composer analyse` | Larastan, level 8, over `src` and `tests` |
| `composer test` | Pest |
| `composer coverage` | Pest with code coverage (needs PCOV or Xdebug; not part of `check`, CI runs it in its own job) |

To include the multi-process Redis reservation test, start a disposable Redis
and point the suite at it:

```bash
docker run --rm -d --name tm-redis -p 6379:6379 redis:7-alpine
TRANSACTIONAL_MAIL_TEST_REDIS_PORT=6379 composer test
```

To check against Laravel 12 instead of 13:

```bash
composer update -W --with "illuminate/support:^12.52" --with "orchestra/testbench:^10.6"
```

## Pull requests

- Open an issue first for anything larger than a small fix, so the approach can
  be agreed before you write it.
- Keep each pull request to one change, with tests for the behaviour it adds or
  fixes. `composer check` must pass; CI runs it on PHP 8.3, 8.4 and 8.5, Laravel 12
  and 13, with lowest and latest dependencies.
- Update `CHANGELOG.md` under an `Unreleased` heading, and the docs when
  behaviour or configuration changes.
- Never commit real credentials, recipient addresses or provider responses
  copied from a live account. Use `example.com` addresses and obvious fake keys.

## Adding a provider adapter

1. Implement `BarmajTek\TransactionalMail\Contracts\ProviderAdapter`, usually by
   extending `Adapters\AbstractApiAdapter`.
2. Map every provider response to a `SendStatus`. The rule that matters most:
   only a response that proves the provider did **not** accept the message may
   be a pre-acceptance status (`throttled`, `quota_exhausted`,
   `transient_rejection`, `configuration_failure`). Timeouts, connection resets
   after the request was sent, and success responses without a message ID are
   `ambiguous`.
3. Send the message's idempotency key in the provider's native header if it has
   one, and declare `native_idempotency` in the profile capabilities.
4. Never put credentials, recipients, subjects or bodies in exceptions, outcome
   details or telemetry. `Support\Redactor` and the existing adapter tests show
   the expected shape.
5. Register the adapter in `TransactionalMailServiceProvider`, add a default
   profile to `config/transactional-mail.php`, and document setup in
   `docs/provider-setup.md`.
6. Add tests with `Testing\FakeHttpClient` covering accepted, rejected,
   throttled, quota and ambiguous responses.

## Conduct and support

Participation is governed by the [Code of Conduct](CODE_OF_CONDUCT.md). Usage
questions go to Discussions, see [SUPPORT.md](SUPPORT.md).

## Security

Do not report vulnerabilities in public issues. See [SECURITY.md](SECURITY.md).
