# Code Hub

A PHP/MySQL coding-assessment application with administrator tooling, scheduled tests, problem statements, code submission, and result views. Execution adapters call Judge0 and a HackerEarth fallback; the repository is not a standalone code sandbox.

## Implemented source paths

- Administrator pages for tests, problems, test cases, and users.
- Student dashboard, timed test page, code editor, and submission history.
- Result summaries, leaderboards within test results, and CSV export logic.
- Judge0/HackerEarth adapters and a separate practice-problem execution path.
- Browser focus/fullscreen warning UI. Browser warnings are not a trusted assessment-integrity boundary.

## Architecture

```mermaid
flowchart LR
  Browser --> PHP[Root PHP handlers and HTML]
  PHP --> Config[config.php / shared PDO connection]
  Config --> DB[(MySQL)]
  PHP --> Judge[Judge0 API]
  PHP --> Fallback[HackerEarth API]
```

`config/database.php` validates database environment values, `config/pdo.php` creates PDO connections, and `lib/csrf.php` protects POST requests. PHP pages still combine SQL, views, and inline JavaScript; this review preserves their URLs and avoids adding a framework. CodeMirror, Bootstrap, fonts, and icons load from external CDNs.

### Data relationships

The following relationships are inferred from application queries. This is not an exported schema or a migration.

~~~mermaid
erDiagram
  TESTS ||--o{ PROBLEMS : contains
  PROBLEMS ||--o{ TEST_CASES : has
  PROBLEMS ||--o{ SUBMISSIONS : receives
  USERS ||--o{ SUBMISSIONS : makes
~~~

The application uses PHP form handlers rather than a public REST API. Execution requests go to the configured external provider.

## Prerequisites and setup

- PHP 8.3+ with `pdo_mysql`, `curl`, and sessions.
- MySQL 8-compatible database behavior (including window functions used by exports).
- A reviewed schema for `users`, `tests`, `problems`, `test_cases`, `submissions`, `user_tests`, `user_test_scores`, and `malpractice_logs`; optional logging also references `system_logs`.
- Your own execution-service credentials if code execution is required.

**Setup blocker:** this repository does not include its SQL schema or a first-admin bootstrap. Obtain a schema-only export and create synthetic test accounts before validating workflows. No default admin credential is supplied.

Copy `.env.example` to `.env`, replace the sample database values, and export them into the process environment. The PHP application reads `getenv()`; it does not automatically load `.env`.

```sh
cp .env.example .env
# Edit .env before continuing. Shell values containing spaces must be quoted.
set -a
. ./.env
set +a
php -S 127.0.0.1:8000 tools/dev-router.php
```

Open `http://127.0.0.1:8000`. The supplied router is for local development only and blocks configuration, account-data files, SQL, and repository metadata. Production requires a deliberate web-server document root and access rules; do not serve the entire clone unrestricted.

## Tests

Prerequisites: PHP CLI and Python 3.9+.

```sh
sh scripts/check.sh
```

This lints PHP, exercises configuration and CSRF helpers, and starts a temporary loopback server for HTTP checks. It does **not** exercise database-backed workflows. Set `PHP_BIN=/absolute/path/to/php` if PHP is not on your PATH.

## Execution configuration

`JUDGE0_API_KEY` and `HACKEREARTH_CLIENT_SECRET` are read from the environment. Blank credentials disable the corresponding adapter with a configuration error. Submitted source code and test inputs are sent to the configured third-party service. No API calls were made during this review.

A credential exists in the original Git history. Revoke it and provision a replacement before using the application. Changing source configuration does not revoke the old credential.

## Known limitations

- Several navigation links and draft/statistics endpoints reference files absent from the checkout. See the audit before demonstrating the application.
- The test-page “Run Code” preview is explicitly unimplemented; real submission adapters require external services and have not been integration-tested.
- Legacy plaintext passwords are upgraded to hashes on successful login. Existing accounts still require database validation and a separate migration for accounts that never sign in.
- Output rendering, scoring consistency, repeated-submission aggregation, database constraints, and durable enforcement of terminated tests need further work.
- The test submission handler now checks active contest membership before persistence/API execution. It is not a complete anti-cheating system.
- No database, live execution-provider, or browser end-to-end acceptance test has run.

## Review and validation

See [audit findings](docs/AUDIT.md) and the [source/history inventory](docs/INVENTORY.md) for evidence, unresolved risks, and verification boundaries. CI definitions are included, but no GitHub Actions run has occurred for this local branch. No deployment or production-readiness claim is made.

## Screenshot

![Local sign in screen](docs/screenshots/login.png)
