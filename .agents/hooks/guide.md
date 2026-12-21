# Workflow guide

- Queue changes — read the push and consume sections of README.md for payload storage, acknowledgements, retries and dead letters.
- Unit tests — run `vendor/bin/testo --suite=Unit --no-coverage`. CI runs Unit and static analysis on PHP 8.3, 8.4 and 8.5.
- Static analysis — run `composer check` for PHP_CodeSniffer, Psalm and PHPStan. CI also runs PHP CS Fixer separately.
- Mutation tests — after Unit passes, use `vendor/bin/infection --threads=max --no-interaction` for a full run. CI uses PHP 8.3.
- Simulations and PHPBench — use Redis and Valkey from docker-compose.yml. See README.md and `make help`. Examples live in tests/simulation/ and fixtures in tests/stub/.
