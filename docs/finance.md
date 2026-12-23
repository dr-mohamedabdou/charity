# Operational finance

Cashboxes, bank accounts and e-wallets, and the money that enters, leaves or moves between them. This is not
double-entry bookkeeping: there is no ledger, chart of accounts, budget or bank connection. The decisions behind it are in
the [Milestone 6 notes](implementation/milestone-6-notes.md).

> **Not ready for real money.** Built: accounts, income, expenses, transfers, reversals (6A and 6B), closing of books, setup
> and payments of assistance (6C.0 and 6C.1). Still missing: reports (6C.2) and documents (6D), and an independent review.

## Accounts

- An account belongs to a branch, or to the whole organization. It is a `cashbox`, `bank` or `e_wallet`.
- Its type, code, branch and currency are permanent. The currency is always the organization's.
- A cashbox or e-wallet never goes below zero. A bank account may, if `allows_overdraft` is on.
- An account is deactivated only when it is empty and has no drafts, and always with a reason. It is never deleted.
- Creation, changes and changes of status stay visible under `/events`.

**Balances are never stored.** They are the sum of what was posted, so they cannot disagree with the transactions.

## Who can use an account

Reaching the branch is not enough. A user needs the permission, the branch, **and** one of these:

- an assignment to the account, which an account manager gives and ends;
- `financial_accounts.oversee`, which opens every account in the user's branches.

`financial_accounts.manage` alone lets someone set accounts up without seeing balances or transactions. One assigned person
at a time can be the custodian, who answers for the money; assignments that ended stay on record. An organization-wide
account needs organization-wide access as well.

The gate checks all of this itself for a record that implements `LimitedAccess`, so a route cannot forget it. Lists must
use `limitToBranches(...)` and `openTo(...)`.

## Transactions

| Type | Money leaves | Money enters | Also needs |
|---|---|---|---|
| `income` | | account | category, method |
| `expense` | account | | category, method |
| `transfer` | account | another account | |
| `opening_balance` | only if overdrawn | account | |

`draft` → `posted`, or `draft` → `cancelled`. Only posted transactions count and have a number. Numbers run on without gaps
for the whole organization. Drafts are never deleted.

- **Transfers are one row** holding both accounts, so one side can never change without the other. Whoever records or posts a
  transfer must be able to use both accounts.
