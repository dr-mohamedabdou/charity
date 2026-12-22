# Social assessments, classifications and eligibility

Code: `app/Domain/SocialAssessment`. Three separate things are recorded about a family or a beneficiary:

- a **social assessment** describes their circumstances;
- a **classification** describes their situation or priority;
- an **eligibility decision** says whether they qualify for one type of support.

None of them follows automatically from another. A score never classifies anyone or makes them eligible.

## Subjects

Every record is about exactly one family or one beneficiary. A beneficiary can be the subject even while belonging
to a family, for example a disabled child who qualifies for support the family does not. Archived families and
beneficiaries get no new records; their drafts can be cancelled and their classifications ended.

## Criteria

Each organization defines its own criteria. Changing the wording, type, options, points, weight or "required" adds a
**version**. Changing only who it applies to, or whether it is active, does not.

| Type | Answer | Can be scored |
|---|---|---|
| `text` | Up to 5000 characters | No |
| `number` | Up to two decimals | No |
| `boolean` | Yes or no | Yes: `points_if_yes`, `points_if_no` |
| `select` | One of 2 to 50 options | Yes: points for every option |

Points run from 0 to 100. A criterion with a `weight` is scored, and must then be required. To score income or
household size, use a `select` with bands.

## Assessments

```
draft ──► completed
  └─────► cancelled
```

- Starting a draft fixes its questions: every active criterion for that kind of subject, at its present version.
  Later changes to criteria affect only assessments started afterwards.
- Completing needs an answer to every required criterion. It then works out
  `total score = sum(points × weight) / sum(weight)`, or no score if nothing is weighted.
- A completed or cancelled assessment never changes. To correct a completed one, start another with
  `corrects_assessment_id`. The original shows `corrected_by_assessment_id` once the correction is completed.

## Classifications

Each classification belongs to a category, such as Priority or Circumstances. A subject has at most one current
classification in each category. Assigning another in the same category ends the current one on the same date, in one
transaction. Assignments keep the classification's name as it was.

A classification's code and category are permanent. Definitions are deactivated, not deleted.

## Eligibility

A decision is `eligible`, `ineligible` or `suspended`, for one type of support. Decisions are only ever added. The
latest for a subject and type is the current one, until it expires; the expiry date itself still counts. After that
there is no current decision.

- It cannot take effect in the future, or before the previous decision did.
- Only someone who is eligible on that date can be suspended.
- A linked assessment must be completed and about the same subject.
- A mistake is corrected by a new decision.
- Each decision keeps the name the type of support had at the time.

