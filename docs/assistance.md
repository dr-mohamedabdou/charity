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
  deliveries reversed.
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
- A delivery is of money or in kind, never both. Money: `cash`, `bank_transfer`, `e_wallet`, `voucher`, `other`.
  In kind: `voucher`, `collection`, `home_delivery`, `other`.
- Whoever gave the final approval cannot record the delivery. Someone who decided an earlier step can.
- A delivery is recorded only once it has happened: not in the future, and not before the day it was allocated. It names a
  beneficiary on record (the person concerned or a current member of the family) or someone else and their
  relationship, and how receipt was acknowledged. Never enter national IDs here.
- Releasing an allocation gives back what has not been delivered. Closing a request releases everything that is left.
  Every release and closing is kept as its own record, with its reason.
- A wrong delivery is **reversed** once, with a reason, and stays visible. The request opens again. Where its
  approval is in doubt, someone has to close it [after every reversal](#after-every-reversal).
- Allocations and deliveries carry a `client_reference`, a UUID chosen by the client, so that a repeated submission is
  refused instead of saved twice.

This is not accounting: there are no balances, and a funding note is only a note. See
[Preparing for finance](#preparing-for-finance).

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
   that has the roles `charity_owner` and `charity_app`. Both commands must end without an error:

   ```bash
   createdb backup_check
   pg_restore --exit-on-error --dbname=backup_check before-update.dump
   ```

   Delete that database afterwards (`dropdb backup_check`). **Do not go on without a backup that was restored successfully.**
   It holds the personal data of all organizations, so keep it as protected as the database itself, away from this
   server, and only as long as it is needed.
5. Once, from the new code, and only when no server runs old code any more, migrate as the owner role:

   ```bash
   php artisan migrate --database=pgsql_owner --force
   ```

   If this fails, leave the application closed. Correct the cause and run it again.

This runs those of the six migrations `2026_12_26_000001` to `2026_12_26_000006` that have not run yet. Existing types
of support start with `requires_eligibility` on. The fifth refuses to run if there are already assistance requests, so
on a new installation run all six together. Where the first five are in use, only the sixth runs, and it keeps all data.

**Do not go back to older code after this**, such as the previous release directory, not even without rolling back. It
runs without an error, but does not record who edits, so those editors could approve. If it did run, close the application, install the new code and treat the
[requests](#requests-from-before-the-sixth-migration) edited meanwhile as those from before.

Once there is any request, the sixth refuses to be rolled back, because that would delete the record of who edited it.
A rollback of all six then stops there with nothing changed. Correct mistakes with a new migration instead. On a database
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

To rule out such a delivery, close the application to everyone else first, as in step 5 of the
[requests from before](#requests-from-before-the-sixth-migration), and open it again only after the check in step 4 above.

If another delivery of the same request has to be reversed, now or later, start again at 1. That the request was closed
before does not keep it closed.

#### Permissions and inactive organizations

Withdrawing needs `assistance_requests.submit`, and closing `assistance_allocations.manage`. A request that was returned
starts again at the first step, where the rule now applies in full.

Nobody can sign in to an organization that is not active, so its requests cannot move either. Still record its editors now,
because the log will be gone later. When it is to be used again, close the application first, with a new secret, then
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

## Enforced by PostgreSQL

| Rule | How |
|---|---|
| Tenant isolation | Row-level security, forced, and composite foreign keys |
| Exactly one subject; the branch is the subject's | Check constraints and triggers |
| One undecided request per subject and type; one number per request | Unique indexes |
| The eligibility decision is about the same subject and type | Composite foreign keys |
| Submitted revisions, published workflows, decisions and deliveries never change | Restrictive policies and column privileges |
| Rejected and withdrawn requests stay so | Restrictive policy |
| Only the current step can be decided, once | Restrictive policy and unique constraint |
| Nobody decides on a request that they are recorded as having started, edited or submitted, or twice in a round | Restrictive policy, check constraint, composite foreign keys, unique constraint |
| Items are approved only after an approved round | Restrictive policy |
| Allocation and delivery need an approved request | Restrictive policies |
| Delivered ≤ allocated ≤ approved ≤ requested | Totals kept by triggers, with check constraints |
| A delivery is of one kind, by a suitable method, and not recorded by the final approver | Trigger, check constraint, restrictive policy |
| Releases and closings are recorded, and never change | Restrictive policies; no `UPDATE` privilege |
| The currency is fixed once money was requested | Trigger |
| A delivery's items are saved with it, and reversal happens once | Restrictive policies |

The four functions that keep totals run as the owner role, because the runtime role may not write totals. Their
search path is fixed, they can only be called by their triggers, and row-level security binds them too.

Checked by the application only, while the subject and the request are locked: that everyone who edits a request is
recorded in `assistance_request_editors` (PostgreSQL does not know who an unrecorded editor is, and lets them decide),
status transitions, the approver's role and branch, the order of steps when moving on, that an approved quantity matches what the approvers left, current
eligibility, dates, recipients, and that types and subjects are active.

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

## Preparing for finance

Milestone 6 adds accounts and donations. Money deliveries recorded before then have no account behind them. Milestone 6
must set a cut-off date, and treat earlier deliveries as part of the opening balances instead of posting them again.

| Stage | For finance |
|---|---|
| Approval | Permission only; nothing to post |
| Allocation | Can reserve funds; nothing leaves |
| Delivery of `kind` `money` | The only thing that posts a payment |
| Reversal | Posts the opposite |

Still to be designed there: linking allocations to a source of funds, telling a recording mistake from money that was
returned, and deliveries dated in a closed period.
