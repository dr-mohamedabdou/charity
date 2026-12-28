# Identity and Access Management

How users, roles and permissions are stored, isolated and provisioned. For the rules that decide
whether an action is allowed, see [authorization-model.md](authorization-model.md).

## Tables

| Table | Scope | Purpose |
|---|---|---|
| `users` | Tenant | Logins. Holds `is_active` and `organization_wide_access` |
| `roles` | Tenant | A tenant's own named sets of permissions |
| `permissions` | Platform | The catalogue of capabilities; read-only to the application |
| `role_permissions` | Tenant | Permissions in a role |
| `user_roles` | Tenant | Roles held by a user; a user can have several |
| `user_branch_access` | Tenant | Branches a user can reach |

Composite foreign keys such as `(tenant_id, role_id)` → `roles (tenant_id, id)` make a link between two
tenants impossible. Unique keys cover `(tenant_id, email)`, `(tenant_id, code)` on roles, and every
assignment pair.

- A role that is assigned to someone cannot be deleted, so nobody loses access as a side effect.
- `users.branch_id` is the user's home branch. It is informational and **grants no access**.

## Identity strategy

- A user belongs to exactly one tenant. **Email is unique within a tenant, not across the platform.**
  Someone who works for two charities has two separate accounts and passwords.
- Emails are stored in lowercase, enforced by a database check, so uniqueness ignores case.
- Sign-in happens on the charity's subdomain, inside its tenant context. Row-level security hides every
  other tenant's users, so their credentials and sessions do not work there.
- Users are deactivated, never deleted. The application role has no `DELETE` privilege on `users`.

## Authentication

Laravel's own session guard, with no extra package. There are no pages yet, only JSON routes:

| Route | Purpose |
|---|---|
| `POST /login` | Sign in with `email` and `password` |
| `GET /me` | The signed-in user, their permissions and branches |
| `POST /logout` | Sign out |

- Inactive users are invisible to the guard, so deactivation also ends open sessions at the next request.
- A password change ends sessions opened before it (`auth.session`).
- An unknown email, a wrong password and an inactive user all get the same answer.
- Sign-in is limited to 5 attempts a minute per host, email and IP address, and 30 per IP address.
- Requests that change data need Laravel's CSRF token.
- "Remember me", password reset and email verification are not offered. Laravel's password-reset table is
  keyed by email alone, which is unsafe here; a reset flow needs a tenant-scoped table first.

## Row-level security and database roles

The two PostgreSQL roles used here are the ones from Milestone 1. All five tenant-owned tables have row-level
security enabled and forced, using the same transaction-local tenant setting.

| Table | The application role (`charity_app`) may |
|---|---|
| `users` | Select, insert, update |
| `roles` | Select, insert, update, delete |
| `role_permissions`, `user_roles`, `user_branch_access` | Select, insert, delete |
| `permissions` | Select |

`permissions` has no row-level security because it holds no tenant data.

Restrictive policies stop the application role from creating, changing or deleting a **system role**, or
changing its permissions, whatever the application code does.

## Creating a tenant's first administrator

There is no default administrator and no default password. An operator with the owner database
credentials runs:

```bash
php artisan identity:create-administrator charity-slug "Full Name" person@example.org
```

It asks for the password, so that it does not end up in the shell history. It then creates the system role
*Organization Administrator* if needed, with every permission, and a user who holds it with
organization-wide access. The tenant must already exist, be active, and the permission catalogue must be
seeded. The same command adds another administrator if a tenant loses access to all of theirs.

Do not run it on, or put owner credentials on, production web or queue servers.

## Adding permissions in a later milestone

1. Add the code and name to `PermissionCatalogue`, as `module.action`.
2. Write the check, as described in [authorization-model.md](authorization-model.md).
3. On every deployment, after migrating, run:

   ```bash
   php artisan db:seed --class=PermissionSeeder --force
   ```

The seeder is safe in production and can be run again. It also gives new permissions to each active
tenant's Organization Administrator. Run it again after reactivating a suspended tenant. Other roles never
change on their own. Permissions removed from the catalogue are not deleted from the database.

## Development data

`php artisan db:seed` adds the catalogue, two fictional charities and the suggested roles. If
`DEV_USER_PASSWORD` is set in `.env`, it also adds one sample user per role, such as
`administrator@example.test`. It refuses to run outside the local and testing environments.

## Security log

Sign-ins, failed sign-ins, and changes to users, roles, permissions, branch access,
families, beneficiaries, assessments, classifications, eligibility, workflows and assistance are written to
`storage/logs/security-*.log`. Entries hold IDs, field names and, for sign-ins, the IP address; never names,
emails or passwords. They are written after the change is committed. This stands in for the `audit_logs`
table of Milestone 7 and is not tamper-proof.

## Running the tests

```bash
php artisan test tests/Feature/Identity
```

They need PostgreSQL and connect as the restricted application role. Setup is described in
[milestone-1-setup.md](implementation/milestone-1-setup.md).
