# Assistance and approvals

Code: `app/Domain/Assistance` and `app/Domain/Approvals`. Five things are kept apart:

| Step | Says | Recorded in |
|---|---|---|
| Eligibility | They qualify for a type of support | `eligibility_history` ([Milestone 4](social-assessments.md#eligibility)) |
| Request | This is what is asked for | `assistance_requests`, its revisions and items |
| Approval | This much may be given | `approval_requests`, `approval_actions`, `assistance_approved_items` |
| Allocation | This much is set aside, a plan | `assistance_allocations` |
| Distribution | This was handed over | `assistance_distributions` and their items |

For every item: **delivered ≤ allocated ≤ approved ≤ requested**.

## Requests

```
draft ──► in_review ──► approved ──► completed   everything approved was delivered
  │         │  ▲  │         └──────► closed      the rest was cancelled, with a reason
  │         ▼  │  └──► rejected
  │       returned
  └─────────┴──► withdrawn                       also from in_review
```

- A request is about exactly one family or one beneficiary, including a beneficiary who belongs to a family, and one
  active type of support that suits them.
- A subject has at most one undecided request (`draft`, `in_review` or `returned`) for each type. Once it is approved,
  another can be made. A request also lists the IDs of other open requests of the same type in the same family.
- Items are `money`, in the organization's currency, or `in_kind`, with a description and unit. There is no catalogue.
  `estimated_unit_value` is the value of **one unit**, not of the whole line.
- The organization's currency cannot change once money has been requested, even in a draft.
- Submitting fixes what was asked as a **revision** and gives the request its number. If it is returned, a copy can be
  edited and submitted again; the earlier revision stays as it was.
- An archived family or beneficiary can only have requests rejected, withdrawn or closed, allocations released and
  deliveries reversed. To record a delivery again after reversing it by mistake, restore the family or beneficiary first.
- Deactivating a type stops new requests and submissions. Requests under review or approved continue.

**Eligibility** must be current when the request is submitted and again at the final approval. After that, expiry
changes nothing, but a decision of `ineligible` or `suspended` stops further allocation and delivery. Each type of
support has two settings: `requires_eligibility` (on by default) and `requires_assessment` (off by default), which
also asks that the decision be linked to a completed assessment.

## Approval workflows

- A workflow is for one type of support, or is the organization's default. A type's own active workflow is used even
  if nothing has been published for it yet; there is no falling back to the default.
- Its steps are followed in order. Each names a role, and one person with that role decides. For two approvals, add
  two steps.
- Changes go into a draft version. Publishing makes the version permanent, and new submissions use it. Requests
  already under review keep the version they started with.
- Without a published workflow nothing can be submitted. **Nothing is ever approved automatically.**

To decide a step, someone needs the step's role (active), `assistance_requests.approve` and access to the subject's
branch. Nobody can decide on a request that they started, edited or submitted, in any round, or decide two steps of the
same round. An edit counts for good, whatever was changed. Edits and decisions from before this rule was installed
are [an exception](#requests-from-before-the-sixth-migration). An approver can lower
quantities, even to zero, but not raise them. Rejecting and returning need a comment. A returned request starts again
at the first step.

A role used in a workflow cannot be deleted. If the only people with a step's role leave, or the role is deactivated,
requests waiting there stay until someone gets the role, or are withdrawn and made again.

## Allocation and delivery

- An item can be allocated in parts, and an allocation delivered in parts. The planned date belongs to the allocation.
- A delivery is of money or in kind, never both. Money: `cash`, `bank_transfer`, `e_wallet`, `cheque`, `voucher`, `other`.
  In kind: `voucher`, `collection`, `home_delivery`, `other`.
- Whoever gave the final approval cannot record the delivery. Someone who decided an earlier step can.
- A delivery is recorded only once it has happened: not in the future, and not before the day it was allocated. It names a
  beneficiary on record (the person concerned or a current member of the family) or someone else and their
  relationship, and how receipt was acknowledged. Never enter national IDs here.
- Releasing an allocation gives back what has not been delivered. Closing a request releases everything that is left.
  Every release and closing is kept as its own record, with its reason.
- A wrong delivery is **reversed** once, with a reason, and stays visible. The request opens again. Where its
  approval is in doubt, someone has to close it [after every reversal](#after-every-reversal).
- A cheque needs its number, in `payment_reference`.
- Allocations and deliveries carry a `client_reference`, a UUID chosen by the client, so that a repeated submission is
  refused instead of saved twice.

A funding note is only a note. Once the organization has set finance up, more applies: see [Finance](#finance).

## Branches

Access follows the subject's **present** branch, as for [assessments](social-assessments.md#branches). `branch_id` on a
submitted request, an allocation or a delivery is the branch where it was made, set by PostgreSQL. If a family moves,
its new branch continues the work.

## Permissions

| Permission | Allows |
|---|---|
| `approval_workflows.manage` | Define and publish workflows; also needs organization-wide access |
| `assistance_requests.view` | See requests, items, quantities, status and who decided |
| `assistance_requests.view_sensitive` | See reasons, notes, comments and funding notes |
| `assistance_requests.create` | Start and edit requests |
| `assistance_requests.submit` | Submit, submit again and withdraw |
| `assistance_requests.approve` | Decide steps that belong to one's roles |
| `assistance_allocations.manage` | Allocate, release, and close a request |
| `assistance_distributions.view` | See deliveries and recipients |
| `assistance_distributions.record` | Record deliveries |
| `assistance_distributions.reverse` | Reverse deliveries |

- Item descriptions are visible with `view`, so sensitive circumstances belong in the reason, not in an item.
- Approvers usually need `view_sensitive` too. People who start requests usually need `eligibility.view`, which also
  shows the list of types of support.
- The reserved codes `assistance.view` and `assistance.approve` were never used and have been retired. Databases that
  were already seeded keep them, without effect.

## Milestone 5 Deployment Instructions

Run the commands for the database where the owner role's credentials are configured, not on a production web or queue
server.

Before real organizations use the application, the [requirements for go-live](implementation/pre-go-live-requirements.md)
must also be met.

Closing the application [closes it for every organization](#closing-the-application-closes-it-for-every-organization), so agree
on the time with all of them first.

The sixth migration and its code must start together: edits by old code are not recorded, so those editors could approve,
and new code fails without the migration. So the application stays closed from step 1 to step 6. **With several servers,
finish each step on all of them before starting the next**, and let no server start or return to use meanwhile with old code
or with an application that is open.

By default, `php artisan down` closes only the directory in which it runs: it writes files to that directory's `storage`. A new
release directory with its own `storage` is therefore **open** until it is closed itself.

If several release directories or servers **share one `storage`**, they are also closed and opened together: one
`php artisan down` closes all of them, and one `php artisan up` opens all of them, **also the old directories**. Still follow
every step. Before opening, step 6 has one more check for this.

To check that an application is closed, open `/me` at an organization's address on each web server itself, not only through
the load balancer. It must answer 503. Do not use `/up`: that only shows that the server runs, and stays 200.

**1. Close the running application on every web and queue server**, in the directory that is in use:

```bash
php artisan down
```

Check that every web server answers 503. Wait until running requests have ended, and stop the queue workers.

**2. Install the new code, still closed, and then migrate.**

1. Install the new code on every server.
   - *In the same directory:* the application stays closed, as long as the installation keeps the files in `storage/framework`.
   - *In a new directory:* do not send it any traffic yet. Close it first, by running `php artisan down` **in the new
     directory** on every server. It must say "Application is now in maintenance mode" or, if it was closed already,
     "Maintenance mode options updated".
2. Only now switch every web server to the new directory, if there is one, and restart PHP everywhere so that no old code is
   left. Do not open the old directory again, and do not start its queue workers.
3. Check again that every web server answers 503. If one does not, take it out of use and close it before going on.
4. Unless the database is still empty, back it up now, while nobody can change anything. Do this as a PostgreSQL
   administrator whom row-level security does not bind, such as a superuser, in a directory that only administrators can read:

   ```bash
   (umask 077; pg_dump --format=custom --file=before-update.dump <database>)
   ```

   The owner role cannot do this: row-level security also binds it, so `pg_dump` ends with an error. Do not follow its hint to
   turn that off with `NO FORCE ROW LEVEL SECURITY`; tenant isolation depends on it.

   Then check that the backup can be used, by restoring it into a separate database on the same server or on another one
   that has the roles `charity_owner`, `charity_app`, `charity_auth` and `charity_scanner`. Both commands must end without an error:

   ```bash
   createdb backup_check
   pg_restore --exit-on-error --dbname=backup_check before-update.dump
   ```

   This shows only that the file can be read completely. It does not make `backup_check` a database that the application
   can use: for that, see [Going back to a backup](#going-back-to-a-backup). Practise that whole section once before the
   first real use, also to learn how long it takes.

   Delete that database afterwards (`dropdb backup_check`). **Do not go on without a backup that was restored successfully.**
   It holds the personal data of all organizations, so keep it as protected as the database itself, away from this
   server, and only as long as it is needed.
5. Once, from the new code, and only when no server runs old code any more, migrate as the owner role:

   ```bash
   php artisan migrate --database=pgsql_owner --force
   ```

   Later migrations need the roles `charity_scanner` and `charity_auth`; create [the first](documents.md#installing-this-version) and [the second](iam-architecture.md#installing-the-sign-ins) before. If this fails, leave the application closed. Correct the cause and run it again.

This runs those of the six migrations `2026_12_26_000001` to `2026_12_26_000006` that have not run yet, and any later ones. Existing types
of support start with `requires_eligibility` on. The fifth refuses to run if there are already assistance requests, so
on a new installation run all six together. Where the first five are in use, only the sixth of them runs, and it keeps all data.

**Do not go back to older code after this**, such as the previous release directory, not even without rolling back. It
runs without an error, but does not record who edits, so those editors could approve. If it did run, close the application, install the new code and treat the
[requests](#requests-from-before-the-sixth-migration) edited meanwhile as those from before.

Once there is any request, the sixth refuses to be rolled back, because that would delete the record of who edited it.
**That does not protect finance:** its migrations came later, so a rollback undoes them first. If no organization is set up yet, it can
delete accounts, categories and drafts that were already prepared before it stops at the sixth. So do not roll back once there are
requests or accounts. Correct mistakes with a new migration instead. On a database
without requests, close the application before rolling back: each migration is rolled back on its own, so a request
started in between is kept, but [stops the rollback halfway](#if-a-rollback-stopped-halfway). A rollback gives up after a few
seconds if the application is still in use, and refuses to run at an isolation level other than PostgreSQL's default,
`read committed`.

**3. Where the first five were already in use, deal with the
[requests from before](#requests-from-before-the-sixth-migration)** while the application is still closed to everyone else.

**4. Seed the permissions.** Only Organization Administrators receive them.

```bash
php artisan db:seed --class=PermissionSeeder --force
```

**5. Assign the [new permissions](#permissions) to existing roles**, as for
[Milestone 4](social-assessments.md#milestone-4-deployment-instructions). There is still no screen for this.

**6. Open the application**, but only when `php artisan migrate:status --database=pgsql_owner` shows all six as `Ran` and step 3
is finished. Where the `storage` is shared, first check again on every web and queue server that the web server, PHP and the
queue workers use only the directory with the new code, because the old directories open as well. Stop whatever still uses an
old one. This also applies to servers that are switched off or out of use at the moment.

In the directory with the new code, on every web and queue server, and then start the queue workers there:

```bash
php artisan up
```

**7. Publish a workflow for each organization** that has none. Until then nothing can be submitted. Its approvers must be
different people from those who write, edit or submit requests, and the last one different from those who record
deliveries.

**8. Verify.**

- [ ] `php artisan migrate:status --database=pgsql_owner` shows all six as `Ran`.
- [ ] The query below returns 16 rows, all `t`.
- [ ] A user without the new permissions gets 403 from `GET /assistance-requests`; a user of another organization gets
  404 for a request's address.
- [ ] A user limited to one branch sees only that branch's requests.
- [ ] A test request can be submitted, but not approved by the person who wrote it or the one who submitted it.

```sql
SELECT relname, relrowsecurity AND relforcerowsecurity AS isolated FROM pg_class
WHERE relkind = 'r' AND (relname LIKE 'approval\_%' OR relname LIKE 'assistance\_%') AND relname <> 'assistance_types';
```

### Closing the application closes it for every organization

`php artisan down` knows nothing of organizations. All organizations served by the same installation, on all its servers, are
closed and opened together. **There is no way to close the application for one organization only.** Making an organization
inactive is no substitute: then nobody can sign in to it, so nobody can reverse a delivery or close a request there either.

While it is closed, in every organization:

- Everyone without the secret gets 503, also people who are already signed in. They cannot look anything up, approve, or
  record what they hand over. What they send is refused and not kept, so they have to enter it again later.
- The secret works at every organization's address. Whoever has it can do everything there that their own account may do,
  also deliver. So give it only to the people who are needed.
- The database stays open to whoever connects to it directly, and to `php artisan` commands.

**Reversing a delivery without closing the application** is the usual way. Agree beforehand who reverses and who closes the
request, and ask the others in that organization who may allocate or deliver to wait until they hear from you. This is only
an agreement: nothing enforces it, so the check in step 4 of [After every reversal](#after-every-reversal) is always needed.

**Reversing with the application closed** rules out a delivery by anyone without the secret. Do it only if the risk justifies
stopping every organization:

1. Collect the reversals that are due, also those of other organizations, and tell **all** organizations when the application
   will be closed and for how long. They should record urgent deliveries before then.
2. Close it with a new secret, as in step 5 of the [requests from before](#requests-from-before-the-sixth-migration), on every
   web server. Check that `/me` answers 503 on each, and wait until running requests have ended.
3. Give the secret only to those who reverse and close, and do steps 1 to 4 of [After every reversal](#after-every-reversal)
   for each reversal, one after another. Step 5 there can wait until the application is open.
4. Before opening, check once more that every request concerned is `closed` and has no new delivery. One that is still
   `approved` can be delivered as soon as the application opens.
5. Run `php artisan up` on every web server. This opens the application for every organization. Tell them, and check that
   `/me` no longer answers 503.

If a request cannot be closed, decide whether to keep all organizations waiting. If the application is opened meanwhile, that
request can be delivered: tell its organization first.

### Requests from before the sixth migration

Who started and who submitted a request was always recorded, so the rule covers them from the start. Two things from
before are not covered:

- **Edits.** Who only edited a request was not recorded in the database, so they can still decide on it.
- **Decisions.** What an author already decided still counts: others can finish a round under review, and an approved
  request can be delivered.

Deal with them after migrating and before opening the application, so that nobody finishes such a round meanwhile.

**1. Find out how far back the security log goes.** It is `storage/logs/security-*.log` on each web server, also of
servers and release directories no longer in use. Each day is deleted after 90 days, so keep a copy. Note the first day from
which it is complete on all of them, such as `2026-10-01 00:00 UTC`. If any part is missing, note a day after the gap; if
nothing can be relied on, note `infinity`.

**2. List the requests of each organization**, also of those that are not active, as the owner role:

```sql
BEGIN;
SELECT set_config('app.current_tenant_id', '<organization ID>', true);

SELECT r.id, r.request_number, r.status, r.created_at, r.created_at < '<first day of the log>'::timestamptz AS edits_unknown, EXISTS (
    SELECT 1 FROM approval_requests a JOIN approval_actions d ON d.approval_request_id = a.id
    WHERE a.assistance_request_id = r.id AND a.status IN ('in_progress', 'approved') AND (d.actor_user_id = r.created_by_user_id
        OR EXISTS (SELECT 1 FROM assistance_request_revisions v
            WHERE v.assistance_request_id = r.id AND v.submitted_by_user_id = d.actor_user_id)
        OR EXISTS (SELECT 1 FROM assistance_request_editors e
            WHERE e.assistance_request_id = r.id AND e.user_id = d.actor_user_id))
) AS decided_by_author
FROM assistance_requests r WHERE r.status NOT IN ('rejected', 'withdrawn') ORDER BY r.created_at;

ROLLBACK;
```

`edits_unknown` means that the log cannot show everyone who edited the request. For those, `decided_by_author` proves
something only if it is true.

**3. Record the editors.** The log has an `assistance_request.updated` line for each edit, with the organization as
`tenant_id`, the request as `entity_id` and the editor as `actor_id`. For each such line about a request in the list, also
where `edits_unknown` is true, as the owner role:

```sql
BEGIN;
SELECT set_config('app.current_tenant_id', '<organization ID>', true);

INSERT INTO assistance_request_editors (tenant_id, assistance_request_id, user_id)
VALUES ('<organization ID>', '<entity_id>', '<actor_id>') ON CONFLICT DO NOTHING;

COMMIT;
```

**4. List the requests again**, and keep this list. `decided_by_author` now also covers these editors.

**5. Let a few trusted people in** while the application stays closed to everyone else. Choose a long random secret, such as
the output of `openssl rand -hex 32`, and in the directory with the new code on every web server:

```bash
php artisan down --secret='<secret>'
```

Whoever opens `/<secret>` at their organization's address can then use the application as usual, in that browser and with
their own account and permissions. Treat the secret like a password. Opening the application ends it.

**6. Deal with each request.** One row applies to each:

| Status | `edits_unknown` | `decided_by_author` | What to do |
|---|---|---|---|
| `draft`, `in_review`, `returned` | true | either | Withdraw it; others write it again. Do not return it: an editor nobody knows of could still approve |
| `draft`, `in_review`, `returned` | false | true | Withdraw it, or have the approver of the present step return it |
| `approved` | one or both true | | The organization decides. To stop what has not been delivered, close the request |
| `completed`, `closed` | one or both true | | The organization decides about what was delivered. [After every reversal](#after-every-reversal), decide again and close the request again |
| Any | false | false | Nothing |

An approval counts as unproven where `edits_unknown` is true, even if `decided_by_author` is false. Tell the organization
which of its `approved`, `completed` and `closed` requests are concerned: the application does not mark them, and does not
stop a delivery. Whatever is still needed is written as a new request.

**The application does not know that a new request replaces an old one**, so an author of the old one could approve it. Before
the new one is submitted, record everyone who started, edited or submitted the old one as an editor of the new one, with the
SQL of step 3 and the ID of the new request. The query in step 6.2 of [going back to a backup](#going-back-to-a-backup) names
those whom the database knows. Where `edits_unknown` is true, the log may miss some too: ask the organization who else worked on
the old one.

#### After every reversal

**The application does not enforce this.** Reversing any delivery of a `completed` or `closed` request opens it again: its
status becomes `approved`, and everything that is then not delivered, also what closing had cancelled, can be delivered on the same
doubtful approval. Nothing reminds anyone, so tell everyone who may reverse deliveries, and keep the list from step 4: this
applies to every request in it with one or both columns true, for as long as deliveries can be reversed.

Do all of this **for each reversal, every time**, even if the same request was already reviewed and closed after an
earlier one:

1. Before reversing, make sure that someone who may close requests is ready. Whoever may reverse deliveries
   (`assistance_distributions.reverse`) may not always close requests (`assistance_allocations.manage`).
2. Reverse one delivery.
3. Close the request at once, before anyone allocates or delivers.
4. Check **both**: that its status is `closed`, and that no delivery was recorded after the reversal. Until the request is
   closed, someone else can still deliver, and closing it does not undo that.
   - *Its status is still `approved`:* it is open. Close it at once.
   - *There is a new delivery:* it went out on the doubtful approval. If that was the last of what was approved, the request
     is `completed` again and cannot be closed. Find out at once whether the support was really handed over. If not, the
     delivery was recorded wrongly: reverse it, starting again at 1. If it was, leave the delivery as it is, because it shows
     what happened, and tell the organization.
5. The organization decides again about what was delivered, also after the reversal. Whatever is still needed is written as a
   new request.

Only closing the application to everyone else first rules out such a delivery, but that stops the work of **all
organizations**, and only whoever operates the servers can do it. See
[Closing the application](#closing-the-application-closes-it-for-every-organization) before choosing this.

If another delivery of the same request has to be reversed, now or later, start again at 1. That the request was closed
before does not keep it closed.

#### Permissions and inactive organizations

Withdrawing needs `assistance_requests.submit`, and closing `assistance_allocations.manage`. A request that was returned
starts again at the first step, where the rule now applies in full.

Nobody can sign in to an organization that is not active, so its requests cannot move either. Still record its editors now,
because the log will be gone later. When it is to be used again, close the application first, with a new secret
([this affects every organization](#closing-the-application-closes-it-for-every-organization)), then
activate the organization, deal with the requests in the list that you kept, and only then open the application.

### If a rollback stopped halfway

This happens only if the application was in use while a database without requests was rolled back. The rollback ends with
"The application is still in use", or with "There are already assistance requests" if someone started one meanwhile. That
request is kept. Close the application, and run `php artisan migrate --database=pgsql_owner --force`. If that succeeds,
everything is installed again.

If it says "There are already assistance requests. This migration must run before Milestone 5 is used", these requests have
to go first. For each organization, as the owner role, look at them and note what is needed to write them again. This can be
sensitive, so keep it only until then:

```sql
BEGIN;
SELECT set_config('app.current_tenant_id', '<organization ID>', true);

SELECT r.id, r.status, r.family_id, r.beneficiary_id, r.assistance_type_name, r.priority, r.created_by_user_id, r.created_at,
    v.reason, v.notes, (SELECT json_agg(i) FROM assistance_request_items i WHERE i.revision_id = v.id) AS items
FROM assistance_requests r LEFT JOIN assistance_request_revisions v ON v.assistance_request_id = r.id ORDER BY r.created_at;

ROLLBACK;
```

Go on only if all of them are drafts. Anything else is in use and must not be deleted: leave the application closed and have
a developer look at it. Then delete the drafts:

```sql
BEGIN;
SELECT set_config('app.current_tenant_id', '<organization ID>', true);

DELETE FROM assistance_request_items i USING assistance_request_revisions v, assistance_requests r
WHERE v.id = i.revision_id AND r.id = v.assistance_request_id AND r.status = 'draft';
DELETE FROM assistance_request_revisions v USING assistance_requests r WHERE r.id = v.assistance_request_id AND r.status = 'draft';
DELETE FROM assistance_requests WHERE status = 'draft';

COMMIT;
```

Now run `migrate` again to have everything installed, or continue the rollback.

### Going back to a backup

Only if data were lost or damaged. If a migration failed, that alone is no reason: it left the data as they were, so correct
the cause and run it again.

**Everything since the backup is lost, for every organization**, not only what went wrong. That includes deliveries that were
really handed over, and changes that protect people: users who were deactivated, permissions that were taken away and
passwords that were changed come back as they were. So does support that was stopped since: a request that was closed because
its approval was in doubt is `approved` again, and a decision that a family is no longer eligible is gone. The backup holds
only the database, not the `.env` file, the security logs, or the roles `charity_owner`, `charity_app`, `charity_auth` and `charity_scanner` with their
passwords. It also lacks uploaded [documents](documents.md) and their key. If there are any, each step has [additions](documents.md#after-going-back-to-a-backup); read them **before step 1**.

**A restore that ends without an error does not mean that the database is ready.** The application stays closed until step 7.

Run the commands of steps 2 to 4 as a PostgreSQL administrator, as for the backup. The example goes back to
`before-update.dump`, and the application's database is called `charity`.

**1. Close the application** on every web and queue server, as in step 1 of the
[instructions](#milestone-5-deployment-instructions), and check that each answers 503. This affects
[every organization](#closing-the-application-closes-it-for-every-organization). Note the time. Copy the security logs of all
servers: they show what happened since the backup.

**2. Restore into a new database**, never over the one in use. `pg_restore` as used here does not restore whom the database
belongs to, who may connect to it, and how it stores text. The first command shows how the original stored text:

```bash
pg_restore --create --schema-only --file=- before-update.dump | grep '^CREATE DATABASE'
```

Give `createdb` the same `ENCODING` and `LOCALE` that it shows. If you leave them out, the new database gets those of the
server, and if they differ, long names in Arabic can be refused later, although the restore ends without an error. If
`createdb` says that the locale does not exist, install it on that server first. For `UTF8` and `C.UTF-8`:

```bash
createdb --owner=charity_owner --template=template0 --encoding=UTF8 --locale=C.UTF-8 charity_restored
psql --dbname=postgres --command='REVOKE ALL ON DATABASE charity_restored FROM PUBLIC' --command='GRANT CONNECT ON DATABASE charity_restored TO charity_app, charity_auth, charity_scanner'
pg_restore --exit-on-error --dbname=charity_restored before-update.dump
vacuumdb --analyze-only charity_restored
```

Run them one at a time, and go on only if there was no error. If any fails, delete `charity_restored`, correct the cause and
start this step again. Without the owner, migrating later fails with "permission denied". Without the second command, every
role of the server may connect.

The backup does not hold the original's own settings either. If the original still exists, this shows them. A limit other than
-1, and each line with a setting, have to be set again for `charity_restored` (`-` under `role` means all roles):

```bash
psql --dbname=postgres --command="SELECT datconnlimit, setrole::regrole AS role, setconfig FROM pg_database d LEFT JOIN pg_db_role_setting s ON s.setdatabase = d.oid WHERE datname = 'charity'"
```

On another server, first create the roles there with `database/setup/create-databases.sql`, using the passwords
from the `.env` files.

**3. Check the restored database** in `psql --dbname=charity_restored`:

```sql
SELECT pg_get_userbyid(datdba) AS owner, datconnlimit, datacl, pg_encoding_to_char(encoding) AS encoding, datcollate, datctype
FROM pg_database WHERE datname = current_database();

SELECT rolname, rolsuper, rolbypassrls, rolcreatedb, rolcreaterole, rolcanlogin FROM pg_roles
WHERE rolname IN ('charity_owner', 'charity_app', 'charity_auth', 'charity_scanner') ORDER BY rolname;

SELECT relname, relrowsecurity, relforcerowsecurity FROM pg_class
WHERE relkind = 'r' AND relnamespace = 'public'::regnamespace AND NOT (relrowsecurity AND relforcerowsecurity) ORDER BY relname;

SELECT has_schema_privilege('charity_owner', 'public', 'CREATE') AS owner_can_migrate,
    has_schema_privilege('charity_app', 'public', 'CREATE') AS app_can_create_tables;

SELECT (SELECT count(*) FROM pg_policy) AS policies,
    (SELECT count(*) FROM pg_trigger WHERE NOT tgisinternal) AS triggers,
    (SELECT count(*) FROM pg_constraint WHERE contype = 'f' AND conparentid = 0) AS foreign_keys;

SELECT id, name, status FROM tenants ORDER BY name;
SELECT count(*) AS families, max(created_at) AS last_family FROM families;
```

- [ ] The owner is `charity_owner`. `datconnlimit` is -1 or the limit you set. `datacl` names only `charity_owner`,
  `charity_app`, `charity_auth` and `charity_scanner`, with only `c` for the last three. No entry begins with `=`: that would let every role connect.
- [ ] `encoding`, `datcollate` and `datctype` are those that the first command of step 2 shows. `LOCALE` stands for both of the
  last two.
- [ ] All four roles exist, and only `rolcanlogin` is true.
- [ ] Exactly three tables are listed: `migrations`, `permissions` and `tenants`. Any other has lost its tenant isolation.
- [ ] `owner_can_migrate` is true and `app_can_create_tables` is false.
- [ ] There are as many policies, triggers and foreign keys as the backup holds. These three commands count them there, in the
  same order. If one is missing, a protection is missing, although nothing else shows it.

  ```bash
  pg_restore --list before-update.dump | grep -c ' POLICY '
  pg_restore --list before-update.dump | grep -c ' TRIGGER '
  pg_restore --list before-update.dump | grep -c ' FK CONSTRAINT '
  ```

- [ ] The organizations are complete, and the number of families and the date of the last one fit the time of the backup.

Then connect as the application's own role, with its password. The first command must return 0, although there are families:
without an organization, none may be visible. The second must fail with "permission denied for schema public". Use the address
that the application uses instead of `127.0.0.1`, if it is another one. Without `--host`, many servers refuse the connection
with "Peer authentication failed", which says nothing about the database:

```bash
psql --host=127.0.0.1 --username=charity_app --dbname=charity_restored --command='SELECT count(*) FROM families'
psql --host=127.0.0.1 --username=charity_app --dbname=charity_restored --command='CREATE TABLE restore_check (id int)'
```

If anything differs, do not go on.

**End all sign-ins that the backup brings back.** Otherwise someone who signed out, or whose password was changed, since the backup could be signed in again.
Skip this if the table does not exist, because the backup is from before it:

```bash
psql --dbname=charity_restored --command='TRUNCATE user_sign_ins'
```

**4. Exchange the databases**, keeping the old one:

```bash
psql --dbname=postgres --single-transaction --command='ALTER DATABASE charity RENAME TO charity_before_restore' --command='ALTER DATABASE charity_restored RENAME TO charity' --command='REVOKE CONNECT ON DATABASE charity_before_restore FROM charity_app, charity_auth, charity_scanner'
```

If it says that the database "is being accessed by other users", something still uses it. Find out what, for example in
`pg_stat_activity`, and stop that first. Nothing was changed.

**If the restored database is on another PostgreSQL server**, do this instead of the command above. Until all of it is done,
`migrate` and the application may still work in the **old** database:

1. On the old PostgreSQL server, if it still runs, keep the application out. Use the command above without its middle part, so
   that the old database gets the same name as in the other case:

   ```bash
   psql --dbname=postgres --single-transaction --command='ALTER DATABASE charity RENAME TO charity_before_restore' --command='REVOKE CONNECT ON DATABASE charity_before_restore FROM charity_app, charity_auth, charity_scanner'
   ```

   If it says that the database "is being accessed by other users", a program is still connected and could go on writing there.
   Find and stop it, as above, and repeat the command. `REVOKE` alone does not end connections that are already open.
2. On the new one, drop or rename the empty `charity`, and rename `charity_restored` to `charity`.
3. Change `DB_HOST`, and `DB_PORT` if it differs, in the `.env` file of every web and queue server, and where migrations are
   run. In each of these directories run `php artisan config:clear`, because a stored configuration ignores the `.env` file.
   Then restart PHP. Leave the queue workers stopped until the application is opened. If you store the configuration, run
   `php artisan config:cache` again.
4. In each of these directories, check that `php artisan db:show` names the new server.

**5. Bring the database up to the code.** Use the new code, still closed, and go on with step 2.5 of the
[instructions](#milestone-5-deployment-instructions): migrate, then steps 4 and 5 there.

**Always** do steps 1 to 4 of the [requests from before](#requests-from-before-the-sixth-migration) again, also if the backup
was made after the sixth migration: what was done about them since the backup is gone. Use the same first day of the log as the
first time. When recording editors, leave out the lines from after the backup for now: those edits are gone, and their editors
are recorded in step 6, when the edits are entered again. Keep the list.

**Do not close, withdraw or return any of these requests yet.** Lost deliveries could then no longer be recorded. That follows
in step 6, before the application is opened.

Old code must not run on a migrated database. On a restored database that was not migrated it would run, but then authors can
approve their own requests as before the update, and their edits are not recorded. So rather keep the application closed until
the new code can be used.

**6. Make up for what was lost**, before anyone else can use the application. The security logs since the backup show who did
what and to which record, without reasons or quantities. The old database, `charity_before_restore`, shows the rest, as far as
it can be trusted; only an administrator can read it. Whatever has to be done in the application, do with a secret, as in step
5 of the [requests from before](#requests-from-before-the-sixth-migration). Do not copy approvals or deliveries by SQL.

Nothing in the application guides or checks this work. It was tried only with invented data, for one organization.

Do the following for each organization, **in this order**. If it uses finance, or set it up since the backup, payments,
transfers and closings are lost too: add what
[After going back to a backup](finance.md#after-going-back-to-a-backup) says to each of these steps.

*6.1 Take access away again.* In the log: `user.deactivated`, `user.updated` (its `fields` show whether the password or the
email address was changed), `user.role_revoked`, `user.branch_revoked`, `user.organization_access_revoked`, `role.updated`,
`role.permissions_changed` and `role.deleted`. **The last event about the same person and the same thing counts**: do not
deactivate someone who was activated again later (`user.reactivated`). Look up the result in the old database. What was given
since the backup (`user.created`, `user.administrator_provisioned`, `role.created`, `user.role_assigned`,
`user.branch_granted`, `user.organization_access_granted`) is gone too: give it again only if the organization confirms it.
Give a new role the same code as before; a changed workflow may need it. A person who is added again gets a new ID, so note
which one belongs to the old ID.

There is no screen for this. Someone who may use the owner's role does it where migrations are run, in the name of an
administrator of that organization, with the services in
[Managing users and roles](authorization-model.md#managing-users-and-roles). For example, in `php artisan tinker`:

```php
DB::usingConnection('pgsql_owner', fn () => app(\App\Domain\Tenancy\TenantDatabaseContext::class)->run('<organization ID>', function () {
    $administrator = \App\Domain\Identity\Models\User::findOrFail('<administrator ID>');
    $user = \App\Domain\Identity\Models\User::findOrFail('<user ID>');
    app(\App\Domain\Identity\Services\UserService::class)->deactivate($administrator, $user);
}));
```

PostgreSQL [records](iam-architecture.md#the-record-of-changes) this with the owner's role, without a person. What was changed since the backup is in `access_changes` of the old
database too, also if a line of the log is missing.

Whose password was changed gets a new one, not the old one. **Never type a password into `tinker`**: it keeps every line in a
history file, in clear text. Let it make one up, which is then shown once and not kept there:

```php
DB::usingConnection('pgsql_owner', fn () => app(\App\Domain\Tenancy\TenantDatabaseContext::class)->run('<organization ID>', function () {
    $administrator = \App\Domain\Identity\Models\User::findOrFail('<administrator ID>');
    $user = \App\Domain\Identity\Models\User::findOrFail('<user ID>');
    $password = \Illuminate\Support\Str::password(24, symbols: false);
    app(\App\Domain\Identity\Services\UserService::class)->update($administrator, $user, ['password' => $password]);

    return $password;
}));
```

Clear the screen afterwards, and give the password to that person only. Organizations that were made inactive since are not in
the log: ask whoever does this, and make them inactive again when the rest is done.

*6.2 Repeat the work in the order of the log.* The restored database does not know the deliveries since the backup, so **the
same support could be handed out twice**, and support that was stopped can go out again. Put the lines of all servers together,
sorted by time, and go through those of the organization **from the oldest to the newest, one after another**. Do not sort them
by kind: a delivery may need a decision, a restored family or a reversal that came before it, and is refused once its request
is closed.

| In the log | What to do |
|---|---|
| `assistance_distribution.recorded` | Record it again, with today's date and the real one in the notes, because a delivery cannot be dated before its allocation. An allocation made again has a new ID. **For money of an organization that uses finance**, the date is that of the payment: use [the right one](finance.md#the-date-of-a-delivery) |
| `assistance_distribution.reversed` | Reverse that delivery again. The request is then `approved`, also if it was `completed` or `closed` |
| `assistance_allocation.created`, `.released` | Repeat it, also a release that only made room for another allocation |
| `social_assessment.completed` | Have it made again by someone who may, before the decision on eligibility that needs it |
| `eligibility.decided` | Have it recorded again by someone who may, whether for or against the family, with the dates of the old decision |
| `family.created`, `beneficiary.created` | Make it again, before the lines that need it. It gets a new ID, so note which one belongs to the old ID |
| `family.moved`, and `family.updated` or `beneficiary.updated` with `branch_id` in its `fields` | Repeat it. After a lost move, the staff of the old branch can reach the family or beneficiary again |
| `family.archived`, `.restored`, `beneficiary.archived`, `.restored` | Repeat it |
| `family_membership.started`, `.ended`, `.transferred`, `family.head_changed` | Repeat it. Without an ended membership, archiving is refused |
| `assistance_request.closed`, `.withdrawn` | Close or withdraw the request again |
| `assistance_request.step_decided` | Have someone who may decide do it again, if they still decide so. If `lowered_items` is not 0, look up the lowered quantities in the old database, in `approval_action_items`. **Never** repeat an approval of a request in the list of step 5 with one or both columns true |
| `assistance_request.updated`, `.submitted` | **First record the `actor_id` of the line as an editor**, as described below. The old content is in the old database. Someone who writes requests enters it again, before it is submitted again |
| `assistance_type.updated`, `approval_workflow.published`, and other changes to them | Repeat it |
| Lines that begin with `financial_` | See [finance](finance.md#after-going-back-to-a-backup) |
| Any other line about data | Repeat it, or tell the organization that it is lost |

**Whoever wrote, edited or submitted a request must not decide on it, also when somebody else enters it again.** The
application then records only the person who enters it. So for each `.updated` and `.submitted` line, record the `actor_id`
with the SQL of step 3 of the [requests from before](#requests-from-before-the-sixth-migration), before the request is
submitted again. Otherwise that person could approve their own content. The comparison below shows whom you forgot.

- **A person who was added again in 6.1 has a new ID: record that one.** With the old ID, the SQL ends with a foreign key error.
  Someone who has no account now cannot be recorded, and cannot decide either. If they get one later, record them before they
  can sign in.
- **If a request is written again as a new one**, for whatever reason, record everyone who started, edited or submitted the old
  one as an editor of the new one, before it is submitted. The comparison cannot show if you forget this, because the new
  request has another ID. This names those whom the database knows. Run it as the owner role, or as the administrator in the old
  database if the old request exists only there:

  ```sql
  BEGIN;
  SELECT set_config('app.current_tenant_id', '<organization ID>', true);

  SELECT created_by_user_id AS author FROM assistance_requests WHERE id = '<old request ID>'
  UNION SELECT submitted_by_user_id FROM assistance_request_revisions
      WHERE assistance_request_id = '<old request ID>' AND submitted_by_user_id IS NOT NULL
  UNION SELECT user_id FROM assistance_request_editors WHERE assistance_request_id = '<old request ID>';

  ROLLBACK;
  ```

  It names at least the person who started the request. If it names nobody, one of the IDs or the database is wrong. It does not
  name editors whom nobody recorded, so also look for the `assistance_request.updated` lines of the old request in the log. If
  the old database has no `assistance_request_editors`, leave out the last `UNION` line and put a `;` after the one before it:
  then only the log names editors.

Look up what the log does not say, such as quantities, recipients and reasons, in the old database with the `entity_id`.
Sometimes a line cannot be repeated:

- **The request does not exist**, because it was made after the backup: all its lines are lost. If something was delivered on
  it, write down what, tell the organization, and make sure that nobody delivers it again on a new request.
- **The request has not been approved again**, or the application refuses a delivery for another reason, although all earlier
  lines were repeated: do the same. Do not have a request approved just to record a delivery. Still go through its later lines,
  because a smaller delivery may be accepted. **After its last line, withdraw the request, or close it if it is `approved`.**
  Not before: then its later deliveries could no longer be recorded. Keep a list of these requests: one that stays open can be
  approved later and delivered a second time. If something was delivered on one that you close, note it for the
  list of step 5, as described in 6.4. Whatever is still needed is written as a new request.
- Someone who did it then may no longer do it: another person who may does it now.

*6.3 Deal with the doubtful requests.* Only now do step 6 of the
[requests from before](#requests-from-before-the-sixth-migration) for the list of step 5. Look at the present status first,
because repeating the work may have changed it.

*6.4 Compare* the old and the restored database, as the administrator. Save this as `compare.sql`:

```sql
SELECT line FROM (
    SELECT concat_ws('|', 'organization', id, status) AS line FROM tenants
    UNION ALL SELECT concat_ws('|', 'request', tenant_id, id, status) FROM assistance_requests
    UNION ALL SELECT concat_ws('|', 'support', i.tenant_id, i.assistance_request_id, i.request_item_id,
        'approved ' || i.approved_quantity, 'delivered ' || coalesce(sum(a.delivered_quantity), 0.00),
        'open ' || coalesce(sum(a.quantity - a.delivered_quantity - a.released_quantity), 0.00))
        FROM assistance_approved_items i LEFT JOIN assistance_allocations a ON a.approved_item_id = i.id GROUP BY i.id
    UNION ALL SELECT concat_ws('|', 'author', tenant_id, request_id, user_id) FROM (
        SELECT tenant_id, id AS request_id, created_by_user_id AS user_id FROM assistance_requests
        UNION SELECT tenant_id, assistance_request_id, submitted_by_user_id FROM assistance_request_revisions WHERE submitted_by_user_id IS NOT NULL
        UNION SELECT tenant_id, assistance_request_id, user_id FROM assistance_request_editors
    ) a
    UNION ALL SELECT concat_ws('|', 'decision', d.tenant_id, a.assistance_request_id, 'revision ' || v.revision_number, 'step ' || s.step_order, d.action,
        (SELECT 'lowered ' || string_agg(q.line_number || ': ' || l.previous_quantity || ' to ' || l.quantity, ', ' ORDER BY q.line_number)
            FROM approval_action_items l JOIN assistance_request_items q ON q.id = l.request_item_id WHERE l.approval_action_id = d.id))
        FROM approval_actions d JOIN approval_requests a ON a.id = d.approval_request_id
        JOIN assistance_request_revisions v ON v.id = a.revision_id JOIN approval_workflow_steps s ON s.id = d.step_id
    UNION ALL SELECT * FROM (SELECT DISTINCT ON (tenant_id, assistance_type_id, family_id, beneficiary_id)
        concat_ws('|', 'eligibility', tenant_id, assistance_type_id, coalesce(family_id, beneficiary_id), status, effective_from, expires_at)
        FROM eligibility_history ORDER BY tenant_id, assistance_type_id, family_id, beneficiary_id, decision_number DESC) e
    UNION ALL SELECT concat_ws('|', 'family', tenant_id, id, status, branch_id) FROM families
    UNION ALL SELECT concat_ws('|', 'beneficiary', tenant_id, id, status, branch_id) FROM beneficiaries
    UNION ALL SELECT concat_ws('|', 'member', tenant_id, family_id, beneficiary_id, is_head) FROM family_members WHERE ended_at IS NULL
    UNION ALL SELECT concat_ws('|', 'type', tenant_id, id, is_active, applies_to, requires_eligibility, requires_assessment) FROM assistance_types
    UNION ALL SELECT concat_ws('|', 'workflow', w.tenant_id, w.id, w.assistance_type_id, w.is_active, (SELECT string_agg(r.code, ',' ORDER BY s.step_order)
        FROM approval_workflow_steps s JOIN roles r ON r.id = s.role_id WHERE s.workflow_version_id = (SELECT v.id FROM approval_workflow_versions v
            WHERE v.approval_workflow_id = w.id AND v.published_at IS NOT NULL ORDER BY v.version DESC LIMIT 1))) FROM approval_workflows w
    UNION ALL SELECT concat_ws('|', 'user', tenant_id, id, email, is_active, organization_wide_access) FROM users
    UNION ALL SELECT concat_ws('|', 'user role', u.tenant_id, u.user_id, r.code) FROM user_roles u JOIN roles r ON r.id = u.role_id
    UNION ALL SELECT concat_ws('|', 'user branch', tenant_id, user_id, branch_id) FROM user_branch_access
    UNION ALL SELECT concat_ws('|', 'role', tenant_id, code, is_active) FROM roles
    UNION ALL SELECT concat_ws('|', 'role permission', x.tenant_id, r.code, p.code)
        FROM role_permissions x JOIN roles r ON r.id = x.role_id JOIN permissions p ON p.id = x.permission_id
) AS present ORDER BY line COLLATE "C";
```

On two PostgreSQL servers, run the first command on the old one:

```bash
umask 077
psql --dbname=charity_before_restore --set=ON_ERROR_STOP=1 --tuples-only --no-align --file=compare.sql > before.txt
psql --dbname=charity --set=ON_ERROR_STOP=1 --tuples-only --no-align --file=compare.sql > now.txt
diff before.txt now.txt
```

Neither `psql` may show an error. If the old database has no `assistance_request_editors`, because the sixth migration never
ran there, remove that line from `compare.sql` and run both again. In each line, the organization comes second. **Every line
that differs must be repeated or explained**: lines with `<` stood only in the old database, lines with `>` only in the
restored one. What you closed or withdrew in 6.2 and 6.3 differs too, and so does what was made again and has a new ID.

- `support` shows how much of each item was delivered and is still allocated. If less was delivered now than before, a delivery
  is missing and can go out twice.
- `author` shows who may not decide on a request. A line with `<` is somebody who could now approve their own content, or has
  done so already: record them as an editor, then look for such approvals as described below. A line with `>` is usually the
  person who entered it again. Someone who was added again has a line with `<` for the old ID and one with `>` for the new one.
- `decision` shows each decision with the quantities that it lowered, but not who took it. If a lowered quantity is missing in
  a request under review, more can be approved than before: have that request returned, submitted and decided again. If it is
  already `approved`, it can no longer be returned: close it, and whatever is still needed is written as a new request. If it is
  `completed`, tell the organization.

This comparison also works where the log is incomplete, but **no difference does not mean that nothing is missing**. It does
not show passwords, who received something and when, how often the same amount was delivered and reversed, the content of
requests, contacts, assessments, classifications, names, who wrote a request that was written again as a new one, or lines that
were wrong in the old database already. If the old database cannot be read, there is no comparison: only the logs are left, and
the organizations have to check their own records of deliveries.

It does not show accounts, payments or balances either. If the organization uses finance, compare those with
[the query for finance](finance.md#comparing-the-money).

**Then look for authors who have already decided.** Recording someone does not undo what they approved before, and afterwards
the comparison shows no difference. So once everyone is recorded, always list the requests again with step 2 of the
[requests from before](#requests-from-before-the-sixth-migration), also if there was nothing to compare. Where
`decided_by_author` is true, do the following, also if the request was already returned or submitted again in 6.3. Leave out
only what the organization decided in 6.3 to leave as it is. If `decided_by_author` was still false then, ask it again.

- `in_review`: have the approver of the present step return it. Then it is submitted and decided again, by others. Or withdraw it.
- `approved`: close it, so that nothing more is delivered. Whatever is still needed is written as a new request.
- `completed` or `closed`: tell the organization.

List them once more: only requests that are `completed` or `closed`, or that the organization decided to leave as they are,
may still be true.

**Then add to the list of step 5** every `completed` or `closed` request on which something was delivered and

- which one of its own authors approved, or where a lowered quantity was missing, or
- which you closed because a delivery could not be recorded.

A reversal opens them again, and then everything not delivered can be paid. So do what
[After every reversal](#after-every-reversal) says for all of them, whatever their two columns say.

*6.5 Tell the organization* which requests, edits and decisions are gone, and which lines were left as explained. Request
numbers given out since the backup are given out again, so an old printout may name another request.

**7. Check again, still closed, and only then open.** With the secret, go through step 8 of the
[instructions](#milestone-5-deployment-instructions), in at least two organizations, and withdraw the test requests afterwards.
Open the application with step 6 there only when everything in steps 3, 5 and 6 above is done, and whoever is responsible for
the platform agrees. Then tell all organizations from which time their work is missing.

`charity_before_restore` and the backup hold the personal data of all organizations. Keep them protected, and delete them once
nothing more has to be looked up. The same goes for the copies of the logs, `before.txt` and `now.txt`.

## Enforced by PostgreSQL

| Rule | How |
|---|---|
| Tenant isolation | Row-level security, forced, and composite foreign keys |
| Exactly one subject; the branch is the subject's | Check constraints and triggers |
| One undecided request per subject and type; one number per request | Unique indexes |
| The eligibility decision is about the same subject and type | Composite foreign keys |
| Submitted revisions, published workflows, decisions and deliveries never change. A decision's lowered quantities can still be added later | Restrictive policies and column privileges |
| Rejected and withdrawn requests stay so | Restrictive policy |
| Only the current step can be decided, once | Restrictive policy and unique constraint |
| Nobody decides on a request that they are recorded as having started, edited or submitted, or twice in a round | Restrictive policy, check constraint, composite foreign keys, unique constraint |
| Items are approved only after an approved round | Restrictive policy |
| Allocation and delivery need an approved request | Restrictive policies |
| Delivered ≤ allocated ≤ approved ≤ requested | Totals kept by triggers, with check constraints |
| A delivery is of one kind, by a suitable method, and not recorded by the final approver | Trigger, check constraint, restrictive policy |
| Releases and closings are recorded, and never change | Restrictive policies; no `UPDATE` privilege |
| Money is in the organization's currency, which is fixed once money was requested | Composite foreign key, trigger |
| A delivery's items are saved with it, and reversal happens once | Restrictive policies |

The four functions that keep totals run as the owner role, because the runtime role may not write totals. Their
search path is fixed, they can only be called by their triggers, and row-level security binds them too.

Checked by the application only, while the subject and the request are locked: that everyone who edits a request is recorded
in `assistance_request_editors` (PostgreSQL does not know who an unrecorded editor is, and lets them decide), status
transitions, that the workflow is the one for the type of support, the approver's role and branch, the order of steps when
moving on, that an approved quantity matches what the approvers left, that lowered quantities are saved only together with
their decision (see the [requirements for go-live](implementation/pre-go-live-requirements.md)), current eligibility, dates,
recipients, and that types and subjects are active.

## Routes

All need a signed-in user, and return JSON.

| Route | Purpose |
|---|---|
| `GET, POST /approval-workflows`, `PATCH .../{id}` | Workflows; `PATCH` renames or deactivates |
| `PUT /approval-workflows/{id}/draft`, `POST .../{id}/publish` | Steps of the next version; publish it |
| `GET /approval-roles` | Roles that can be given a step |
| `GET, POST /assistance-requests`, `GET, PATCH .../{id}` | List, start, view, edit |
| `POST /assistance-requests/{id}/submit`, `/withdraw`, `/close` | |
| `GET /assistance-requests/pending-approval` | Requests the user can decide on now |
| `POST /assistance-requests/{id}/approve`, `/reject`, `/return` | Decide the step named by `step_id` |
| `GET, POST /assistance-requests/{id}/allocations`, `POST /assistance-allocations/{id}/release` | |
| `GET, POST /assistance-requests/{id}/distributions`, `POST /assistance-distributions/{id}/reverse` | |

Lists filter by `family_id`, `beneficiary_id`, `assistance_type_id`, `priority` and `status`, and never include reasons
or comments. `delivery_progress` (`none`, `partial`, `full`) is worked out, not stored.

## Security log

`approval_workflow.` `created`, `updated`, `draft_saved`, `published`; `assistance_request.` `created`, `updated`,
`submitted`, `step_decided`, `withdrawn`, `closed`; `assistance_allocation.` `created`, `released`;
`assistance_distribution.` `recorded`, `reversed`. Entries hold IDs, field names and statuses: never amounts, reasons,
comments or recipients.

## Simultaneous requests

Work locks the family or beneficiary first, then the request, then its round or allocations. A family move, a new
eligibility decision and work on a request therefore wait for each other. `AssistanceConcurrencyTest` proves this with
separate PHP processes.

## Finance

Nothing changes until an organization is [set up](finance.md#setup). From then on:

| Stage | For finance |
|---|---|
| Approval | Permission only; nothing is paid |
| Allocation | Nothing is reserved or paid |
| Delivery of `kind` `money` | [Pays at the same moment](finance.md#payments-of-assistance), from the `account_id` given |
| Reversal of one | Someone else, with a `kind`; the money goes back at the same moment |
| A wrong delivery from before the start | [Recorded again](finance.md#mistakes-from-before-the-start) by naming the reversed one; nothing is paid |
| Vouchers for money | [Paid from an account for vouchers](finance.md#vouchers-for-money), which holds those bought in advance |
| Goods | As before |

`payment_status` says whether a delivery was paid. Apart from
replacements, deliveries of money cannot be dated in closed books, and so not before the start.
