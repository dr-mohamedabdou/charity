# Milestone 1: Inspection Report

Inspected 2026-12-22, before any code was written.

## Project state

The repository held only `docs/architecture/` (four approved documents). There was no
Laravel application, so there were no migrations, models, middleware, authentication,
tests, Docker files or Composer dependencies to review, and the `php artisan` / `composer show`
inspection commands could not be run against the project.

## Environment

| Item | Finding |
|---|---|
| PHP | 8.3.6, with `pdo_pgsql`, `mbstring`, `openssl`, `redis` |
| Composer | 2.8.12 (Composer itself warns that this release is missing security fixes) |
| Laravel | Not installed. Laravel 13 is on Packagist and requires PHP ^8.3 |
| PostgreSQL | 16.16, installed but stopped; reachable once started |
| PostgreSQL extensions | `plpgsql` only; nothing else is needed |
| UUID, JSONB, TIMESTAMPTZ, RLS | All built in and verified (`gen_random_uuid()`, `jsonb`, `timestamptz`, `row_security = on`) |
| Existing databases / roles | Only the defaults; the only role is the superuser `postgres` |

## Conflicts with the approved design

The first four were raised with the project owner and decided on 2026-12-22.

| # | Conflict | Decision |
|---|---|---|
| 1 | The prompt assumes an existing Laravel project; none exists | Create a Laravel 13 application at the repository root |
| 2 | `tenant_settings`: the specification and ERD define one JSONB row per tenant; the prompt defines key/value rows | Key/value rows. The specification and ERD are updated to match |
| 3 | Code location: the Blueprint says `app/Domain/Tenancy`; the prompt says `app/Models` and `app/Tenancy` | `app/Domain/Tenancy` |
| 4 | Tenant lookup mechanism was an open decision | Subdomain matched to `tenants.slug`, through a narrow database function |
| 5 | `tenants.locale` is in the specification but not in the prompt | Keep it. The prompt's columns are additive, so both are satisfied |

## Compatibility issues to handle

- Laravel's skeleton ships `users`, `sessions`, `cache` and `jobs` migrations. Users belong to
  Milestone 2, and the others are avoidable with file/sync drivers, so all are removed.
- Laravel turns exceptions into responses *inside* the middleware pipeline. A transaction
  middleware that only catches exceptions would commit failed requests.
- `SubstituteBindings` and authentication query the database, so they must run after tenant
  resolution.
- `FORCE ROW LEVEL SECURITY` on `tenants` would also block the trusted resolver function.
