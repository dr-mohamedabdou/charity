# Required before go-live

Not for real organizations until these are done. Each needs its own change and review.

## P1. An approval needs decisions, also in PostgreSQL

Found in the review of the author-approval fix. It was there before that fix, and is not part of it.

**Now:** the runtime role may update the status and current step of an approval round, and the status of a request.
PostgreSQL checks each decision that is recorded, but not that a round marked as approved has any. With direct SQL, a
round and its request can be marked approved without a decision, and then have items approved, allocated and delivered.

Nor does it check everything that such a decision depends on. With direct SQL, a decision can name someone who does not have
the step's role, and carry any date. The approved quantity can be higher than what an approver lowered it to. A completed or
closed request can be marked approved again without reversing a delivery.

**Reach:** no path of the application does this: `ApprovalService` always records the decision first. It would take a
defect in new code or an SQL injection. Tenant isolation is not affected.

**Where:** `database/migrations/2026_12_26_000003_create_assistance_request_tables.php`:

- `approval_requests`: the `UPDATE` privilege and the policy `approval_requests_protect_history`.
- `assistance_requests`: the `UPDATE` privilege on `status` and the policy `assistance_requests_protect_history`.
- `assistance_approved_items`: the policy `assistance_approved_items_need_approval`.
- `approval_actions`: the `INSERT` privilege, also on `created_at`, and the policy `approval_actions_only_current_step`.

**Done when** the following hold for the runtime role with direct SQL, with a test for each and existing data kept:

- A round becomes approved only if every step of its workflow version has an approval.
- A round moves on only from a step that was approved, and only to the next one.
- A request becomes approved only with an approved round.
- A decision is accepted only in the name of someone who could take it in the application at that moment: an active user with
  an active role of that step and access to the request's branch. PostgreSQL sets its time.
- The approved quantity of each item is what the decisions of that round left of it.
- A completed or closed request becomes approved again only together with the reversal of one of its deliveries.

**What these cannot prevent:** PostgreSQL knows only the name that the application gives, not who is really signed in. Whoever
can run SQL as the runtime role could still decide in the names of people who do have the roles, one for each step. Before
go-live, the owner of the platform has to decide how to prevent this, or accept it in writing. Do not call P1 done without that
decision.
