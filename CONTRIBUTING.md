# Contributing to TPT Transport

Thanks for your interest in TPT Transport. Contributions to this project are handled through GitHub Issues.

## How to Contribute

Please open an issue on the [Issues](https://github.com/tpt-transport/tpt-transport/issues) page for:

- **Bug reports**: use the [Bug Report template](.github/ISSUE_TEMPLATE/bug_report.md). Include a clear description, steps to reproduce, expected vs actual behavior, environment details, and screenshots or logs if applicable.
- **Feature requests**: use the [Feature Request template](.github/ISSUE_TEMPLATE/feature_request.md). Include the problem, your proposed solution, alternatives you considered, and the business value and user impact.
- **Security vulnerabilities**: use the [Security Vulnerability Report template](.github/ISSUE_TEMPLATE/security_vulnerability.md), or contact security@tpt-transport.com directly.

Questions and general discussion can also be raised as issues.

## Running the tests

`make test` runs the PHPUnit suites. It needs PHP 8.4+ and Composer dependencies installed in `backend/vendor`.

The integration and GPS suites call a running API and need a PostGIS database:

1. Start a PostGIS database. Set `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASS`, `DB_NAME` and `ENCRYPTION_MASTER_KEY` (the values CI uses are in `.github/workflows/ci.yml`).
2. Migrate and seed: `php database/migrate.php` then `php database/seed.php`.
3. Start the API: `php -S localhost:8000 -t backend/ backend/index.php`. If it runs elsewhere, set `API_BASE_URL`.
4. Run one suite: `backend/vendor/bin/phpunit --configuration phpunit.xml --testsuite="GPS Tests"`.

Things that catch people out:

- The test helper clears rate-limit counters in the database the test process connects to. If the API uses a different database, its counters are not cleared and tests fail with HTTP 429. Give the API and the tests the same `DB_*` values.
- Port 8000 is often taken by the Docker stack (`make up`). Run the API on another port and set `API_BASE_URL` to match.
- On Windows, `pdo_pgsql` is commented out in the default `php.ini`. Enable it, or pass `-d extension=pdo_pgsql -d extension_dir=<php>/ext` on the command line.

## License

TPT Transport is dual-licensed under the [MIT License](LICENSE-MIT) or the [Apache License, Version 2.0](LICENSE-APACHE), at your option. Unless you explicitly state otherwise, any contribution you intentionally submit for inclusion in the project is dual-licensed under the same terms, without any additional terms or conditions.