- Only the person who recorded a draft can edit it; someone else can cancel it.
- **Someone else must post it.** The only exception is income, which the person at the counter may record and post alone.
- Posting names the draft's `version`, so nobody posts something they have not seen.
- **A posted transaction never changes.** Mistakes are [reversed](#reversals).
- An account has one opening balance, and nothing is dated before it. Without one, an account starts at zero.
- Dates are never in the future, in the organization's time zone.
- The method must suit the account: `cash` for a cashbox, `e_wallet` for an e-wallet, `bank_transfer`, `cheque` or `other`
  for a bank. A cheque counts as received or paid on the date recorded; clearing is not followed.
- For an account of the whole organization, `branch_id` says which branch the income or expense is for, and must be sent
  even if null. For a branch's account it is always that branch.
- `client_reference` is a UUID made by the client. Sending the same one twice saves one transaction. `reference` is free
  text, such as the number on a receipt, and may repeat.
- Names of payers and payees belong in `counterparty_name`, which has its own permission, not in the description.

## Reversals

A reversal is a new transaction of the same type, amount, category and branch in the opposite direction, linked to the
original. The original is not touched; `is_reversed` is worked out.

| `kind` | Meaning | Date | Account |
|---|---|---|---|
| `correction` | It was recorded wrongly | The original's | The original's |
| `refund` | The money really came back | The day it did | The original's, or another of the same branch or the organization |

- Always the full amount, once, and with a reason. To correct a transaction, reverse it and record the right one.
- A reversal is a draft that **someone else posts**, even for income. It cannot be edited, only cancelled and recorded again.
- A reversal cannot be reversed. Transfers and opening balances can only be corrected, not refunded.
- It cannot take out money that is no longer there. If the wrong amount was too low, record the right one first.
- **A wrong opening balance:** record its reversal and the right opening balance as drafts, then post the new one with
  `with_reversal_id`. Both are posted together or not at all, which also works after some of the money was spent.
- If the original's day is closed by now, a correction is dated on the first open day.

## Closing the books

Closing protects every day up to and including `closed_through`, for all accounts and branches. Nothing can be recorded or
posted with a date in closed books, so the balances of those days no longer change.

- Only past days can be closed. Today stays open, so there is always a day for corrections.
- Opening the books again, from any day or completely, needs a reason. Every closing and reopening stays on record.
- **Drafts:** one dated in the closed period can no longer be posted. Closing is refused until the number of such drafts is
  sent as `pending_drafts`, so nobody closes without knowing. Their recorders can then change the date or cancel them; a
  draft reversal is cancelled and recorded again.
- Replacing an opening balance that lies in closed books means opening them first, because it must stay before all other
  transactions.
- Accounts, assignments and categories can still be changed. Renaming a category renames it for the past as well.

## Setup

An organization uses finance only after `POST /financial-setup`, once and for good. Until then deliveries work as before,
and **nothing is posted**: accounts, categories and drafts can be prepared. The only exception is a correction of a transaction
that an earlier version posted, still by two people, because otherwise a mistake could prevent every setup.

1. Create the accounts and categories, and assign people.
2. Record every delivery of money that was made before the start.
3. Set up with `starts_on`, today at the latest, `assistance_category_id` (an expense) and `refund_category_id` (income).
4. Have a second person post the opening balances, dated on or after the start.

**The opening balance is what the account held when that day began, less cheques and transfers from before the start that had
not left it yet.** A bank statement still includes those. An amount counted later in the day does not fit, because that day's
own transactions would count twice.

- **Deliveries before the start stay as they are.** No payment is ever made for them, because the money counted afterwards
  already lacks what was given out. `payment_status` is `not_recorded`.
- The books are closed through the day before, and can never be opened further back.
- It is refused if money was delivered on or after the start (choose a later one), or if transactions were posted before it,
  except mistakes that were corrected before it as well. Those do not prevent an opening balance either. Drafts before the start are confirmed with `pending_drafts`.
- The two categories cannot be deactivated afterwards. Only deliveries use the one for assistance; expenses entered by hand need
  another, so that the same assistance is not paid twice.
- A delivery from before the start that was forgotten cannot be added. A wrong one can be [recorded again](#mistakes-from-before-the-start).

## Payments of assistance

Approval, allocation, delivery and payment stay four things. **A delivery of money and its payment are saved together or not
at all**: one posted expense with the amount, date, method and branch of the delivery. There is no other way to pay one.

- `POST /assistance-requests/{id}/distributions` needs an `account_id`. Each part of an allocation, and each account, is a
  delivery of its own.
- The account belongs to the branch of the delivery or to the organization, and suits the method: `cash` a cashbox,
  `e_wallet` an e-wallet; `bank_transfer`, `cheque` and `other` a bank.
- Goods are never paid here. Neither are vouchers for money: record the expense, in another category,
  when they are bought or settled. Handing one out still needs `financial_transactions.record_expense` in the branch.
- A cheque needs its number, in `payment_reference`, before the setup as well.
- The date must be in open books, for vouchers too. Goods do not depend on the books.
- The person who delivers needs `assistance_distributions.record`, and `financial_transactions.record_expense` for the account.
  They post the payment themselves; the second person is the final approver, who cannot deliver.

**Reversing a delivery of money** is done by someone other than its recorder, with `assistance_distributions.reverse` and
`financial_transactions.reverse`, and says a `kind`:

| `kind` | Date | Account |
|---|---|---|
| `correction` | The delivery's, or the first open day | The one that paid |
| `refund` | `returned_on` | The one that paid, or another with `account_id` |

- Always in full. If part of the money came back, reverse the delivery and record the part that was kept.
- **A cheque that bounces or is cancelled** is a `refund`, on the day the money is the organization's again. That is also right for
  a cheque from before the start, because the opening balance already lacks it.
- For a delivery made before the start, a `correction` moves no money. A `refund` needs an `account_id` and is recorded as income,
  unless `returned_on` is before the start: the opening balances hold that money, so it names no account and moves nothing.
  If only a part came back, record it as ordinary income instead.
- The payment itself cannot be reversed, edited or cancelled under `/financial-transactions`.
- Money taken from the wrong account is moved with a transfer.

### Mistakes from before the start

A reversed delivery of money from before the start is recorded again by naming it in `replaces_distribution_id`. It belongs to the
same request, is dated before the start too, is never larger than what was recorded at first, and pays nothing. Each delivery is
replaced once; if the replacement is wrong as well, reverse and replace that one. Do this before releasing the allocation, because
a new allocation is too late for the old date.

**If it had been reversed as a `refund` that did not happen**, recording it again also corrects that income, both or neither. This
is the only way to undo a refund. It needs `assistance_distributions.record`, `financial_transactions.reverse` and the account, and
someone other than who recorded the refund. The income stays and a linked correction undoes it, dated like the income or on the
first open day. It is refused if the account no longer holds the money. If part of the money did come back, replace the delivery
with what was kept, and record that part as ordinary income.

Finance sees the number of the request, never the recipient or reasons. Assistance sees `payment_status`: `paid`, `returned`,
`no_payment` (goods and vouchers) or `not_recorded`, never the account or its balance.

## Permissions

| Permission | Allows |
|---|---|
| `financial_accounts.view` | See one's accounts, without balances; account numbers are shortened |
| `financial_accounts.view_balances` | See balances and the number of drafts |
| `financial_accounts.manage` | Set accounts up, assign people, record opening balances; shows full account numbers |
| `financial_accounts.oversee` | Reach every account in one's branches without an assignment |
| `financial_categories.manage` | Manage categories; also needs organization-wide access |
| `financial_transactions.view` | See the transactions of one's accounts |
| `financial_transactions.view_sensitive` | See names of payers and payees, and reasons for reversals |
| `financial_transactions.record_income` | Record income |
| `financial_transactions.record_expense` | Record expenses |
| `financial_transfers.record` | Record transfers between accounts one can use |
| `financial_transactions.reverse` | Record reversals |
| `financial_periods.close` | Set finance up, close the books and open them again; also needs organization-wide access |
| `financial_transactions.post` | Post what others recorded, or cancel it; also one's own income |

Holding all of them does not help one person: PostgreSQL refuses to post an expense, transfer, opening balance or reversal
for whoever recorded it, except for a delivery of assistance. People who post usually need `view_sensitive` too, to read the reason for a reversal.

No permission for families, assistance or approvals opens any of this. The reserved codes `finance.view` and
`finance.manage` were never used and have been retired. Databases that were already seeded keep them, without effect.

## Enforced by PostgreSQL

Besides row-level security, forced on all seven tables:

| Rule | How |
|---|---|
| References stay in the tenant; accounts have the transaction's and the organization's currency | Composite foreign keys |
| Each type has the right accounts and category; a transfer has both sides in one row | Check constraint, foreign key |
| A reversal has the type, amount and currency of its original | Composite foreign key |
| It has the original's category and branch, the opposite accounts, and no earlier date; only posted originals that are not reversals | Trigger |
| One reversal per transaction, not counting cancelled drafts | Partial unique index |
| The same submission is saved once | Unique key |
| Amounts are positive numbers | Check constraint |
| What is recorded starts as a draft; posted and cancelled transactions never change | Column privileges, policy |
| Nothing is edited in the act of posting | Trigger |
| Only income, and not its reversal, and what belongs to a delivery may be posted by whoever recorded it | Check constraint |
| No overspending, one opening balance and nothing before it, active accounts only | Trigger that locks the accounts. It can wait until two postings are both done, but never be skipped |
| An account ends only when empty and without drafts | Trigger |
| Nothing is posted in closed books; a posting and a closing wait for each other | Trigger with a shared lock |
| Posting, closing and ending an account are refused at any isolation level but `READ COMMITTED`, at which the checks above are certain | Trigger |
| Only past days are closed; opening again has a reason; no closing is changed or deleted | Trigger, column privileges |
| A delivery of money and its payment match and are reversed together; nothing else is linked to a payment | Triggers at the end of the transaction, unique index |
| Whoever pays or takes back is active and has the permissions, branch and account; the same for handing out vouchers, without an account | Triggers |
| Only a reversed delivery from before the start is replaced, once, in its request, and by nothing larger | Triggers, unique index, foreign key |
| Income from a refund is corrected only together with a replacement, and by someone else | Trigger at the end of the transaction |
| Before the setup only corrections are posted; after it only deliveries use the category of assistance | Trigger with a shared lock |
| Someone else reverses a delivery of money, and says why | Trigger |
| One setup, after closing the days before; no unpaid deliveries after or transactions before it; these days stay closed | Unique key, triggers |
| A setup or closing and a delivery of money or a posting wait for each other | Shared and exclusive lock |
| Income and expenses of a branch's account belong to that branch | Trigger |
| One current assignment per person and one custodian per account | Partial unique indexes |

PostgreSQL does not know who is signed in. For payments of assistance it checks the rights of the person the application
names; all other permissions and assignments are enforced by the application, like all access within a tenant.

## Routes

| Route | Permission |
|---|---|
| `GET /financial-accounts`, `GET /financial-accounts/{id}` | `financial_accounts.view` |
| `POST /financial-accounts`, `PATCH /financial-accounts/{id}` | `financial_accounts.manage` |
| `POST /financial-accounts/{id}/deactivate`, `/reactivate` | `financial_accounts.manage` |
| `GET /financial-accounts/{id}/events` | `financial_accounts.manage` |
| `GET`, `POST /financial-accounts/{id}/assignments`, `POST /financial-account-assignments/{id}/end` | `financial_accounts.manage` |
| `POST /financial-accounts/{id}/opening-balance` | `financial_accounts.manage` |
| `GET /financial-categories` | `financial_transactions.view`, `.record_income`, `.record_expense` or `financial_categories.manage` |
| `POST /financial-categories`, `PATCH /financial-categories/{id}` | `financial_categories.manage` |
| `GET /financial-transactions`, `GET /financial-transactions/{id}` | `financial_transactions.view` |
| `POST /financial-transactions` (`type` `income` or `expense`) | `financial_transactions.record_income` or `.record_expense` |
| `POST /financial-transfers` | `financial_transfers.record` |
| `POST /financial-transactions/{id}/reverse` | `financial_transactions.reverse` |
| `PATCH /financial-transactions/{id}` | The permission to record it, and having recorded it |
| `GET`, `POST /financial-setup` | `financial_periods.close` |
| `GET /financial-closings`, `POST /financial-closings`, `POST /financial-closings/reopen` | `financial_periods.close` |
| `POST /financial-transactions/{id}/post` | `financial_transactions.post` |
| `POST /financial-transactions/{id}/cancel` | `financial_transactions.post`, or having recorded it |

## Security log

`financial_account.` `created`, `changed`, `deactivated`, `reactivated`, `assigned`, `unassigned`; `financial_category.`
`created`, `updated`; `financial_transaction.` `recorded`, `reversal_recorded`, `updated`, `posted`, `cancelled`; `financial_closing.` `closed`, `reopened`;
`financial_setup.completed`. Entries hold IDs and field names:
never amounts, names, reasons or account numbers.

## Simultaneous work

A delivery locks the family or beneficiary, the request and its allocations first, and then goes on as below. Posting locks the draft, then its accounts by ID, then shares the lock on closing, then the
number series. Closing takes only its own lock, waits for postings that have begun and makes later ones wait. `FinanceConcurrencyTest` proves with separate
processes that two payments cannot spend the same money, opposite transfers do not block each other, and one draft,
submission or reversal is not saved or posted twice.

## Milestone 6 Deployment Instructions

Run the commands where the owner role's credentials are configured, not on a production web or queue server.

**Migrate before the new code is in use.** Without the new tables, deliveries cannot be recorded or listed. The previous version
works with the new tables as long as no organization is set up.

```bash
php artisan migrate --database=pgsql_owner --force
```

This runs `2026_12_27_000001`, `2026_12_28_000001`, `2026_12_29_000001`, `2026_12_30_000001` and `2026_12_31_000001` to `2026_12_31_000004`. The first fails, changing nothing, if a request holds money in
another currency or a quantity that is not a number. Do not roll them back once accounts are in use: that deletes them. The third
refuses to be rolled back while there are reversals of any organization. The last one refuses, before anything is changed, while
there is a setup, a cheque or a reversal with a kind. No migration changes existing deliveries or sets an organization up.

```bash
php artisan db:seed --class=PermissionSeeder --force
```

Then assign the permissions to roles. At least two people are needed: one records and another posts. People who
deliver or reverse money also need the financial permission [above](#payments-of-assistance), and the account.

- [ ] `php artisan migrate:status --database=pgsql_owner` shows all eight as `Ran`.
- [ ] The query below returns 7 rows, all `t`.
- [ ] A user with `financial_accounts.view` but no assignment gets an empty list from `GET /financial-accounts`.

```sql
SELECT relname, relrowsecurity AND relforcerowsecurity AS isolated FROM pg_class
WHERE relkind = 'r' AND relname LIKE 'financial\_%';
```
