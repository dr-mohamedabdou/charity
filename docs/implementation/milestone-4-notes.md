# Milestone 4 notes

The rules are in [social-assessments.md](../social-assessments.md). This records the decisions behind them, approved
2026-12-22.

| Question | Decision |
|---|---|
| Can a family member be assessed individually? | Yes, any beneficiary can be a subject |
| What is eligibility decided for? | A type of support; a minimal `assistance_types` table was added now |
| Several classifications at once? | One current classification per category |
| Who sees the history after a family moves? | The family's present branch |
| Is there an approval step for assessments? | No, only completion |

## Choices made while building

- Unanswered criteria are stored as empty rows when a draft starts. The rows are what fixes the set of questions.
- The branch comes from a trigger rather than the foreign keys used for memberships. Those keep an *active* membership
  in step with the family; these records must keep the branch where they were made.
- Classification periods, like memberships, have no overlap constraint in PostgreSQL. The service checks dates.
- A current individual classification or decision is not ended when the person joins a family.

## Changes after review

A second migration keeps the type of support's name with each eligibility decision, refuses self-corrections and
numbers below 1, fixes where the branch function looks up tables, and adds indexes for the list filters. Decisions
made before it get the type's name at the time of the migration.

## Limits

- Classifications and eligibility decisions cannot be entered with a date before a later one of the same kind, which
  matters for a later import. Assessments can be entered in any order.
- Scores of assessments completed under different criterion versions may not be comparable.
- Completing an assessment does not need a second person.
