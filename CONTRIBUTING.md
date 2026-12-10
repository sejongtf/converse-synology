# Contributing

Package usage is in [README.md](README.md); architecture and constraints are in
[AGENTS.md](AGENTS.md).

## Setup and checks

Work on `0.x`.

```bash
composer install
```

`composer.lock` is not committed; CI resolves dependencies from the constraints.

| Command | Purpose |
|---|---|
| `composer test` | Run Pest |
| `vendor/bin/pest tests/Feature/WebApi/ClientTest.php` | Run one test file |
| `vendor/bin/pest --filter 'thread'` | Filter tests by name |
| `composer lint` | Fix formatting with Pint; writes files |
| `composer lint:test` | Report formatting violations without writing |
| `composer validate --strict` | Validate package metadata |

Use Pest; `vendor/bin/phpunit` cannot run this suite. `phpunit.xml.dist` caps memory at 512M so a
runaway test fails instead of exhausting the machine.

## Style

- Laravel Pint, `laravel` preset.
- Every `src/` file declares `declare(strict_types=1)`.
- Exception messages say what to check, and never contain a token.

## Tests

Pest 5 with Orchestra Testbench 11. `tests/Pest.php` attaches `TestCase` to `tests/Feature/` and
defines shared helpers (`chatDriver()`, `fakeChatApi()`, `sentChatPayloads()`, …). `tests/Unit/`
runs without booting Laravel. Prefer `Http::fake()` with the `nas.test:5001/*` pattern.

For `converse:setup` tests, list `Prompt::fake()` keys in prompt order: Converse's app URL prompt
comes first, then the NAS address, then the token.

## CI

[tests.yml](.github/workflows/tests.yml) runs the suite on PHP 8.4 and 8.5 with lowest and
highest dependencies, then validates the package, checks PHP syntax and runs `composer lint:test`.

## Commits, changelog and releases

Use Conventional Commits. Add consumer-visible changes to `[Unreleased]` in `CHANGELOG.md`.

This is a private, in-house `0.x` package: minor bumps may break, patches carry fixes and
compatible additions. Before tagging, run the checks, review the archive
(`git archive --format=tar HEAD | tar -t | sort`), move unreleased entries under the version
and date, and update the links at the bottom of `CHANGELOG.md`.
