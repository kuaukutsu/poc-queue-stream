# Repository Guidelines

## Project Overview

- `kuaukutsu/poc-queue-stream` is a PHP 8.3+ library for publishing and consuming tasks through Redis Streams. It supports Redis and Valkey and uses `amphp/redis` and `kuaukutsu/queue-core`.
- Start with `src/Builder.php`, `src/Publisher.php`, and `src/Consumer.php` for the library entry points. Stream operations and consumer workflows live in `src/internal/`.
- Consult the push and consume sections of `README.md` when changing payload storage, acknowledgements, retries, or dead-letter handling.

## Development and Verification

- Install development dependencies with `composer install`. Run `composer check` for PHP_CodeSniffer, Psalm, and PHPStan. CI runs those checks on PHP 8.3 and 8.4.
- PHPUnit 10 is the declared test framework. `tests/simulation/` contains runnable queue examples, and `tests/stub/` contains their fixtures. Run new PHPUnit test files with `vendor/bin/phpunit <path>`.
- Queue simulations and PHPBench benchmarks use the Redis and Valkey services in `docker-compose.yml`. See `README.md` and `make help` for the available commands.

## Security & Configuration

Do not commit credentials or populated local environment files. Keep secrets in the documented local env files and provide only placeholder values in examples. Avoid weakening VPN checks or exposing credentials in image build output.

## Communication Guidelines

- write all code and code comments in English
- communicate with the user in Russian

## PHP Subagents

- Delegate PHP implementation to `php_engineer`.
- Delegate PHP code review to `php_reviewer`.
- Before delegating PHP test writing, check which test frameworks are installed in the project. If only PHPUnit is installed, use `test_phpunit_writer`. If only Testo is installed, use `test_testo_writer`. If both are installed or neither is installed, ask the user which framework to use before delegating.
