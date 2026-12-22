# Milestone 1: Implementation Plan

## Database

Two roles, neither superuser nor `BYPASSRLS`: `charity_owner` (migrations, owns the tables) and
`charity_app` (runtime, granted privileges only).

| Migration | Contents |
|---|---|
| `create_tenants_table` | Columns from the prompt plus `locale`; unique slug; checks on slug, status, currency |
| `create_branches_table` | FK to tenants; unique `(tenant_id, code)` and `(tenant_id, id)` |
| `create_tenant_settings_table` | FK to tenants; unique `(tenant_id, setting_key)`; JSONB value |
| `enable_tenant_isolation` | RLS policies, runtime grants, `resolve_tenant_by_slug()` |

- `branches`, `tenant_settings`: RLS enabled and forced; read and write limited to the current tenant.
- `tenants`: RLS enabled, not forced; the runtime role can only read its own current row.
- Composite foreign keys: no Milestone 1 table references a branch, so the convention is proven
  with a table that exists only in the tests.

## Application (`app/Domain/Tenancy`)

| Class | Responsibility |
|---|---|
| `Models/Tenant`, `Branch`, `TenantSetting` | Eloquent models with UUID keys |
| `Models/BelongsToTenant` | Applies the scope and stamps `tenant_id` from context |
| `TenantContext` | Current tenant; container-scoped, never static |
| `TenantResolver` | Request host to tenant ID |
| `TenantScope` | Application-level filter; matches nothing without a context |
| `TenantDatabaseContext` | One transaction carrying the tenant setting, and its cleanup |
| `Middleware/ResolveTenant` | HTTP entry point |
| `Jobs/RunForTenant` | Queue job entry point |

## Files modified after scaffolding

`config/database.php`, `config/queue.php`, `bootstrap/app.php`, `bootstrap/providers.php`,
`routes/web.php`, `.env.example`, `phpunit.xml`, and the approved specification and ERD
(settings table only).

## Tests

PHPUnit feature tests on a dedicated PostgreSQL database, connected as `charity_app`: the ten
required tests, plus job context, route-model binding, failed-request rollback and role privileges.

## Unresolved, not blocking

Custom domains, streaming responses that need tenant data, and platform administration.