Requests use these decisions; see [assistance.md](assistance.md#requests), which also describes the two settings that a
type of support has for them.

## Branches

`branch_id` is copied from the subject by PostgreSQL and records where the work was done. A draft follows its subject
until it is closed.

**Access follows the subject's present branch.** When a family moves, its new branch sees the whole history and its
old branch no longer does.

## Permissions

| Permission | Allows |
|---|---|
| `social_assessments.view` | See that an assessment exists: subject, date, status, researcher, branch |
| `social_assessments.create` | Start a draft |
| `social_assessments.update` | Change or cancel a draft |
| `social_assessments.complete` | Complete a draft |
| `social_assessments.view_sensitive` | See and change answers, observations, results, notes; see scores |
| `assessment_criteria.manage` | Define criteria |
| `classifications.view` | See who is classified, how and why |
| `classifications.manage` | Define classifications |
| `classifications.assign` | Assign and end classifications |
| `eligibility.view` | See eligibility decisions and their rationale |
| `eligibility.record` | Record a decision |
| `assistance_types.manage` | Define types of support |

- Permissions for families and beneficiaries give none of these.
- The `manage` permissions also need organization-wide access, because definitions affect every branch.
- Someone who may record an answer needs both `.update` and `.view_sensitive`.
- The researcher named on an assessment must be an active user who can reach the branch. Being named gives no access.

The permissions must be seeded and assigned when this milestone is deployed, as described next.

## Milestone 4 Deployment Instructions

Both commands use the owner role, so run them where its credentials are configured, not on a production web or queue
server (see [Creating a tenant's first administrator](iam-architecture.md#creating-a-tenants-first-administrator)).

**1. Migrate as the owner role.** The runtime role is refused.

```bash
php artisan migrate --database=pgsql_owner --force
```

This runs, in this order:

1. `2026_12_25_000001_create_social_assessment_tables`
2. `2026_12_25_000002_strengthen_social_assessment_history`

Do not roll these back once there is real data. Run together, they are also rolled back together, which deletes every
assessment, classification and eligibility decision. Correct problems with a new migration instead.

**2. Seed the permissions.**

```bash
php artisan db:seed --class=PermissionSeeder --force
```

This gives them to each active tenant's Organization Administrator only. See
[Adding permissions in a later milestone](iam-architecture.md#adding-permissions-in-a-later-milestone).

**3. Assign the [new permissions](#permissions) to existing roles.** No other role receives them automatically, and each
organization decides who needs them. Take particular care with `social_assessments.view_sensitive` and
`eligibility.record`. There is no screen or route for this yet: use `RoleService::syncPermissions`, following
[Managing users and roles](authorization-model.md#managing-users-and-roles). It replaces the role's whole set, so
include the permissions the role already has.

**4. Verify.**

- [ ] **Migrations:** `php artisan migrate:status --database=pgsql_owner` shows both as `Ran`.
- [ ] **Permissions:** the first query below returns 12. An Organization Administrator can open
  `GET /assessment-criteria`; a user whose roles have none of the new permissions gets 403.
- [ ] **Tenant isolation:** the second query returns eight rows, all `t`. Requesting one organization's assessment while
  signed in to another gives 404.
- [ ] **Branch authorization:** a user limited to one branch, with `social_assessments.view`, sees only that branch's
  families and beneficiaries in `GET /social-assessments`, and gets 403 when opening an assessment from another branch.

```sql
SELECT count(*) FROM permissions
WHERE module IN ('social_assessments', 'assessment_criteria', 'classifications', 'eligibility', 'assistance_types');

SELECT relname, relrowsecurity AND relforcerowsecurity AS isolated FROM pg_class
WHERE relname IN ('assessment_criteria', 'assessment_criterion_versions', 'social_assessments', 'assessment_values',
    'beneficiary_classifications', 'beneficiary_classification_assignments', 'assistance_types', 'eligibility_history');
```

The automated tests cover isolation and branch access in more depth, but empty the database they use. Run them
[in development](implementation/milestone-1-setup.md#tests) before deploying, never in production.

## Enforced by PostgreSQL

| Rule | How |
|---|---|
| Tenant isolation | Row-level security, forced, and composite foreign keys |
| Exactly one subject | Check constraints and a trigger |
| The branch is the subject's | Trigger; the application cannot update it |
| Nothing is deleted | No `DELETE` privilege |
| Criterion versions and eligibility decisions never change | No `UPDATE` privilege |
| Assessments start as drafts, and closed ones and their answers never change | Restrictive policies |
| An answer has the type of the criterion version it answers | Composite foreign key and check constraint |
| One current classification per subject and category | Partial unique indexes |
| An ended classification never changes | Restrictive policy |
| Linked assessments concern the same subject, and none corrects itself | Composite foreign keys and a check constraint |
| One correction per assessment; numbered decisions cannot fork | Unique indexes |

Checked by the application only, while the subject is locked: dates against today and against earlier records, status
transitions, required answers, option codes, the score, that a linked assessment is completed, and that a definition
is active and suits the subject.

## Routes

All need a signed-in user, and return JSON.

| Route | Purpose |
|---|---|
| `GET, POST /social-assessments`, `GET, PATCH /social-assessments/{id}` | List, start, view, change a draft |
| `POST /social-assessments/{id}/complete`, `/cancel` | Close a draft |
| `GET, POST /assessment-criteria`, `PATCH .../{id}`, `GET .../{id}/versions` | Criteria |
| `GET, POST /classifications`, `PATCH .../{id}` | Classification definitions |
| `GET, POST /classification-assignments`, `POST .../{id}/end` | Assigned classifications |
| `GET, POST /assistance-types`, `PATCH .../{id}` | Types of support |
| `GET, POST /eligibility-decisions` | Eligibility decisions |

New records take `family_id` or `beneficiary_id`. Answers are sent as `{"values": {"criterion-code": answer}}`, and
`null` clears one. Lists filter by `family_id`, `beneficiary_id` and:

- assessments: `status`, `researcher_user_id`; lists never include sensitive content;
- classification assignments: `classification_id`, `current=1`;
- eligibility: `assistance_type_id`, `status`, `current=1`.

## Security log

`social_assessment.` `created`, `updated`, `completed`, `cancelled`; `classification_assignment.` `started`, `ended`;
`eligibility.decided`; and `.created`, `.updated` for `assessment_criterion`, `classification`, `assistance_type`.

Entries hold IDs, field names and eligibility statuses. Answers, scores, reasons and notes are never written.
