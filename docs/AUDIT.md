# Engineering audit — Code Hub

Review date: 2026-12-22. Changes are local on `portfolio/engineering-review`. No source files were deleted, no history was rewritten, and nothing was pushed or deployed. See [INVENTORY.md](INVENTORY.md) for the original tracked-file list and metadata-only history scan.

The review combines whole-tree text scanning, source inspection, and focused regression tests. It does not establish that every business workflow works, that all security issues have been found, or that the application is production-ready. No real user data or live third-party credentials were used in tests.

## Proposed changes

- Replace duplicated connection blocks with a shared UTF-8 PDO connection. `problem.php` now receives the PDO handle it already expects; the old `config.php` only created MySQLi.
- Move execution credentials to environment variables, refuse unconfigured API calls, and make Judge0 base64 request/response encoding explicit.
- Remove password/account logging, rotate the session after login, and correct redirects to the existing `index.php` login route.
- Add CSRF tokens to POST forms and the existing form-urlencoded fetch requests.
- Require an active contest and matching problem before creating a submission or calling an execution API; reject submissions after the session warning threshold.
- Avoid rollback calls when validation failed before a transaction began.
- Replace the simulated “code executed successfully” toast with a truthful unimplemented-preview message.
- Add a local router that denies repository/configuration files, environment templates, focused tests, and CI.

## Open findings

| Priority | Evidence | Remaining work |
| --- | --- | --- |
| Critical | Credential-shaped API literal in original `test.php`; see inventory for historical location | **Revoke and replace the exposed API credential.** Source replacement does not revoke it or remove history. No request was made using it. |
| Blocker | No database schema, migrations, first-admin bootstrap, or test database; owner confirmed none is available | Design and validate a proposed schema separately before claiming the application runs end to end. |
| High | `index.php` supports plaintext passwords for legacy rows | Migrate legacy accounts to password hashes and remove fallback after verifying the database. Password logging has been removed from source, but old server logs need owner review. |
| High | `problem.php` interpolates execution output into HTML; other badge/template helpers mix stored values into markup | Escape output or use text nodes; test malicious stored and provider-supplied text. |
| High | `test_problems.php` deletes related rows before verifying problem/test membership | Validate scope first and use an atomic transaction with constraints. |
| High | `test.php`, `test_results.php`, `view_results.php` use different score/aggregation logic | Define one scoring contract; test multiple attempts, zero cases, partial failures, and weighted cases. Do not treat current scores as authoritative. |
| High | Session warning counts and browser anti-malpractice UI | Persist test termination/eligibility on the server. A fresh session can reset browser/session-only controls. |
| Medium | Missing routes: `forgot_password.php`, `view_problem.php`, `problems.php`, `profile.php`, `submissions.php`, `all_submissions.php`, `backup_database.php`, `leaderboard.php`, `problem_submissions.php`, `system_logs.php`, `export_results.php`, `user_submissions.php`, `export_test.php` | Implement or replace links only after agreeing supported workflows. Draft/statistics fetches also target missing endpoints. |
| Medium | `test.php` preview is unimplemented; API adapters assume response formats | Contract-test the providers with mocks, then use an owner's test account to verify live integration and timeouts. No live provider verification occurred. |
| Medium | Browser-loaded Bootstrap, CodeMirror, fonts, icons; no package lock/SRI for these resources | Verify actual CDN asset availability and bundle or integrity-pin assets when a frontend dependency strategy is chosen. No npm/Composer library dependency audit applies to this tree. |
| Medium | Schema alterations during requests, permissive session defaults, GET logout, localStorage draft code | Introduce migrations, production cookie/rate-limit settings, and a policy for draft cleanup on shared browsers. |

## Verification actually run

- PHP 8.6.1: syntax checks passed for all proposed PHP files.
- 19 configuration and CSRF helper checks passed.
- Four HTTP tests passed: unauthenticated admin redirect, missing-CSRF rejection, generic DB configuration failure, and repository-file blocking.
- Metadata-only history scan identified the credential; the proposed working-tree source no longer contains that matched value.
- No SQL integration, scoring correctness, external execution, assessment-integrity, or full browser test has run.
- CI targets PHP 8.3/8.4; no remote CI run has occurred.
