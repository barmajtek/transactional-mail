# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.1.0] - 2026-12-23

### Added

- `CODE_OF_CONDUCT.md` (Contributor Covenant 2.1) and `SUPPORT.md` pointing to
  Discussions, linked from the README and CONTRIBUTING.md.
- A `coverage` CI job (PHP 8.4, PCOV) that runs the suite with code coverage,
  prints the per-file table in the job log and copies it to the job summary.
  Locally: `composer coverage` (needs PCOV or Xdebug).
- Weekly Dependabot updates for Composer dependencies and GitHub Actions,
  with development tools and actions grouped into one pull request each.
- PHP 8.5 in the CI matrix and in the documented requirements.
- Pest architecture tests that guard the package rules in CI: strict types in
  every file, no `env()` outside the published config, final provider
  adapters, no dependency from production code on the `Testing` namespace.
- `docs/comparison.md`: how the package differs from Laravel's `failover` and
  `roundrobin` mailers, with worked timeout and quota examples.
- `docs/recipes.md`: deriving idempotency keys, queued Mailables,
  Notifications and testing with `FakeHttpClient`, backed by
  `tests/Feature/RecipesTest.php`.
- `transactional-mail:quota --json` prints per-profile usage, limits,
  remaining headroom, reset times and circuit state as one JSON document for
  monitoring. The exit code is unchanged: non-zero when a profile cannot be read.

- Amazon SES adapter (`ses` driver, disabled by default): SES v2 `SendEmail`
  with raw MIME content, signed with a built-in AWS Signature Version 4
  implementation tested against the AWS test-suite vectors, with no AWS SDK
  dependency. SES has no idempotency token, so the profile declares no native
  idempotency and uncertain outcomes stay ambiguous.
- `HttpRequest::$body`: an optional exact request body that the Laravel HTTP
  client sends byte for byte, needed by providers that sign the body.

## [1.0.0] - 2026-12-14

Initial open-source release under the MIT License.

### Added

- Deterministic, quota-aware routing across Brevo, Resend and Mailjet through a
  `smart` Laravel mail transport.
- Shared Redis quota reservations (atomic Lua) with daily and monthly windows,
  safety margins, a critical-priority reserve, per-application fairness,
  circuit breakers, HMAC recipient suppressions and redacted event streams.
- Failover only after proven pre-acceptance failure; timeouts and malformed
  success responses are recorded as `ambiguous` and stop delivery.
- Stable idempotency keys, with native idempotency headers for Resend and Brevo.
- Optional database attempt ledger that stores no recipient, subject or body.
- Artisan commands: `doctor` (with a non-sending `--remote` Mailjet readiness
  check), `quota`, `route`, `consume-receipts` (with stale-entry reclaim through
  `XAUTOCLAIM`), `reconcile` and an allowlisted, confirmed `canary`.
- Open and click tracking turned off on every Mailjet message.
- Laravel 12 (12.52+) and 13 support on PHP 8.3 and 8.4.
- CI on GitHub Actions with a Redis service: Composer validation, Pint,
  Larastan level 8 and Pest, on lowest and latest dependencies.

### Changed

- Neutral defaults for open-source use: the Redis namespace defaults to
  `transactional-mail` and the Message-ID domain defaults to the host of
  `APP_URL`.

[1.1.0]: https://github.com/barmajtek/transactional-mail/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/barmajtek/transactional-mail/releases/tag/v1.0.0
