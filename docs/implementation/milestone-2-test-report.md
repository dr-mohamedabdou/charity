# Milestone 2: Test Report

Run 2026-12-22 on Laravel 13.48.0, PHP 8.3.6 and PostgreSQL 16.16, as the restricted role `charity_app`.

| Suite | Tests | Result |
|---|---|---|
| Milestone 1, `tests/Feature/Tenancy` | 53 | All pass |
| Milestone 2, `tests/Feature/Identity` | 61 | All pass |
| Total | 114 (624 assertions) | None failed or skipped |

One Milestone 1 test changed. It compares the tables in the database with an exact list, so the six new
tables were added. It now requires row-level security on the five that hold tenant data.

## Do the tests notice failures?

Each protection was broken in turn, the related tests were run, and the code was restored:

| Protection broken | Tests that failed |
|---|---|
| IAM read policy allows every row | 4 |
| IAM write policy allows every row | 2 |
| System roles can be updated | 1 |
| System role permissions can be added | 2 |
| Application may write the permission catalogue | 1 |
| `user_roles` no longer tied to the tenant's role | 1 |
| Branch check ignores grants | 4 |
| Branch check ignores the tenant | 1 |
| Inactive users keep their access | 2 |
| Tenant mismatch ignored by the application | 1 (see below) |
| Inactive roles still give permissions | 1 |
| Granting more than you hold is allowed | 2 |
| Managing users of other branches is allowed | 1 |
| Assigning roles to yourself is allowed | 1 |
| Inactive users may sign in | 2 |
| Password change leaves sessions open | 1 |
| No sign-in limit | 1 |

The tenant mismatch was not noticed at first: PostgreSQL still blocked everything, so nothing leaked. A test
was added for the application's own check.

## Checked on a running server

With real cookies: sign-in without a CSRF token was refused (419), sign-in with one worked, and a session
cookie copied to another charity's subdomain was refused (401). The two new migrations were also applied,
rolled back and applied again, and the seeders ran twice.

## Not tested

Concurrent administration, load, a connection pooler, and PostgreSQL versions other than 16.16.
