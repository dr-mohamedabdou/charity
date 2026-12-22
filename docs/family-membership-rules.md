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
| Periods of one beneficiary do not overlap; they may meet on one day | Application |
| Start and end dates are not in the future, by the charity's time zone | Application |
| A family and its active members have the same managing branch | Application |

The last three are checked by `FamilyMembershipService` and the update services while the records are locked. Code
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

## Different branches

To move someone to a family managed by another branch: end the membership, change the beneficiary's branch, then
assign. A family with active members cannot change branch until their memberships end.

This follows from access being decided by branch: a member managed elsewhere would be visible in a family's list to
people who may not open the member's record. History keeps past members, but leaves out the name of anyone, or any
family, now managed by a branch the user cannot reach.

## Simultaneous requests

Operations lock the beneficiary, then the family, then the membership, so a second request waits and then gets a
clear validation error. If something bypasses the locks, the unique index refuses the second row.
`MembershipConcurrencyTest` proves both, with separate database sessions and separate PHP processes.
