# Design: approvals and rights enforced by PostgreSQL (P1 and P2)

**Status: design approved by the owner on 2026-12-28, with all recommendations of [section 14](#14-decisions).** Phases 1 and 2 are built:
see [how PostgreSQL knows who is signed in](../iam-architecture.md#how-postgresql-knows-who-is-signed-in) and [who may change access](../iam-architecture.md#who-may-change-access-checked-by-postgresql). Phase 2 is not yet reviewed independently. Each later phase needs the owner's go-ahead.
"Now" means `main` at `1ff5e0d9bab07f76d9ccf6e5d4c310763d99a3e4`.
Production, real money and relying on scans instead of paper originals stay prohibited.

"Direct SQL" means SQL that runs as `charity_app`, the database account of the application, without going through the application's code.

## 1. Summary

**The core problem is that PostgreSQL believes whatever name it is given.** Checking the rights of a *named* person is not enough: direct SQL would simply name someone who has them. It could also give anyone a role first. So P1 and P2 need a common foundation.

| Part | What it adds |
|---|---|
| **Foundation A: proof of sign-in** | Each sign-in gets a random secret. PostgreSQL stores only its hash, in a table that `charity_app` can neither read nor write. A change counts only for the person whose secret is presented |
| **Foundation B: rights cannot be given away by SQL** | PostgreSQL checks who changes users, passwords, roles, branch access, workflows and account assignments |
| **P1** | PostgreSQL checks every step of an approval, and what follows from it |
| **P2** | PostgreSQL checks permission, branch and account for every financial change |

**What would remain possible:** someone who takes over the whole web server could still act for anyone, and whoever runs SQL inside a signed-in person's request can act as that person. Section 9 has the details, and the owner accepted this with decision 2.

**Order:** foundation A, foundation B, P1, P2, then an independent review. Each is a change of its own, with the owner's approval in between.

## 2. What is there now

From reading the migrations and services on `main`, and from direct SQL as `charity_app` on a throwaway database with invented data.

### What PostgreSQL already enforces

- Rows of the organization that is set, and no other. `charity_app` can set any organization, though.
- Decisions only for the current step, once per step and per person, and not by a recorded author.
- Submitted content, published workflows, recorded decisions and posted transactions do not change.
- Never more allocated than approved, or delivered than allocated. Totals are kept by triggers.
- Whoever gave the final approval does not record the delivery.
- Balances, closed days, transaction numbers, and two people for everything but income and payments of assistance.
- A delivery of money and its payment match. The rights of the *named* payer are checked, and so are those of the people named in steps on documents.

### What direct SQL could do

Each of these was tried and **accepted**, then rolled back.

| | Accepted by PostgreSQL | Part |
|---|---|---|
| G1 | A request under a two-step workflow became approved, allocated, delivered **and paid (200.00) with no decision at all** | P1 |
| G2 | A decision in the name of the accountant, who does not have the step's role, dated 2020 | P1 |
| G3 | An approved request set to `in_review`, `returned`, `rejected`, `withdrawn` or `completed`, with nothing delivered | P1 |
| G4 | The priority of a request changed without saying who did it | P1 |
| G5 | An allocation in the name of someone who may not allocate | P1 |
| G6 | An expense recorded and posted by two people without the rights, also with an inactive one posting | P2 |
| G7 | A posted opening balance reversed by people without the rights | P2 |
| G8 | Someone else's draft edited or cancelled | P2 |
| G9 | Books closed, an account's name and number changed without a record, and a person assigned to a cashbox by themselves | P2 |
| G10 | `posted_at` set to 2020. The application's clock is believed | P2 |
| G11 | The administrator role given to a researcher; access to the whole organization and a new password set | B |
| G12 | A one-step workflow published for the request's own type of support | B |
| G13 | Password hashes of **another organization** read | A |

G8, G9, G10 and G13 were not named in the requirements before this design. The other known gaps of P1, such as a workflow of another type or changed quantities, were shown in earlier reviews. They follow from the same code, which has not changed.

## 3. The life of an approval

"Evidence" is the row that must exist first. The application already writes in this order, so checks can run at once.

| Step | From → to | Evidence | Checked today only by the application | Proposed in PostgreSQL |
|---|---|---|---|---|
| **Start, edit** | → `draft` | Open revision, editor | Permission, branch, recording the editor | PostgreSQL records the signed-in editor itself |
| **Submit** | `draft`, `returned` → `in_review` | Submitted revision, round | Right to submit, items present, workflow of this type, first step, eligibility | All of it. Eligibility: decision 5 |
| **Approve a step** | Stays, next step | Decision `approve` | Role of the step, permission, present branch, next step in order | All of it. PostgreSQL sets the time |
| **Lower a quantity** | Stays | Row saved with the decision | Saved together, starts from what was left | Same transaction, same round, right starting amount |
| **Last approval** | `in_review` → `approved` | An approval of every step | Every step, and the approved quantities | All of it, and an approved item for every requested one |
| **Reject** | `in_review` → `rejected` | Decision `reject` | That there is such a decision | Required. Stays final, as now |
| **Return** | `in_review` → `returned` | Decision `return`, copied revision | That there is one, and the copy is the same | Required. A copy with other content makes its author an editor |
| **Withdraw** | `draft`, `in_review`, `returned` → `withdrawn` | Cancelled round, if any | Right to submit | Required. Never from `approved` |
| **Allocate, release** | Stays `approved` | Allocation, release | Permission, branch, no refusal of eligibility since | Rights, and a **complete approval**, not only the status |
| **Deliver, pay** | Stays `approved` | Delivery, payment | Right to record deliveries of goods; who is really acting | The same, for the person signed in |
| **Complete** | `approved` → `completed` | Everything approved was delivered | That it is everything | PostgreSQL compares the totals |
| **Close** | `approved` → `closed` | Closing record | Permission | Rights of the person signed in |
| **Reverse** | `completed`, `closed` → `approved` | A reversed delivery | That a delivery is reversed with it | PostgreSQL reopens the request itself when a delivery is reversed. No other way back |

All other changes of status are refused.

## 4. Proving who is signed in

### Why a plain variable is not enough

The application could set a variable such as `app.current_user_id`. Direct SQL can set it as well, so **it proves nothing**. The same is true of a permission list sent by the application. PostgreSQL must therefore look up permissions itself, and the identity must depend on something that direct SQL cannot know.

| Option | Direct SQL can | Verdict |
|---|---|---|
| Name the person in each row (today) | Name anyone | Not enough |
| A plain variable | Set it to anyone | Not enough |
| A name signed by the application | Not forge it, without the key | Works. But the key is on the web server and in the database with its backups; whoever has it is everyone, for ever |
| **A secret for each sign-in** | Not guess one; only its hash is stored | **Recommended.** Can be ended at once, and backups hold nothing usable |
| A database account for each user | Not become another, without their password | Doesn't fit the shared connection; thousands of accounts |
| A personal key that confirms each decision (passkey) | Nothing, even from a stolen web server, if checked elsewhere | Strongest, but needs a separate service. Possible later |

### How it would work

1. **Sign-in.** A new database account, `charity_auth`, is used only by the sign-in code. It can call a few narrow functions and read no table. After the password was checked, it opens a sign-in; PostgreSQL stores the SHA-256 hash, the person and an end time in `user_sign_ins`.
2. **The secret** (256 random bits) stays in the server-side session. It never goes to the browser.
3. **Each request.** After `auth`, a new middleware sets it for the current transaction only: `set_config('app.sign_in', ?, true)`.
4. **Each check** calls `current_actor()`. It hashes the variable, finds the sign-in, and returns the person only if the sign-in belongs to the organization that is set, has not ended, and the person is active. Otherwise it returns nobody, and the change is refused.
5. **Every row that names who acted** must name `current_actor()`.
6. **Signing out, a new password or deactivation** ends the sign-ins concerned.

So the variable carries a secret, not a claim. Setting it to a user's ID gives nobody any rights.

**Tried in a small prototype** on the throwaway database:

| Attempt as `charity_app` | Result |
|---|---|
| Name the accountant without a sign-in, or set the variable to the accountant's ID | Refused |
| Signed in as researcher, name the accountant | Refused |
| Signed in as researcher, post as themselves | Refused: no right |
| Signed in as accountant | Posted |
| The same secret with another organization set | Nobody |
| Read `user_sign_ins`, or open a sign-in | Permission denied |
| Read-only reports | Work, because nothing is written |

**Details that matter:**

- The secret must be sent as a bound parameter. Another session of `charity_app` then saw only `$1` in `pg_stat_activity`. PostgreSQL's own log must not record parameters either.
- **Passwords** move to a table that `charity_app` cannot read (G13). It sets one only through a function that checks the signed-in person's right. PHP keeps checking passwords, because PostgreSQL's `pgcrypto` does not accept the format PHP uses.
- `auth.session` now compares password hashes to end old sessions. The end of the sign-in replaces that.
- Work without a person, such as cleaning up documents, gets no general exception. The scanner keeps its own account.

## 5. How PostgreSQL would enforce it

### Check, rather than move the logic into the database

| Approach | Judgement |
|---|---|
| **Triggers and row rules that check each change** | **Recommended.** Same style as finance today. The application keeps its writes and clear messages. Checks run with `charity_app`'s own rights, so a mistake in them gives no extra power |
| Functions that do all the work, with direct writing taken away | Smaller surface for writing, but most of the approval code is rewritten in SQL, and each such function runs with the owner's power |

Two things are better **done by PostgreSQL itself** than checked: recording editors, and reopening a request after a reversal.

### Rules for the checks

- **At once** for each step; **again at the end of the transaction** that request, round, decisions and approved items agree. This catches a half-finished change.
- **Refuse when something cannot be seen**, for example because another organization was set before saving. This follows the present finance checks.
- **Times come from PostgreSQL**: decision, posting, cancelling, reversal. `approval_actions.created_at` needs microseconds, so that "in the same transaction" can be checked.
- **They bind the application's account.** Migrations and the documented repair steps run as `charity_owner` and stay possible. This is decided by `session_user`, because `current_user` changes inside functions with the owner's rights.
- **Functions with the owner's rights** (`SECURITY DEFINER`) only where needed: `current_actor()`, signing in, setting a password, recording editors, reopening. Each has a fixed `search_path`, no dynamic SQL, and `EXECUTE` for one account only.

### Foundation B: what the rights rest on

The rules are those of the application today: nobody gives more than they have, or changes their own access.

| Changed | Who may, checked by PostgreSQL |
|---|---|
| Users, passwords, active or not | The matching `users.` permission, and the actor's own access covers the other person's |
| Roles of a person | `roles.assign`, not one's own, and all permissions of the role are held |
| Roles and their permissions | `roles.manage`, access to the whole organization, and only permissions one holds |
| Branch access, access to everything | `branches.assign`, not one's own, only branches one has |
| Approval workflows | `approval_workflows.manage`, whole organization |
| Whether a type of support needs eligibility | `assistance_types.manage` |
| Branch of a family or beneficiary | The permission for it, in both branches |
| Assignments to accounts | `financial_accounts.manage`, in the account's branch |

Each change of access is also recorded in a table that can only be added to. Today it is only in a log file that is deleted after 90 days.

### P2: rights for money

An account counts as open to someone if they have the permission **in its branch**, and are **assigned to it** or have `financial_accounts.oversee`. An account of the whole organization needs access to the whole organization. The existing functions `user_may` and `may_reach_transaction` already work this way.

| Action | Permission | Accounts | Also |
|---|---|---|---|
| Record income or an expense | `record_income`, `record_expense` | The one used | Recorder is the person signed in |
| Record a transfer | `financial_transfers.record` | **Both** | |
| Record an opening balance | `financial_accounts.manage` | The one used, without assignment | |
| Record a reversal | `financial_transactions.reverse` | Those of the original **and** of the reversal | |
| Edit a draft | As for recording | Before **and** after the edit | Only its recorder |
| Cancel a draft | As for recording, or `post` | All | |
| **Post** | `financial_transactions.post` | **All** | Two people, as now |
| Pay or take back assistance | As now | As now | Person signed in, complete approval |
| Close or reopen books, start finance | `financial_periods.close` | | Whole organization |
| Accounts and categories | `financial_accounts.manage`, `financial_categories.manage` | In their branch | A change needs its record |
| Steps on documents | As now | As now | Person signed in |

## 6. Security matrix

Against direct SQL. **App** means only the application checks it.

| Protection | Now | Proposed |
|---|---|---|
| The person named is really signed in | No | **Yes** |
| Rights cannot be given by SQL | App | **Yes** |
| Every step approved, in order, right workflow | App | **Yes** |
| Right role, permission and branch for each decision | App | **Yes** |
| Approved quantity is what the decisions left | App | **Yes** |
| Every editor recorded | App | **Yes**, by PostgreSQL itself |
| Only allowed changes of status | Partly | **Yes** |
| No assistance paid without a complete approval | App | **Yes** |
| Rights for payments of assistance | Yes, of the named person | **Yes**, of the person signed in |
| Rights for ordinary transactions | App | **Yes** |
| Rights to close books, start finance, manage accounts | App | **Yes** |
| Two people | Two *names* | **Two sign-ins** |
| Times of decisions and postings | App | **Yes** |
| Balances, closed days, immutability, numbers | Yes | Unchanged |
| Password hashes unreadable | No | **Yes** |
| *Reading* other data of any organization | No | **No, not part of P1 or P2** (decision 7) |
| Whole web server, owner account or administrator of the database taken over | No | **No** |

## 7. Threats

| | Attacker | Now | Proposed | What remains |
|---|---|---|---|---|
| T1 | Mistake in new code | Can skip approvals | Refused | Mistakes in the database rules themselves |
| T2 | SQL injection, not signed in | Everything in section 2 | No changes to approvals, money or access | Reading; changing other records, such as names of beneficiaries; blocking others with locks |
| T3 | SQL injection by a signed-in person | The same | Only what that person may do anyway | As T2 |
| T4 | SQL injection that runs in someone else's request | The same | Acts as that person, and can copy their secret until the sign-in ends | A second person is still needed |
| T5 | Stolen password of `charity_app` | Everything | As T2 | As T2 |
| T6 | Old server with old code | Edits not recorded (F3) | Its changes are refused, because it presents no sign-in | |
| T7 | Dishonest administrator | Can create a helper account with rights and use it as the second person | **The same.** It is recorded for good | Decision 4 |
| T8 | Whole web server taken over | Everything | Can still sign in as anyone, using the password of `charity_auth` | Decision 2 |
| T9 | Stolen owner password | Everything | Everything | Keep it off web servers, as the setup guide says |

Known tricks to be tested: setting another organization before saving; postponing checks; a sign-in that ended a moment ago; two decisions at once; adding a lowered quantity later; changing one's own role within the same transaction.

## 8. Concurrency and locks

- **Order:** family or beneficiary, request, round, allocations, then for money the closing lock, accounts by ID, and the transaction number. This is the application's order today, and the triggers must keep to it.
- A decision locks its round, so two people cannot decide the same step at once.
- `READ COMMITTED` is required for approvals, as it already is for finance. A check that waited then sees what others saved.
- **Rights count when the change is made.** If a role is taken away a moment later, the change stands. If the removal was saved first, the change is refused.
- A sign-in that ends during a request does not undo what was already checked in it. What is checked later in it is refused.
- Direct SQL that takes locks in another order can still block the application until PostgreSQL ends one of them.

**Speed, measured** on a small database: about 0.01 ms for `current_actor()` and 0.02 ms for one check of a right. A posting needs perhaps 6 to 12. It should be well under a millisecond, but this must be measured again with a realistic amount of data. Lists and reports do not use these checks.

## 9. What this cannot prevent

- **T8 and T9.** PostgreSQL cannot tell a taken-over web server from a real one. Two-person rules then no longer help either.
- A person who gives away their password, or two people who agree to cheat.
- Reading. P1 and P2 are about changes.
- Wrong but permitted decisions.

## 10. Existing data and migration

Real assistance data may already exist. **No migration may delete it or correct it silently.**

### Compatibility

| | Effect |
|---|---|
| Everyone signs in again once | Old sessions have no secret |
| Earlier decisions, postings and times | Stay as they are. The new rules check new changes |
| Requests that already contradict the rules | Listed for each organization, see below |
| Who edited requests before the editor table | Cannot be found out by a migration. The present guide with the log files stays |
| Existing tests | They call services directly for many people, so their shared helpers need a test sign-in. No check may be weakened for that |
| Documented repair steps and restore | Run as owner and stay possible, but must be tried again |
| Published migrations | Unchanged. New ones are added |

**Requests in doubt.** For each, the list says what is wrong: a missing decision, a wrong workflow, a decision by an author, quantities that do not match, or a status that fits neither round nor deliveries. Missing *roles* at the time cannot be proven afterwards, because old role changes are only in log files. Decision 3 is what may still happen with such requests.

### Order of installing

1. **Try it on a copy** of the real data. Get the list of requests in doubt.
2. **Add only:** the account `charity_auth`, tables and functions. Nothing is refused yet, and the old code still works.
3. **New application code.** It presents sign-ins. Check that no old server is left.
4. **Close the application, back up, switch on the rules**, record the requests in doubt, test, and open again. Set a `lock_timeout`, so that waiting for a lock ends with an error instead of blocking (F9).
5. **Later:** remove the old password column. Only then can `charity_app` no longer read password hashes (G13).

### Going back

| Situation | What to do |
|---|---|
| Problem after step 2 or 3 | Go back to the old code. The additions do no harm |
| Problem after step 4 | **First** switch off the rules, **then** the old code. The other way round, the old code can change nothing. New records stay |
| Rules switched off | All gaps of section 2 are open again. Write it down. Real money stays blocked, or is blocked again |
| After step 5 | Passwords must be copied back first. That is why this step comes last |
| Restoring a backup | Create `charity_auth` first, leave out the rows of `user_sign_ins`, and end every sign-in. The guide for restoring has to be extended and practised |

## 11. Tests and independent review

**All attacks run as `charity_app` with real PostgreSQL 16**, never as owner or superuser.

- **Each gap G1 to G13**, first shown on the old code and then refused.
- **Every pair of statuses**, allowed and not allowed: 8 × 8.
- **Every financial action × each missing piece:** permission, branch, assignment, active user, active role, sign-in. For transfers, each of the two accounts.
- **Sign-ins:** none, guessed, ended, expired, of another organization, of an inactive person, and named for someone else.
- **Rights:** giving oneself a role, giving more than one has, changing one's own access, setting someone's password, publishing a workflow.
- **The tricks of section 7**, and what each account may read, write and call.
- **Two at once:** same step, decision while a family moves, role removed during a decision, workflow replaced during a review, delivery against closing, opposite transfers.
- **Everything that works today still works**, through HTTP with real sign-ins: all 690 present tests and new complete runs.
- **Migration** with invented contradicting data, going back, and restoring.
- **Each protection removed once:** at least one test must then fail.

**Independent review**

1. After each phase, a separate AI reviewer that did not write it, told to break it with direct SQL.
2. Before go-live, **a person who knows PostgreSQL security**. The waiver for pull request 6 does not cover this: P1 and P2 require a review by someone who did not write the change, and the decision record requires a person before production.
3. Nothing is marked done while evidence is missing.

## 12. Phases

| Phase | Contains | Needs | Done when |
|---|---|---|---|
| **0** | The decisions below | | Approved on 2026-12-28 |
| **1. Sign-ins** | `charity_auth`, `user_sign_ins`, `current_actor()`, separate passwords, middleware, test helpers | 0 | Forged identities are nobody. Still no new refusals for finance or approvals |
| **2. Access** | Foundation B, record of access changes | 1 | G11 and G12 are refused |
| **3. P1** | Rounds, decisions, statuses, quantities, editors, requests in doubt | 1, 2 | G1 to G5 are refused, and all evidence for P1 exists |
| **4. P2** | All rows of the table in section 5 | 1, 2 | G6 to G10 are refused, and all evidence for P2 exists |
| **5. Operation** | Guides for installing and restoring, practice, review by a person | 3, 4 | The owner accepts the evidence |

Phases 3 and 4 do not depend on each other, except that a payment then also checks the complete approval. P1 comes first, because G1 is the most serious gap. Each phase gets its own branch and pull request, and the owner decides before each one.

**Until phases 3 and 4 are both done, neither P1 nor P2 may be called done.** Milestone 7 stays after them.

## 13. Risks

| Risk | What limits it |
|---|---|
| A rule is stricter than the application and blocks real work | Rules taken from the present code, complete runs through HTTP, trial on a copy of the data |
| A mistake in signing in locks everyone out | Phase 1 is separate and can be undone; the owner's console command still creates an administrator |
| The same rule exists twice and drifts apart | Tests that compare the answers of PHP and PostgreSQL for many cases |
| More owner-level functions | Few, short, listed, and reviewed one by one |
| Deadlocks | One fixed order, and tests with two at once |
| False sense of security | Section 9 stays in the requirements |

### What phases 1 and 2 leave for later

- Phase 2 removes the old password column (step 5 of section 10) together with the rules, not later: with the column, direct SQL could still set a password. Going back copies the passwords back first.
- Types of support are protected as a whole, not only whether they need eligibility, because the application has one permission for them.
- Who belongs to a family, and for whom a request is made, decide about approvals as well. They follow in phase 3. Financial accounts follow in phase 4.
- The owner's role is bound by neither the rules nor the record of changes. Until there are screens for users and roles, they are managed with it.
- A password is no longer stored again with a higher `BCRYPT_ROUNDS` when someone signs in, because that would end the sign-ins of that person.

## 14. Decisions

**Approved as recommended on 2026-12-28.** The alternatives were not chosen.

| | Question | Approved | Alternative, not chosen |
|---|---|---|---|
| **1** | How does PostgreSQL know who acts? | A secret for each sign-in, with the new account `charity_auth` (section 4) | A signed name: no new sign-in table, but a permanent key to protect |
| **2** | Is it accepted in writing that a completely taken-over web server can still act for anyone? | Yes, for these phases. Consider passkeys for large payments later | Require a separate signing service before go-live: safer, much more work |
| **3** | What may happen with requests whose approval is in doubt? | **A new rule:** nothing more is allocated or delivered on them. They can be reversed and closed, and what is still needed is written as a new request. This settles F2 for the doubts that PostgreSQL can detect | Only list them, as now |
| **4** | Must a second person confirm new rights, so that one administrator cannot create a helper? | Not now, because small charities may have one administrator. Record every change of access for good | A second person for rights to approve and to post: safer, but a new rule that can block a small charity |
| **5** | Should PostgreSQL also check eligibility when a request is submitted, finally approved and allocated or delivered? | Yes, the same rules as the application today | Leave it to the application, and write that down as a limit |
| **6** | How long does a sign-in last at most? | 12 hours, besides the present 120 minutes without activity | Another limit |
| **7** | Should *reading* also depend on the sign-in, so that direct SQL cannot read other organizations? | Yes, but as a separate requirement (P4) with its own design. It touches every table | Include it here: larger and slower to finish |
| **8** | May P2 cover more than recording and posting: editing, cancelling, closing books, starting finance, accounts and assignments? | Yes. Otherwise these remain ways around it | Only what P2 says today |

Decision 3 changes a present rule, and decision 6 adds a new limit. Everything else enforces rules that the application already has.
