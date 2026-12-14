## What this changes

<!-- One or two sentences. Link the issue: Closes #... -->

## Why

## How it was tested

- [ ] `composer check` passes locally
- [ ] Tests added or updated for the new behaviour
- [ ] Redis concurrency test run (`TRANSACTIONAL_MAIL_TEST_REDIS_PORT`), if quota or Redis code changed

## Checklist

- [ ] `CHANGELOG.md` updated under `Unreleased`
- [ ] Docs updated if behaviour or configuration changed
- [ ] No credentials, real recipient addresses or live provider responses in code, tests or fixtures
- [ ] Failover only follows a proven pre-acceptance outcome; anything uncertain stays `ambiguous`
