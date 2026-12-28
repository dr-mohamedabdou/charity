# Authorization Model

## The decision

An action is allowed only if every step passes:

| # | Check | Enforced by | Otherwise |
|---|---|---|---|
| 1 | The subdomain matches an active tenant | `tenant` middleware | 404 or 403 |
| 2 | The user is signed in and active, in this tenant | `auth` and `signed-in` middleware, row-level security | 401 |
| 3 | The record belongs to this tenant | Row-level security | 404 |
| 4 | An active role gives the user the permission | `AccessControl` | 403 |
| 5 | The user can reach the record's branch | `AccessControl` | 403 |
| 6 | Financial accounts: the user is assigned to it, or oversees accounts | `AccessControl`, through `LimitedAccess` | 403 |
| 7 | Any rule specific to the resource | Policy | 403 |

Permissions and branches are independent. A permission says *what* a user may do, and branch access says
*where*. Neither implies the other, and neither crosses the tenant boundary.

## Branch access

| `organization_wide_access` | Branch grants | The user reaches |
|---|---|---|
| true | Any | Every branch, and records without a branch |
| false | Some | Only those branches |
| false | None | **Nothing** |

Records about a family or beneficiary, such as assessments and assistance requests, follow the branch that person or family is in
**now**, not the branch where they were made. Changing something defined for the whole organization, such as
assessment criteria, classifications or approval workflows, needs organization-wide access as well as the permission.

Organization-wide access is a flag on the user that someone has to set. It is not part of any role and is
never inferred from an empty list. It gives reach, not permission.

## Using it

Protect a route:

```php
Route::get('/beneficiaries/{beneficiary}', ...)
    ->middleware(['tenant', 'auth', 'signed-in', 'can:beneficiaries.view,beneficiary']);
```

Check in code. An ability containing a dot is a permission code:

```php
Gate::authorize('beneficiaries.create');          // permission only
Gate::authorize('beneficiaries.view', $record);   // permission, tenant and branch
```

**Checking the permission alone does not check the branch.** Always pass the record when there is one, and
limit lists:

```php
$access->limitToBranches(Beneficiary::query(), $user)->get();
```

A model must implement `BranchScoped` to be passed to the gate. Anything else is refused, even for
administrators, so forgetting it fails safely. When moving a record between branches, check both.

## Nothing is cached

Permissions and branches are read from the database on every check, so a change applies to the next one.
This costs a few small queries per check. If that ever matters, any cache must be keyed by tenant and user
and cleared by the services below.

## Managing users and roles

`UserService`, `UserAccessService` and `RoleService` take the acting user as their first argument and check
their authority. Later milestones should call these, not write to the tables. There are no HTTP routes for
them yet. PostgreSQL [checks the same rules](iam-architecture.md#who-may-change-access-checked-by-postgresql) for the person who is signed in.

- **Nobody can give more than they have.** A role can be assigned, and a permission added to a role, only
  by someone who holds all the permissions involved. Branches work the same way.
- **Nobody can manage someone with more access than themselves.** Otherwise, changing an administrator's
  password would be a way to become one. Permissions from inactive roles count.
- **Nobody can change their own roles, branches or active status**, so the last administrator cannot lock
  themselves out.
- **Roles can only be changed by someone with organization-wide access**, because they affect every branch.
- **System roles cannot be changed** through the application at all.
- **A role used in an approval workflow cannot be deleted**, only deactivated. Deciding a step needs the step's role as
  well as the permission; see [assistance.md](assistance.md#approval-workflows).
- A user without any branch can be managed only by someone with organization-wide access.

### Changing access without a screen

Until there are screens, someone who may use the owner's role does it on the computer where migrations are run, never on a web server.
Nobody is signed in there, so with the application's role PostgreSQL refuses it. In `php artisan tinker`:

```php
DB::usingConnection('pgsql_owner', fn () => app(\App\Domain\Tenancy\TenantDatabaseContext::class)->run('<organization ID>', function () {
    $administrator = \App\Domain\Identity\Models\User::findOrFail('<administrator ID>');
    $user = \App\Domain\Identity\Models\User::findOrFail('<user ID>');
    app(\App\Domain\Identity\Services\UserService::class)->deactivate($administrator, $user);
}));
```

The application still checks the rights of the administrator it names, but **PostgreSQL does not check that they agreed**: it records the
change with the owner's role and without a person. So write down who asked for it.

## Known limits

- Two administrators who deactivate each other at the same moment could leave a tenant without one. An
  operator can create another.
- An inactive branch stays reachable for users who have access to it, so that its history can be read.
- The database knows [which user is signed in](iam-architecture.md#how-postgresql-knows-who-is-signed-in), but uses it only for
  [changes of access](iam-architecture.md#who-may-change-access-checked-by-postgresql). For everything else it enforces tenants and system roles, and for some payments and documents the
  rights of the person who is named; the rest is enforced by the application.
