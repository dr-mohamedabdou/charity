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
| `user_passwords` | Tenant | The password hash of each user. No role but the owner can read it |
| `user_sign_ins` | Tenant | Each sign-in, with the hash of its secret and when it ends |
| `access_changes` | Tenant | A [record of every change of access](#the-record-of-changes), which can only be added to |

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
- A password change ends the user's sign-ins, except the one it was made in. Deactivation ends all of them, for good.
- A sign-in lasts 12 hours at most, besides the 120 minutes without activity after which a session ends. Nothing deletes old rows of `user_sign_ins` yet.
- An unknown email, a wrong password and an inactive user all get the same answer.
- Sign-in is limited to 5 attempts a minute per host, email and IP address, and 30 per IP address.
- Requests that change data need Laravel's CSRF token.
- If `BCRYPT_ROUNDS` is raised, an existing password is stored with the new strength only when it is changed, not at the next sign-in.
- "Remember me", password reset and email verification are not offered. Laravel's password-reset table is
  keyed by email alone, which is unsafe here; a reset flow needs a tenant-scoped table first.

## How PostgreSQL knows who is signed in

PostgreSQL uses this to check [who changes access](#who-may-change-access-checked-by-postgresql). **No approval or financial
transaction is refused because of it yet**: that follows with [P1 and P2](implementation/pre-go-live-requirements.md).

1. `POST /login` checks the password. The role `charity_auth` then opens a sign-in with a new random secret. PostgreSQL keeps
   its SHA-256 hash in `user_sign_ins`; the secret is only in the session on the server, never in the browser. So `SESSION_DRIVER` must be `file`, `redis` or
   `memcached`. Leave `SESSION_STORE` empty, or for the last two name a store of the cache of the same kind. With another, such as `database`, where `charity_app` could read
   everyone's secrets, every web request ends with an error.
2. For each request, the middleware `signed-in` sets the secret as `app.sign_in`, for that transaction only, and ends the session
   if PostgreSQL does not name the same person. **Every route with `auth` needs `signed-in` too**; `SignInTest` checks that.
3. In SQL, `current_actor()` returns the person, or null. The sign-in must be open, the person and the organization active, and
   the organization the one that is set. In a transaction that is `REPEATABLE READ` it does not see that someone signed out meanwhile, so
   whatever relies on it for a change must require `READ COMMITTED`.

| With direct SQL as `charity_app` | Result |
|---|---|
| Set `app.sign_in` to the ID of a person or a sign-in, or to a hash from a backup | Nobody |
| Read or write `user_sign_ins` or `user_passwords`, or open a sign-in | Refused |
| End a sign-in | Only one whose secret is known |

**What this does not prevent:**

- SQL that runs within the request of a signed-in person can read that person's secret and act as them.
- Whoever controls the web server has the password of `charity_auth` and can sign in as anyone.

Do not let PostgreSQL log the values of statements (`log_statement`, `log_min_duration_statement`) without setting
`log_parameter_max_length = 0`: they include secrets and password hashes.

## Who may change access, checked by PostgreSQL

These are the rules of [the application](authorization-model.md#managing-users-and-roles), checked again for each changed row.
They hold for direct SQL as `charity_app` too. Whoever is changing something is the person who is signed in, whatever name the
change gives.

| Changed | The person who is signed in needs |
|---|---|
| A new user | `users.create`, and the home branch if one is given. They may give the new user their own branches until the first password is set |
| Name, address, home branch, password | `users.update`, and access that covers all of the other person's |
| Active or not | `users.deactivate`, and the same. Not for oneself |
| Roles of a person | `roles.assign`, the same, and every permission of the role. Not for oneself |
| Branches of a person | `branches.assign`, the same, and that branch. For access to every branch, that access. Not for oneself |
| Roles and what they permit | `roles.manage`, access to every branch, and every permission of the role |
| Approval workflows, their versions and steps | `approval_workflows.manage` and access to every branch. Only they can be named as who published a version |
| Types of assistance | `assistance_types.manage` and access to every branch |
| Branch of a family or beneficiary | `families.update` or `beneficiaries.update`, in both branches |
| Who uses a financial account | `financial_accounts.manage` in the branch of the account. Only they can be named as who assigned or ended it |

Refusals end with SQLSTATE `42501`, and also if the transaction is not `READ COMMITTED`. The application checks first and gives
clear answers, so nobody should see them.

- **Passwords** are only in `user_passwords`, and `charity_app` cannot read them. It sets one with `set_password()`, which checks
  the rights above and ends the other sign-ins of that person. PostgreSQL sees that it is given a hash, not whether the password is a good one.
- **The rules bind `charity_app`, not the owner's role**, which migrations, the command for the first administrator and repairs
  use. PostgreSQL goes by the role that connected.
- **Code that changes access outside a request** has nobody who is signed in, and is refused. Do it
  [with the owner's role](authorization-model.md#changing-access-without-a-screen).
- The rules exist twice, in `AccessControl` and in SQL. `AccessProtectionTest` compares their answers. Change both.

**What this does not check:** creating families, beneficiaries, branches, settings and financial accounts; membership of a
family, and for whom a request is made. The last two follow with P1, the accounts with P2. Two administrators can still
agree to cheat, and one can create a second user and act as both.

### The record of changes

Every change in the table above is recorded in `access_changes`: when, who was signed in, the role of the database, and what was
changed. Values are recorded only for IDs, codes and settings; for names, addresses and passwords only that they changed. A change by the
owner's role is recorded without a person.

`charity_app` can neither read nor write this table, and nothing in the application shows it yet. The owner's role and
administrators of the database can still change it, so it does not prove anything against them. Read it as an administrator, or as the owner after setting the organization:

```sql
SELECT created_at, actor_user_id, database_role, changed_table, change, changed_fields, before, after
FROM access_changes WHERE tenant_id = '<organization ID>' ORDER BY id DESC LIMIT 100;
```

It starts when this version is installed. Nothing deletes from it.

### Installing the rules for access

**The version before this one cannot change users with these rules, so the application must be closed.** If
[signing in](#installing-the-sign-ins) is not installed yet, first do steps 1 and 2 there; step 3 here then installs both.

1. Close the application: `php artisan down` on every web server, and stop the queue workers and scheduled commands.
2. Make a [backup](assistance.md#milestone-5-deployment-instructions) and check it.
3. With the new code, migrate: `php artisan migrate --database=pgsql_owner --force`. It must show `DONE` for `2027_01_16_000001_record_access_changes`
   and `2027_01_16_000002_protect_access`.
   - "lock timeout": something is still connected. That migration changed nothing. Find it, stop it, and run the command again.
   - "the kept passwords … are not those of its users": nothing was changed. Do not go on; find out who changed them with other means than the application.
4. Put the new code on every web server, and run `php artisan config:cache` again if you store the configuration. Then open the application.

People stay signed in.

**Going back** opens all gaps again that these rules close, so write down when and why. **First remove the rules, then put the
old code back**; the other way round, the old code cannot change users.

1. Close the application, and make a backup.
2. In a copy of the **new** version, `php artisan migrate:status --database=pgsql_owner` must show `2027_01_16_000002_protect_access` as the last one.
3. `php artisan migrate:rollback --database=pgsql_owner --step=1 --force` must show `DONE`. It gives the passwords back to the old code. Changes
   go on being recorded. A user who never got a password cannot sign in until one is set.
4. Put the old code on every web server, and open the application.

To install the rules again, do the steps above again.

### Installing the sign-ins

It works while the application is open, except that **everyone has to sign in again** once a server runs the new code.

1. Create the role before migrating, or the migration is refused. On a new installation, `database/setup/create-databases.sql` does it. On
   an existing one, as a PostgreSQL administrator in `psql`:

   ```sql
   CREATE ROLE charity_auth LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;
   \password charity_auth
   GRANT CONNECT ON DATABASE charity TO charity_auth;
   ```

   Do not give it other rights, make it a member of another role, or let others be members of it: the migration refuses that.

2. Set `DB_AUTH_PASSWORD` in `.env` on every web server. Unlike the owner's, it belongs there. `DB_AUTH_USERNAME` is needed only if
   the role has another name, also where migrations are run. Check that `SESSION_DRIVER` there is `file`, `redis` or `memcached`, and that `SESSION_STORE` is not set.
3. Migrate: `php artisan migrate --database=pgsql_owner --force`. **This version also installs the rules above, so close the application first**, as described there. With the
   version that has only the sign-ins, old code goes on working. If it ends with "lock timeout", nothing was changed: run it again at a quieter time. It waits up to 10 seconds for each table that it needs.
4. Put the new code on every web server, and run `php artisan config:cache` again if you store the configuration.

**Going back:** first [remove the rules for access](#installing-the-rules-for-access), if they are installed. Then put the old code on every web server. That is enough: it works with the new tables, and no password is lost.

Only if the tables must go as well, and only **after** every server has the old code, because the new one cannot sign anyone in without them. Do it from a
copy of the **new** version. The old one does not have these migrations: it says "Migration not found", changes nothing and still ends without an error.

1. If `migrate:status` shows `2027_01_16_000001_record_access_changes` as the last one, undo it first with `php artisan migrate:rollback --database=pgsql_owner --step=1 --force`.
   Its records stay. After that, `php artisan migrate:status --database=pgsql_owner` must show `2027_01_13_000001_prove_who_is_signed_in`, `2027_01_14_000001_end_sign_ins_on_time` and
   `2027_01_15_000001_check_who_signs_people_in` as the last three.
2. `php artisan migrate:rollback --database=pgsql_owner --step=3 --force` must show `DONE` for all three. It waits up to 10 seconds for each table that it needs. If the last ends with "lock timeout", only the
   other two are gone: at a quieter time, run it again with `--step=1`. `--step=3` would then also undo migrations before these.

**After restoring a backup**, end the sign-ins it brings back; see [going back to a backup](assistance.md#going-back-to-a-backup).

## Row-level security and database roles

The PostgreSQL role `charity_app` is the one from Milestone 1. All tenant-owned tables have row-level
security enabled and forced, using the same transaction-local tenant setting.

| Table | The application role (`charity_app`) may |
|---|---|
| `users` | Select, insert, and update of some columns |
| `roles` | Select, insert, delete, and update of some columns |
| `role_permissions`, `user_roles`, `user_branch_access` | Select, insert, delete |
| `permissions` | Select |
| `user_passwords`, `user_sign_ins`, `access_changes` | Nothing |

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
table of Milestone 7 and is not tamper-proof. Changes of access are also in [`access_changes`](#the-record-of-changes).

## Running the tests

```bash
php artisan test tests/Feature/Identity
```

They need PostgreSQL and connect as the restricted application role and, for signing in, as `charity_auth`, so `DB_AUTH_PASSWORD` must be in `.env`. Setup is described in
[milestone-1-setup.md](implementation/milestone-1-setup.md).
