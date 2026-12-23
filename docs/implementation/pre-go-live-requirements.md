# Required before go-live

Not for real organizations until these are done. Each needs its own change and review.

## P1. An approval needs decisions, also in PostgreSQL

Found in the review of the author-approval fix. It was there before that fix, and is not part of it.

**Now:** the runtime role may update the status and current step of an approval round, and the status of a request.
PostgreSQL checks each decision that is recorded, but not that a round marked as approved has any. With direct SQL, a
round and its request can be marked approved without a decision, and then have items approved, allocated and delivered.

**Reach:** no path of the application does this: `ApprovalService` always records the decision first. It would take a
defect in new code or an SQL injection. Tenant isolation is not affected.

**Where:** `database/migrations/2026_12_26_000003_create_assistance_request_tables.php`:

- `approval_requests`: the `UPDATE` privilege and the policy `approval_requests_protect_history`.
- `assistance_requests`: the `UPDATE` privilege on `status` and the policy `assistance_requests_protect_history`.
- `assistance_approved_items`: the policy `assistance_approved_items_need_approval`.

**Done when** the following hold for the runtime role with direct SQL, with a test for each and existing data kept:

- A round becomes approved only if every step of its workflow version has an approval.
- A round moves on only from a step that was approved, and only to the next one.
- A request becomes approved only with an approved round.
