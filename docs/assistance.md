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
same round. An edit counts for good, whatever was changed. An approver can lower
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
- A wrong delivery is **reversed** once, with a reason, and stays visible. The request opens again.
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

Run the commands where the owner role's credentials are configured, not on a production web or queue server.

**1. Migrate as the owner role.**

```bash
php artisan migrate --database=pgsql_owner --force
```

This runs the six migrations `2026_12_26_000001` to `2026_12_26_000006`, and any later ones. Existing types of support start with
`requires_eligibility` on. The fifth refuses to run if there are already assistance requests, so run all six together. Do not roll them back once there is real data: that deletes every request,
approval and delivery.

**2. Seed the permissions.** Only Organization Administrators receive them.

```bash
php artisan db:seed --class=PermissionSeeder --force
```

**3. Assign the [new permissions](#permissions) to existing roles**, as for
[Milestone 4](social-assessments.md#milestone-4-deployment-instructions). There is still no screen for this.

**4. Publish a workflow for each organization.** Until then nothing can be submitted. Its approvers must be different
people from those who write, edit or submit requests, and the last one different from those who record deliveries.

**5. Verify.**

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
| Nobody decides on a request they started, edited or submitted, or twice in a round | Restrictive policy, check constraint, composite foreign keys, unique constraint |
| Items are approved only after an approved round | Restrictive policy |
| Allocation and delivery need an approved request | Restrictive policies |
| Delivered ≤ allocated ≤ approved ≤ requested | Totals kept by triggers, with check constraints |
| A delivery is of one kind, by a suitable method, and not recorded by the final approver | Trigger, check constraint, restrictive policy |
| Releases and closings are recorded, and never change | Restrictive policies; no `UPDATE` privilege |
| Money is in the organization's currency, which is fixed once money was requested | Composite foreign key, trigger |
| A delivery's items are saved with it, and reversal happens once | Restrictive policies |

The four functions that keep totals run as the owner role, because the runtime role may not write totals. Their
search path is fixed, they can only be called by their triggers, and row-level security binds them too.

Checked by the application only, while the subject and the request are locked: that everyone who edits a request is
recorded in `assistance_request_editors`, status transitions, the approver's role
and branch, the order of steps when moving on, that an approved quantity matches what the approvers left, current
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

## Finance

Nothing changes until an organization is [set up](finance.md#setup). From then on:

| Stage | For finance |
|---|---|
| Approval | Permission only; nothing is paid |
| Allocation | Nothing is reserved or paid |
| Delivery of `kind` `money` | [Pays at the same moment](finance.md#payments-of-assistance), from the `account_id` given; except vouchers |
| Reversal of one | Someone else, with a `kind`; the money goes back at the same moment |
| A wrong delivery from before the start | [Recorded again](finance.md#mistakes-from-before-the-start) by naming the reversed one; nothing is paid |
| Vouchers for money | Nothing is paid, but handing them out needs `financial_transactions.record_expense` |
| Goods | As before |

`payment_status` says whether a delivery was paid. Apart from
replacements, deliveries of money cannot be dated in closed books, and so not before the start.
