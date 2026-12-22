# Families and beneficiaries

Code: `app/Domain/Beneficiaries`. Membership has its own document: [family-membership-rules.md](family-membership-rules.md).

## Records

| Table | Holds | The application role may |
|---|---|---|
| `families` | A household: code, name, address, status, managing branch | Select, insert, update |
| `beneficiaries` | A person: code, name, personal details, status, managing branch | Select, insert, update |
| `family_members` | One period in which a beneficiary belonged to a family | Select, insert, limited update |
| `beneficiary_contacts` | A phone, email or other contact | Select, insert, update, delete |

- A beneficiary does not need a family, and a family does not need members.
- Personal details are only on the beneficiary, and phone numbers only in contacts.
- Codes and national IDs are unique within a tenant. Contacts may repeat, because households share phones.
- Families and beneficiaries are archived, not deleted, so there is no `deleted_at`. An archived record
  cannot be changed until it is restored, and an active membership must be ended before archiving.

## Isolation

All four tables have row-level security enabled and forced, with the same transaction-local tenant setting as
earlier milestones. Without a tenant they return nothing and accept nothing. Every link between them, and to
`branches`, is a composite foreign key on `(tenant_id, id)`, so a link to another tenant is impossible.

Migrations for new tenant tables can use `SecuresTenantTables`, which adds the policy and the grants.

## Branches and permissions

Every family and beneficiary has one managing branch. A user needs the permission **and** access to that
branch. Moving a record needs access to both branches. A family and its active members always share a branch, which
PostgreSQL enforces: see [family-membership-rules.md](family-membership-rules.md#branches).

| Permission | Allows |
|---|---|
| `families.view`, `.create`, `.update` | As named |
| `families.archive`, `beneficiaries.archive` | Archive and restore |
| `families.manage_members` | Start, end, transfer and correct memberships; change the head. Also needs `beneficiaries.view` for the person |
| `beneficiaries.view`, `.create`, `.update` | As named, without sensitive fields |
| `beneficiaries.view_sensitive` | See, set and search by the sensitive fields |
| `beneficiary_contacts.view`, `.manage` | As named |

After deploying, run `php artisan db:seed --class=PermissionSeeder --force`. This gives the new permissions to
each Organization Administrator. No other existing role changes; someone must decide that. The suggested roles
in `DevelopmentIdentitySeeder` show a possible division.

The services authorize every change themselves, so there are no separate policy classes: `Gate` already checks
permission, tenant and branch for any `BranchScoped` record.

## Sensitive fields

National ID, monthly income and health notes. They are hidden whenever a beneficiary is turned into JSON, and
shown only on a single record to users with `beneficiaries.view_sensitive`. Without it they cannot be set either.
Lists never include them.

- Search by national ID is `POST /beneficiaries/lookup`, because URLs end up in server logs.
- Entering a national ID that another branch already uses gives a "taken" error. This reveals that the number
  is registered in the charity, but not to whom.
- Database errors are logged without their values. PostgreSQL's own server log can still contain them, so
  restrict access to it.
- `notes`, address and date of birth are not in the sensitive group. Do not put health details in `notes`.

The national ID is stored as text, so leading zeros are kept. Spaces and hyphens are removed and Arabic digits
converted. `NATIONAL_ID_COUNTRY` selects the format in `config/beneficiaries.php`; `EG` is the only one now, and
an empty value accepts any. A valid format does not prove identity.

## Routes

All need a signed-in user, and return JSON.

| Route | Purpose |
|---|---|
| `GET, POST /families`, `GET, PATCH /families/{id}` | List, create, view, update |
| `POST /families/{id}/archive`, `/restore` | Archive, restore |
| `POST /families/{id}/move` | Move the family and its active members to another branch |
| `GET, POST /families/{id}/members` | Active members; add one |
| `PATCH /families/{id}/members/{membership}` | Correct the relationship or notes |
| `PUT /families/{id}/head` | Change or remove the head |
| `GET /families/{id}/membership-history` | All members, past and present |
| `GET, POST /beneficiaries`, `GET, PATCH /beneficiaries/{id}` | List, create, view, update |
| `POST /beneficiaries/lookup` | Find by national ID |
| `POST /beneficiaries/{id}/archive`, `/restore` | Archive, restore |
| `POST /beneficiaries/{id}/transfer`, `/end-membership` | Move to another family; leave the family |
| `GET /beneficiaries/{id}/membership-history` | All families, past and present |
| `GET, POST /beneficiaries/{id}/contacts`, `PATCH, DELETE .../{contact}` | Contacts |

List filters: `code`, `name` (part of it), `branch_id`, `status`, `city`, `district`, `per_page` (up to 100), and for
beneficiaries `membership` (`member` or `independent`).

## Security log

Written to the existing security log after commit: `family.` and `beneficiary.` `created`, `updated`, `archived`,
`restored`; `family.moved`; `family_membership.` `started`, `ended`, `transferred`, `updated`; `family.head_changed`;
`beneficiary_contact.` `added`, `updated`, `removed`.

Entries hold the tenant, actor and record IDs. Updates list the names of changed fields, with before and after
values only for branch and status. A move also lists the IDs of the members who moved. Names, national IDs, contacts and notes are never written.

## Tests

```bash
php artisan test
```

```bash
php artisan test tests/Feature/Beneficiaries
```

They need PHP's `pgsql` extension, PostgreSQL and the test database from [milestone-1-setup.md](implementation/milestone-1-setup.md), and run
as the restricted application role. All people and numbers in them are invented.
