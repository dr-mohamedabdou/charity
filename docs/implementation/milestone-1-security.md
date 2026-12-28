# Milestone 1: Tenant Isolation and Security

## Layers

1. **Resolution.** The subdomain selects a tenant; client-supplied tenant IDs are never read.
2. **Application.** `TenantScope` filters queries, and `BelongsToTenant` stamps and checks `tenant_id` on save.
3. **Row-level security.** PostgreSQL filters every row, including for raw queries and models without the scope.
4. **Composite foreign keys.** A row cannot reference another tenant's record.

## Tenant resolution

`TenantResolver` accepts only hosts of the exact form `{slug}.{TENANT_BASE_DOMAIN}`.

| Outcome | Result |
|---|---|
| No tenant in the host, or unknown slug | `TenantNotResolved`, 404 |
| Inactive or suspended tenant | `TenantInactive`, 403 |
| Signed-in user of another tenant, or of none | `TenantAccessDenied`, 403 |
| Active tenant | Request continues |

At this point there is no tenant context, so row-level security hides `tenants`. The lookup goes
through `resolve_tenant_by_slug(text)`, which runs with its owner's rights. It returns only the ID and
status for one exact slug, so it cannot list tenants. Only the runtime role may execute it, and its
`search_path` is fixed.

**The subdomain is not proof of identity.** Anyone can send any `Host` header, so it only says which
charity a request is *for*. Access depends on authentication: see [iam-architecture.md](../iam-architecture.md).

## Context lifecycle

`TenantDatabaseContext::run()` is the only way in:

1. Begin a transaction.
2. `set_config('app.current_tenant_id', …, true)`, which is local to that transaction.
3. Load the tenant under row-level security and check that it is active.
4. Set `TenantContext` and run the work.
5. Clear `TenantContext`, then commit or roll back. PostgreSQL drops the setting.

It refuses to switch tenant midway, to start inside a transaction opened elsewhere, and to commit if
the work left a transaction open. `TenantContext` is container-scoped, never static.

For HTTP, the whole request is one transaction. It is rolled back if an exception occurred, even one
Laravel turned into a response (including validation errors and `abort()`), or if the status is 5xx. A
4xx response that a controller returns normally is committed.

## Row-level security

| Table | RLS | Runtime role may |
|---|---|---|
| `tenants` | Enabled | Read the current tenant's row only |
| `branches` | Enabled and forced | Read and write the current tenant's rows |
| `tenant_settings` | Enabled and forced | Read and write the current tenant's rows |

Without a context, reads return nothing and inserts fail. A malformed tenant ID raises an error.
`tenants` is not forced because the lookup function runs as the table owner; the runtime role is not
the owner, so the policy still binds it.

## Database roles

| Role | Used for | Superuser | `BYPASSRLS` | Owns tables |
|---|---|---|---|---|
| `charity_owner` | Migrations, creating and changing tenants | No | No | Yes |
| `charity_app` | Requests and jobs | No | No | No |
| `charity_auth` | [Signing people in](../iam-architecture.md#how-postgresql-knows-who-is-signed-in), and nothing else | No | No | No |
| `charity_scanner` | Saving [results of virus scans](../documents.md), and nothing else | No | No | No |

The runtime role has no `TRUNCATE`, which would ignore row-level security.

## Rules for later milestones

**A new tenant-owned table** needs all of these:

- `tenant_id uuid NOT NULL` referencing `tenants`, and `UNIQUE (tenant_id, id)` if anything will reference it.
- Composite foreign keys to other tenant-owned tables: `(tenant_id, branch_id)` → `branches (tenant_id, id)`.
- RLS enabled and forced, a policy, and grants, as in the `enable_tenant_isolation` migration. Without a
  grant, the runtime role cannot use the table at all.
- The `BelongsToTenant` trait on its model.
- Its name added to the list in `RowLevelSecurityTest`, which fails for any table that is missing.

A composite key with a null `branch_id` is not checked (`MATCH SIMPLE`). That is intended for
organization-wide records; make the column `NOT NULL` everywhere else.

**A tenant-facing route** needs the `tenant` middleware. It is ordered to run before authentication
and route-model binding.

**A queued job** inherits no tenant. Carry the tenant ID and return `new RunForTenant($this->tenantId)`
from `middleware()`. Avoid `SerializesModels` for tenant-owned models: they are reloaded before the
middleware runs, so they will not be found.

## Known limitations

- **Streaming responses** run after the transaction ends and see no tenant data. Load the data first, or
  open a context inside the stream.
- **One transaction per request** holds a database connection throughout. Move slow external calls to jobs.
- **After-commit callbacks** run without a tenant; use a job.
- **The runtime role can set any tenant ID.** Row-level security stops missing filters and wrong IDs, not
  an attacker who can run arbitrary SQL as the application.
- **403 for inactive tenants** reveals that the charity exists.
- **Settings** are not encrypted. Never store secrets in them.
- **Custom domains, tenant provisioning screens and platform administration** are not designed yet.
