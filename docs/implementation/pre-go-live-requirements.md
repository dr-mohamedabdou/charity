# Required before go-live

Not for real organizations until these are done. Each needs its own change and review.

## P1. An approval needs decisions, also in PostgreSQL

Found in the review of the author-approval fix. It was there before that fix, and is not part of it.

**Now:** the runtime role may update the status and current step of an approval round, and the status of a request.
PostgreSQL checks each decision that is recorded, but not that a round marked as approved has any. With direct SQL, a
round and its request can be marked approved without a decision, and then have items approved, allocated and delivered.

Nor does it check everything that such a decision depends on. With direct SQL, a decision can name someone who does not have
the step's role, and carry any date. The approved quantity can be higher than what an approver lowered it to. A lowered
quantity can also be added to a decision that was already taken, in the name of whoever took it; the next approver in the
application then approves only that much. A completed or closed request can be marked approved again without reversing a
delivery.

Two more ways around an approval were shown with direct SQL as the runtime role:

- **A shorter workflow of another type of support.** PostgreSQL requires that a round uses a published workflow of the same
  organization, but not that it is the one for the request's type. A request that needs two approvals was approved with one,
  under the one-step workflow of another type. The decision itself was real, by someone with that step's role.
- **An approval that is undone without a trace.** An approved request can be set to `returned` or `withdrawn`, and also to
  `in_review`, `rejected` or, with nothing delivered, `completed`. A completed or closed request can be set to `in_review`,
  `returned`, `rejected` or `withdrawn` too, and a closed one to `completed`. Its approved round and its deliveries stay as
  they were and then contradict its status. PostgreSQL keeps a withdrawn or rejected request that way, so the runtime role
  cannot correct it. A returned one cannot be submitted again in the application, but it can be withdrawn there, for good.

**Reach:** no path of the application does this: `ApprovalService` always records the decision first,
`AssistanceRequestService` chooses the workflow, and each change of status starts from a permitted one. It would take a defect in
new code or an SQL injection. Row-level security shows only the rows of the organization that is set, but whoever can run SQL as
the runtime role can also set another organization, so all of them are within reach.

### What protects an approval today

| Rule | Application | PostgreSQL, also against direct SQL |
|---|---|---|
| Nobody decides on a request that they are recorded as having started, edited or submitted | Yes | Yes |
| A decision is for the current step of a round under review; nobody decides twice in a round | Yes | Yes |
| Submitted content, published workflows, and who decided what and when do not change | Yes | Yes |
| The quantities that a decision lowered are saved with it, and not later | Yes | **No** |
| Everyone who edits a request is recorded, so that the first rule covers them | Yes | **No** |
| Rejected and withdrawn requests stay so; closing needs a closing record | Yes | Yes |
| Allocating and delivering need the status `approved` | Yes | Yes, but the status itself can be set without an approval |
| Every step was approved, in order, before the round and the request are approved | Yes | **No** |
| The round uses the workflow for the request's type of support | Yes | **No** |
| Whoever decides has the step's role, the permission, and access to the present branch of the family or beneficiary | Yes | **No** |
| The approved quantity is what the decisions left | Yes | **No** |
| An approved, completed or closed request changes status only in the ways that are allowed | Yes | **No**, except those above |

"Application" means that these rules hold only as long as every change goes through its present code.

**Operational safeguards** do not enforce any of this, and nothing in the application sets them up or checks them. They only make
direct SQL less likely, or easier to notice: few people and servers know the password of `charity_app`, nobody uses that role by
hand, new code that writes to these tables is reviewed, and someone regularly looks for contradictions between requests, rounds
and deliveries. They do not replace the conditions below.

**Where:** `database/migrations/2026_12_26_000003_create_assistance_request_tables.php`:

- `approval_requests`: the `UPDATE` privilege and the policy `approval_requests_protect_history`; for the workflow, the policy
  `approval_requests_start_in_progress`.
- `assistance_requests`: the `UPDATE` privilege on `status` and the policy `assistance_requests_protect_history`.
- `assistance_approved_items`: the policy `assistance_approved_items_need_approval`.
- `approval_actions`: the `INSERT` privilege, also on `created_at`, and the policy `approval_actions_only_current_step`.
- `approval_action_items`: the `INSERT` privilege; it has no policy of its own besides tenant isolation.
- `assistance_request_editors`, in `2026_12_26_000006_keep_authors_from_approving.php`: nothing links it to a change of a
  request's priority, of `assistance_request_revisions` or of `assistance_request_items`.

### Required before go-live

**None of this exists yet.** Describing it here does not protect anything. P1 is done when the following hold for the runtime
role with direct SQL, and existing data are kept:

- A round starts only under the workflow in force for the request's type at that moment: the active one for that type or,
  without one, the organization's active default, each in its latest published version. It starts at the first step.
- A round becomes approved only if every step of its workflow version has an approval.
- A round moves on only from a step that was approved, and only to the next one.
- A request becomes approved only with an approved round.
- A decision is accepted only in the name of someone who could take it in the application at that moment: an active user with
  an active role of that step, the permission `assistance_requests.approve`, and access to the **present** branch of the family
  or beneficiary. The request keeps the branch where it was made, which may be another one after a move. PostgreSQL sets the
  time of the decision.
- Lowered quantities are saved only together with their decision, in the same transaction, and only for items of the same
  round. Each starts from what the decisions before it left.
- The approved quantity of each item is what the decisions of that round left of it.
- The content or priority of a request changes only if the change names who makes it, and that person started the request or is
  recorded in `assistance_request_editors`. Today PostgreSQL is not told who edits, so the application has to change for this
  too. One exception: when a request is returned, the application copies its content into a new revision. That copy may be made
  without this, but only together with the decision to return it, in the same transaction, and only if it is the same content.
  Whoever returned the request does not become an editor by that, and may still decide on it in the next round.
- A completed or closed request becomes approved again only together with the reversal of one of its deliveries, and changes
  to no other status.
- An approved request becomes only `completed`, once everything approved was delivered, or `closed`, with its closing record.
  It never becomes `draft`, `in_review`, `returned`, `rejected` or `withdrawn`.

**Evidence**, all of it, before P1 is called done:

- [ ] For each condition, a test that tries to break it with direct SQL as `charity_app`, not as the owner role or a superuser,
  and is refused by PostgreSQL. For the workflow: a request that needs two steps, with a one-step workflow of another type. For
  the status: every pair of statuses that is not allowed. For lowered quantities: a decision taken in an earlier transaction.
  For edits: a change that names nobody, or someone who is not recorded, and a copy on return with other content or without the
  decision.
- [ ] Each of these tests fails when its protection is removed.
- [ ] The application's own ways still work: submitting, deciding, returning, delivering, reversing and closing, a return by
  someone who then decides in the next round, also when two people act at once, a workflow is replaced while a request is under
  review, or a family moves to another branch meanwhile.
- [ ] The migration was tried on data that already contradict the conditions. It neither deletes nor silently corrects them, and
  each organization gets a list of such requests to decide on.
- [ ] Someone who did not write the change has reviewed it.
- [ ] The written decision about what follows.

### What these cannot prevent

PostgreSQL knows only the name that the application gives, not who is really signed in. That is so for decisions and for
edits. Whoever can run SQL as the runtime role could still decide in the names of people who do have the roles, one for each
step.

The runtime role also has to write what the conditions rely on, because administrators manage workflows and roles in the
application. With direct SQL it can publish a shorter workflow for the request's **own** type, which was shown as well, and give
someone a role. The conditions above would accept both.

Before go-live, the owner of the platform has to decide how to prevent this, or accept it in writing. Do not call P1 done
without that decision.
