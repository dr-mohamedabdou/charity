# Milestone 5 notes

The rules are in [assistance.md](../assistance.md). This records the decisions behind them, approved 2026-12-22.

| Question | Decision |
|---|---|
| Can a family member have their own request? | Yes; other open requests in the family are shown |
| When must eligibility be valid? | At submission and final approval; later only a decision against them counts |
| What can a workflow be? | Ordered steps with one approver each; no amount limits |
| Can people approve their own requests? | No, including requests they only wrote or edited; and nobody decides twice in a round; not configurable |
| Can approvers change quantities? | Only lower them |
| What happens after a return? | A new round from the first step, under the workflow of that moment |
| Is there an item catalogue? | No, a description and a unit |
| Several requests at once? | One undecided request per subject and type |
| The reserved `assistance.*` permissions? | Retired |
| A screen for roles and permissions? | Not in this milestone; recommended as a separate task |

## Choices made while building

- A type's own workflow that has no published version blocks submission. Falling back to the default could skip an
  approval that someone was about to require.
- The step being decided is named in the request, so nobody approves a step they have not seen.
- If a delivery is reversed after the request was closed, the request opens again.
- A type changed to require eligibility after an approval does not block that request.
- Quantities are limited to 999,999,999.99 per item and compared in hundredths.
- A delivery's items must be saved in the same transaction as the delivery, which PostgreSQL checks by its time.

## Changes after review

Approved 2026-12-22, in the fifth migration and before any use:

- Each release and closing is its own record; before, a second one replaced the reason and person of the first.
- One delivery is of money or in kind, by a method that suits it, so that finance can post it as one payment.
- The estimated value is per unit.
- A delivery is not dated before its allocation. Handovers must therefore be allocated on or before the day.
- The currency is fixed once money was requested.
- The final approver does not record the delivery. The submitter may, so two people are enough for a
  workflow with one step.

## Authors and approval

Until the sixth migration only the submitter was kept from deciding, so an author could approve their own request if a
colleague submitted it (issue #4). Now nobody who started, edited or submitted it, in any round, can decide on it. If
that leaves no approver for a step, give the role to someone else, or withdraw the request and have others write it again.
Edits by code from before that migration are not known to it, and what an author decided before it still counts. What to
do about both is in the [deployment instructions](../assistance.md#requests-from-before-the-sixth-migration).

PostgreSQL does not yet check that an approved request was decided at all. This is
[required before go-live](pre-go-live-requirements.md).

## Limits

- Someone else cannot stand in for an approver; give them the role instead.
- Allocations have no link to a donation or account until Milestone 6.
- No documents, notifications, reports, automatic repetition or pages yet.
- A family and its members can each have a request for the same need. Staff are shown this, but it is not refused.
