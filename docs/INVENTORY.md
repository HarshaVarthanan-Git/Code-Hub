# Source and history inventory

Baseline: `d8561c30f9bdd2574f80c0f09e0541bc2bdcf023`.

All 16 tracked files were inventoried; all text blobs across 1 reachable commits were scanned for credential-shaped literals. Application source was additionally inspected for routes, database access, authentication, output rendering, imports, and external services. This is a static review plus the tests documented in AUDIT.md, not a penetration test or proof that no secrets exist. Binary documents were classified without reproducing their contents; deleted/unreachable remote objects and external branches not fetched are outside scope.

| Original tracked path | Bytes in proposed tree | Classification |
| --- | ---: | --- |
| `add_problem.php` | 21449 | source/configuration |
| `admin_dashboard.php` | 42219 | source/configuration |
| `config.php` | 219 | source/configuration |
| `create_test.php` | 21140 | source/configuration |
| `delete_problem.php` | 1815 | source/configuration |
| `edit_problem.php` | 26663 | source/configuration |
| `edit_test.php` | 23095 | source/configuration |
| `index.php` | 26438 | source/configuration |
| `logout.php` | 272 | source/configuration |
| `manage_users.php` | 32829 | source/configuration |
| `problem.php` | 29233 | source/configuration |
| `student_dashboard.php` | 29437 | source/configuration |
| `test.php` | 86943 | source/configuration |
| `test_problems.php` | 48093 | source/configuration |
| `test_results.php` | 44947 | source/configuration |
| `view_results.php` | 26144 | source/configuration |

## Metadata-only findings

- `test.php`:61: credential-shaped literal in reachable commit `d8561c30f9bd`. Values withheld.
