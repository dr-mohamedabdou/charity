# Merge decision record: pull request 6

> **Status: the owner accepted all three decisions on 2026-12-28, for merging only.** Prepared by Claude, which also wrote the code, and entered by Claude on the owner's instruction.
> **This is not the instruction to merge**, which has to be given separately.

| | |
|---|---|
| Pull request | [6, Milestone 6: operational finance and financial documents](https://github.com/dr-mohamedabdou/charity/pull/6) |
| Commit | `985f49176a402ea983b4d10c27b8e1d90a547418`, 30 commits, 145 changed files |
| Into | `main` at `699c74baf3e6e8c573e50bce3e0b54dbca74d7c9` |
| Checked on 2026-12-28 | Open, no conflicts, no comments, no reviews on GitHub. The repository has no CI |
| Checklist | `pr6-review-checklist-985f491.md`, a file outside the repository. SHA-256 `f358367198f3a98b0da250b16ca6c6ea3fcc0ee9b3592c74acd72ed3c5f8af3e`. Earlier versions are void |

**This record covers `985f491`, and after it only the commit that adds this record and the matching [requirements for go-live](pre-go-live-requirements.md).** Any other change needs a new decision.

## Decisions of the owner

### Decision 1: merge without a review by a person

**Decision:** no independent developer could be found. The owner proceeds without this review, as an exception for merging pull request 6 only. The reviews listed [below](#evidence) are by AI agents. **They are not a human review and do not replace one.**

**Risk that remains:**

- The code and all its reviews come from the same kind of AI, so they can share the same blind spots. No person has confirmed the design, the code or the guides.
- No review of any kind covers the last two commits, `e157f46` and `985f491`. They change only guides and tests.
- Without CI, every test result comes from development sessions.
- A mistake that nobody found could lead to wrong balances, let one organization see another's data, or make a restore go wrong.

**What limits it:** nothing is deployed by merging, and no real money or real documents may be used. The review by a person stays open as a condition for go-live.

| Owner's decision | Name | Date |
|---|---|---|
| **Accepted**, as written above | `dr-mohamedabdou` (GitHub), owner of the repository | 2026-12-28 |

### Decision 2: merge without answers from an accountant and a lawyer

**Decision:** the 14 questions of section 9 stay unanswered for this merge. All of them are recorded as open in [P3](pre-go-live-requirements.md#p3-answers-from-an-accountant-and-a-lawyer), as ACC-1 to ACC-8 and LAW-1 to LAW-6. None is resolved.

**Merging pull request 6 does not authorize:**

- financial operations with real money;
- relying on scanned receipts as legally sufficient originals (**keep the paper**);
- deployment to production.

These stay blocked until the relevant professional advice is there **and** the owner has reviewed the answers. That alone doesn't lift the other [conditions](#what-still-prohibits-production-use).

| Owner's decision | Name | Date |
|---|---|---|
| **Accepted**, as written above | `dr-mohamedabdou` (GitHub), owner of the repository | 2026-12-28 |

### Decision 3: step 4.5, rights that only the application checks

| | |
|---|---|
| **Now, in `985f491`** | For income, expenses, transfers, opening balances and reversals, only the application checks permission, branch access and account access. With direct SQL as `charity_app`, a transaction was posted in the name of someone without any permission for finance. For payments of assistance and for steps on documents, PostgreSQL checks the rights of the named person too |
| **Required later, not built** | PostgreSQL checks this for ordinary transactions as well, tested independently under the restricted role `charity_app`. See [P2](pre-go-live-requirements.md#p2-rights-for-ordinary-transactions-also-in-postgresql) |

**Decision:** the present state is accepted as a known limitation **for merging**. This is no approval for real money. P2 must be done before financial operations in production.

| Owner's decision | Name | Date |
|---|---|---|
| **Accepted**, as written above | `dr-mohamedabdou` (GitHub), owner of the repository | 2026-12-28 |

## Evidence

**Reviews by separate AI agents.** None found anything Critical or High. Their reports are not in the repository; the commits with the fixes are.

| Reviewed | Medium | Low | What followed |
|---|---|---|---|
| Vouchers and the merge of `main`, up to `5439168` | 2 | 4 | V1 to V6 fixed in `d1eaa2d` |
| 6D.1 and 6D.2, up to `c774994` | 5 | 7 | D-1 to D-8 and D-10 to D-12 fixed in `7877580`; D-9 decided by the owner, built in `d00ba7f` |
| `7877580`, `30a5b51` | 2 | 7 | E-1 to E-9 fixed in `4d311d4` |
| `4d311d4`, `d00ba7f` | 0 | 7 | G-1 to G-7 fixed in `e3075f7` |
| `e3075f7`, `b1c26e6` | 5 | 7 | H-1 to H-12 fixed in `842b10a` |
| `842b10a` | 1 | 9 | J-1 to J-10 fixed in `1543e97` |
| **The whole pull request at `1543e97`** | 0 | 6 | K-1 to K-6, below |
| `34d5d24` | 0 | 6 | L-1 to L-6, below |
| `e157f46`, `985f491` | | | **Not reviewed** |

Both last reviewers found merging acceptable from the code's side, and the module not ready for real money or real documents. Accounts, closing, payments and reports (6B to 6C.2) also had earlier reviews by Claude, with fixes in `67c2062` and `329f19b`.

**The checklist.** No person has worked through it, and no box is ticked. This is what Claude did:

| Section | Status |
|---|---|
| 1 Prepare | Done by Claude on an empty server. The Docker command was not tried |
| 2 Money, 3 Access, 4 SQL | Commands run by Claude at `985f491`, results as expected. 4.5 shows the limitation of decision 3 |
| 5 Receipts | The same, with an imitation of the virus scanner. **Not tried with the real ClamAV** |
| 6 Break it on purpose | All five removed protections were noticed. All 690 tests passed, in six parts on UTF-8 servers. Not run in one piece on UTF-8. An earlier run in one piece, at `34d5d24` on a server without UTF-8, had 4 of 689 fail, because Arabic text could not be stored |
| 7 Read the code | By AI agents only, up to `34d5d24` |
| 8 Read the guides | By AI agents only. An agent tried a restore with invented data at `34d5d24`; nobody has practised the present wording |
| 9 Accountant and lawyer | **Unanswered**, all 14 |
| 10 Decisions of the owner | **Open**, 5 of 6. Decision 3 settles the first, for merging only |
| 11 Findings and conclusion | Empty. **There is no conclusion by a reviewer** |

## Findings and accepted limitations

**Fixed in code or tests:** K-1, K-2, K-5, K-6, L-4. **Corrected in the pull request's description:** K-4.

**Only described in a guide, not enforced by anything:**

| | What remains |
|---|---|
| K-3, L-1, L-2 | The order of steps after a restore, a missing receipt, and files that could not be scanned. Done by hand, not practised as written now |
| L-3 | SQL that posts by hand can block with the application. PostgreSQL then ends one of the two |
| L-5 | Transaction numbers from before the upgrade are checked by a query that someone has to run |
| L-6 | After a restore, the person who first uploaded a receipt could accept it themselves |

**Open since pull request 5.** The owner accepted them for that merge only. They are in `main` already, and merging pull request 6 fixes none of them. Accepting decision 1 also acknowledges this.

| | What remains |
|---|---|
| F1 (Medium) | Direct SQL can approve and deliver without a decision ([P1](pre-go-live-requirements.md#p1-an-approval-needs-decisions-also-in-postgresql)). **With pull request 6 this also reaches payments of assistance** |
| F2 (Medium) | The application pays on doubtful approvals without a warning. Needs a business decision |
| F3 (Medium) | A forgotten server with old code does not record who edits, so an editor could approve |
| F5, N10 (Low) | PostgreSQL does not make sure that edits are recorded, nor that a lowered quantity is saved with its decision (part of P1) |
| F7 (Low) | Some weakenings of the approval code pass the tests |
| F8 (Low) | `migrate:fresh` and `db:wipe` are not blocked |
| F9 (Low) | Installing while the application is in use can block or wait without a limit |
| N3 (Low) | One organization cannot be closed alone |

**Accepted as designed:** a file found infected only by a later scan is blocked, but kept until two people delete it. Two people with the permission can delete evidence before its period is over (see LAW-6).

## Decisions still open

- **Accountant and lawyer:** ACC-1 to ACC-8, LAW-1 to LAW-6.
- **Owner, from section 10:**

| | Question | How it is now |
|---|---|---|
| OWN-1 | Rights for ordinary transactions | Decision 3 above, for merging only. How P2 is met stays open |
| OWN-2 | Who may place holds and set the period? | People with `financial_documents.manage_rules` for the whole organization |
| OWN-3 | What if no period was set? | No document of a posted transaction is ever listed as no longer needed |
| OWN-4 | Can a removed document come back after 30 days? | Only while its transaction is on hold |
| OWN-5 | Does the name of a deleted file stay? | No, it is erased; the rest of the record stays |
| OWN-6 | Who practises a restore on the real servers, and when? | Nobody yet |

- **Owner, from elsewhere:** the business rule for F2, and how to prevent decisions in someone else's name, or accept it in writing (P1, P2).

## What still prohibits production use

**All of these must be met.** Merging meets none of them.

- [ ] P1 and P2 are done, with their evidence.
- [ ] P3 is answered, and the owner has reviewed the answers.
- [ ] A person who did not write the code has reviewed it.
- [ ] OWN-2 to OWN-6 are decided, and F2, F3, F5, F7, F8, F9, N3 and N10 are fixed or accepted for production in writing.
- [ ] The real ClamAV works on the server, with its 3 GiB of memory.
- [ ] Backups of the database, the files, the key and the list exist, and a full restore was practised on the real servers.
- [ ] The owner has authorized the deployment, and separately real money and real documents.

## Recommendation

**The owner can now authorize merging pull request 6**, because all three decisions above are accepted. Known findings of the AI reviews are fixed, described or listed here, none is Critical or High, and merging deploys nothing. This recommendation comes from the author of the code
and does not replace the missing review. If the owner no longer wants to carry the risk of decision 1, the pull request should stay open.

Before merging: the head is `985f491` or adds only this record and the requirements, `main` is still at `699c74b`, and the owner gives the instruction explicitly. Use a regular merge commit, not squash or rebase, so that the commits named here stay.

**Not ready for production, real money or real documents.**
