# Family membership rules

A membership is **active** while `ended_at` is null.

| Rule | Enforced by |
|---|---|
| A beneficiary has at most one active membership | PostgreSQL: `uq_active_family_membership` |
| A family has at most one active head, and may have none | PostgreSQL: `uq_active_family_head` |
| A membership cannot end before it starts; both may be the same day | PostgreSQL: check constraint |
| Memberships are never deleted | PostgreSQL: no `DELETE` privilege |
| An ended membership cannot be changed or reopened | PostgreSQL: restrictive policy |
| Family, beneficiary and start date never change | PostgreSQL: column privileges |
| A family and its active members have the same branch | PostgreSQL: two composite foreign keys |
| An ended membership keeps the branch it had | PostgreSQL: restrictive policy |
| Periods of one beneficiary do not overlap; they may meet on one day | Application |
| Start and end dates are not in the future, by the charity's time zone | Application |

The last two are checked by `FamilyMembershipService` while the records are locked. Code
that writes to the tables directly would bypass them.

A future end date is refused because "active" means "no end date": the beneficiary would be free to join another
family before leaving the first. For the same reason, history can only be added going forward. Entering older
memberships after a newer one is not possible, which matters for a later import.

## Operations

- **Assign** adds a beneficiary with no active family. If there is one, it is refused; it never moves anyone.
- **End** closes the active membership. The beneficiary becomes independent.
- **Transfer** ends the active membership, if any, and starts one in the new family on the same date, in one
  transaction. If anything fails, nothing changes. The old row stays as it was, with its end date.
- **Change head** makes an active member the head, or leaves the family without one. The former head stays a
  member.

A wrong family or start date cannot be edited. End the membership and create the right one.

The relationship is always to the head, so the head has none. When the head changes, the other members'
relationships are **not** recalculated; staff should review them.

If the head leaves, the family has no head until someone chooses one. The ended row keeps its `is_head` mark.

## Branches

`ACTIVE_FAMILY_MEMBERS_AND_FAMILY_MUST_SHARE_THE_SAME_BRANCH = TRUE` (approved 2026-12-22; a fixed rule, not a setting).

- **Move a family** (`POST /families/{id}/move`): the family, its active members and their memberships change
  branch in one transaction, or nothing does. It needs `families.update` and, if there are active members,
  `beneficiaries.update`, in both branches.
- **Move one person** to a family in another branch: end the membership, change the beneficiary's branch, then
  assign. An independent beneficiary can change branch freely.
- Editing the branch of a family that has active members, or of an active member, is refused.

`family_members.branch_id` records the branch. While the membership is active it follows the family; once ended it
never changes. So if a family moves, its *active* memberships show the new branch, and the move itself is recorded
in the security log.

The foreign keys use `active_branch_id`, a generated column that becomes null when the membership ends. This is what
lets a family move while its history stays as it was. They are deferrable, and
`FamilyService::moveToBranch` postpones them for the duration of the move only.

Memberships that had already ended when this column was added were given their family's branch at that time.

A family's assessments, classifications, eligibility decisions and assistance requests become accessible to the new
branch, and no longer to the old one. See [social-assessments.md](social-assessments.md#branches) and
[assistance.md](assistance.md#branches).

Access is decided by branch, so history leaves out the name of anyone, or any family, now managed by a branch the
user cannot reach.

## Simultaneous requests

Operations lock the beneficiary, then the family, then the membership, so a second request waits and then gets a
clear validation error. If something bypasses the locks, the unique index refuses the second row.
`MembershipConcurrencyTest` proves both, with separate database sessions and separate PHP processes.
