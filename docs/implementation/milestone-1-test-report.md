# Milestone 1: Test Report

Run 2026-12-22 on Laravel 13.48.0, PHP 8.3.6 and PostgreSQL 16.16, in a local development container.

## Result

`php artisan test`: **53 tests, 53 passed, 223 assertions**, about 4 seconds. The result was the same on
repeated runs against an existing test database.

| Required test | Covered in | Result |
|---|---|---|
| 1. Tenant creation | `SchemaTest` | Pass |
| 2. Branch ownership | `SchemaTest` | Pass |
| 3. Duplicate branch code | `SchemaTest` | Pass |
| 4. Tenant settings | `SchemaTest` | Pass |
| 5. Composite foreign key | `SchemaTest` (see below) | Pass |
| 6. RLS isolation, both tenants | `RowLevelSecurityTest` | Pass |
| 7. Missing tenant context | `RowLevelSecurityTest` | Pass |
| 8. Context cleanup | `TenantContextLifecycleTest`, `ResolveTenantMiddlewareTest` | Pass |
| 9. Transaction rollback | `TenantContextLifecycleTest`, `ResolveTenantMiddlewareTest` | Pass |
| 10. Middleware rejections | `ResolveTenantMiddlewareTest` | Pass |

No Milestone 1 table references a branch, so test 5 creates a temporary table with the composite key and
drops it afterwards. "Unauthorized tenant selection" uses a stand-in user, because there is no login yet.

## Row-level security evidence

- The tests connect as `charity_app`. One test confirms that this role is not a superuser, has no
  `BYPASSRLS`, belongs to no other role and owns no tables.
- `RowLevelSecurityTest` uses plain queries, so only PostgreSQL can be doing the isolating.
- The runtime role was refused when it tried to change tenants, truncate a table, disable row-level
  security, drop a policy, create a table or become the owner.
- Cleanup was checked on a single physical connection, as a connection pool would reuse it.

To check that the tests detect failures, each protection was broken in turn and then restored:

| Protection broken | Tests that then failed |
|---|---|
| Read policy allows every row | 26 |
| Write policy allows every row | 2 |
| `tenants` policy allows every row | 3 |
| Tenant setting kept for the session, not the transaction | 20 |
| Failed requests are committed | 3 |
| Composite unique key removed | 1 |
| Model scope open without a tenant | 1 |
| No check that the user belongs to the tenant | 1 |
| Middleware runs after route-model binding | 1 |

## Other checks

- The database setup script ran twice without errors.
- Migrate, roll back and migrate again succeeded as the owner; migrating as the runtime role is refused.
- The sample seeder ran twice without errors.
- `/up` returned 200 from a running server.
- Laravel Pint reported no style problems, and Composer reported no known vulnerabilities.

## Failure found and fixed

The first full run passed, but the second failed in every test. `migrate:fresh` drops tables but not
functions, so creating `resolve_tenant_by_slug` again raised an error. The migration now uses
`CREATE OR REPLACE FUNCTION`.

## Not tested

- PostgreSQL versions other than 16.16, and a real connection pooler such as PgBouncer.
- A separate queue worker process. Jobs were tested with the synchronous driver.
- Concurrent requests and performance under load.
- Real subdomains with DNS and TLS.

## Outstanding risks

See "Known limitations" in [milestone-1-security.md](milestone-1-security.md). The main one is that there
is no authentication until Milestone 2, so tenant routes must not be exposed publicly before then.
