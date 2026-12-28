# Operational finance

Cashboxes, bank accounts, e-wallets and vouchers, and the money that enters, leaves or moves between them. This is not
double-entry bookkeeping: there is no ledger, chart of accounts, budget or bank connection. The decisions behind it are in
the [Milestone 6 notes](implementation/milestone-6-notes.md).

> **Not ready for real money.** Built: accounts, income, expenses, transfers, reversals (6A and 6B), closing of books, setup,
> payments of assistance and reports (6C). [Documents](documents.md), evidence, and keeping and restoring files (6D.1 to 6D.5).
> Reviewed only by AI agents so far. Still missing: a review by a person.

## Accounts

- An account belongs to a branch, or to the whole organization. It is a `cashbox`, `bank`, `e_wallet` or, for
  [vouchers](#vouchers-for-money) bought in advance, `voucher`.
- Its type, code, branch and currency are permanent. The currency is always the organization's.
- A cashbox, an e-wallet and vouchers never go below zero. A bank account may, if `allows_overdraft` is on.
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
- An organization can ask for an accepted document [before posting](documents.md#evidence), or afterwards.
- **A posted transaction never changes.** Mistakes are [reversed](#reversals).
- An account has one opening balance, and nothing is dated before it. Without one, an account starts at zero.
- Dates are never in the future, in the organization's time zone.
- The method must suit the account: `cash` for a cashbox, `e_wallet` for an e-wallet, `voucher` for vouchers,
  `bank_transfer`, `cheque` or `other` for a bank. A cheque counts as received or paid on the date recorded; clearing is not followed.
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

- Vouchers are only refunded into an account for vouchers, and money only into another one.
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
- **Below zero:** only the present balance is checked when something is posted, so a backdated payment can leave an account below
  zero on a past day. For anything but a bank account that means a wrong date. Closing names each such account with its first such
  day in the period, without amounts, and is refused until their number is sent as `negative_accounts`.
- **Missing evidence** does not prevent closing. The answer says in `missing_evidence` how many [documents](documents.md#rules) are still missing on those days.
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
- A start more than a year ago has to be sent a second time, as `starts_on_confirmation`, because it cannot be changed.
- The two categories cannot be deactivated afterwards. Only deliveries use the one for assistance; expenses entered by hand need
  another, so that the same assistance is not paid twice.
- A delivery from before the start that was forgotten cannot be added. A wrong one can be [recorded again](#mistakes-from-before-the-start).

## Payments of assistance

Approval, allocation, delivery and payment stay four things. **A delivery of money and its payment are saved together or not
at all**: one posted expense with the amount, date, method and branch of the delivery. There is no other way to pay one.

- `POST /assistance-requests/{id}/distributions` needs an `account_id`. Each part of an allocation, and each account, is a
  delivery of its own.
- The account belongs to the branch of the delivery or to the organization, and suits the method: `cash` a cashbox,
  `e_wallet` an e-wallet, `voucher` [vouchers](#vouchers-for-money); `bank_transfer`, `cheque` and `other` a bank.
- Goods are never paid here, also when they are handed out as a voucher.
- A cheque needs its number, in `payment_reference`, before the setup as well.
- The date must be in open books. Goods do not depend on the books.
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
- A delivery for an archived family or beneficiary can be reversed, but only recorded again after restoring them.
- Vouchers come back to an account for vouchers, and money to another one.
- The payment itself cannot be reversed, edited or cancelled under `/financial-transactions`.
- Money taken from the wrong account is moved with a transfer.

### Vouchers for money

They are bought in advance and kept, by their value, in an account of type `voucher`. **Buying them is a transfer and handing one
out is the expense.** The balance is what is still in hand.

| What happens | What to record |
|---|---|
| Bought | A transfer from the bank or cashbox to the voucher account, posted by a second person |
| Bought for less than their value | A transfer of what was paid, and income in the voucher account for the difference, in a category such as "Discounts" |
| A fee for buying them | An ordinary expense from the account that paid it |
| Handed out | A delivery with the method `voucher` and the voucher account as `account_id` |
| Brought back | The delivery is reversed as a `refund`, into a voucher account |
| Lost or expired | An expense from the voucher account in a category of its own, posted by a second person |
| Returned to the shop for money | A transfer back |

- Once finance is set up, no voucher for money is handed out without such an account, or beyond what it holds.
- Whoever hands one out also needs `financial_transactions.record_expense` in the branch where the family or beneficiary is now.
- Only the total value is followed, not single vouchers, their numbers or when they expire. Each shop can have an account of its own.
- Count the vouchers from time to time and compare them with the balance, like a cashbox.
- **Those in hand when this begins:** if buying them was never recorded as an expense, enter their value as the opening balance. If
  it was, reverse that expense and record it again for the vouchers already handed out; then enter the rest as a transfer from the
  account that paid. Otherwise the same money counts twice.
- **Those handed out by an earlier version** stay as they are: no payment, and a figure of their own in reports. Reversing
  one moves nothing. If such a voucher really came back and will be used again, enter its value as income in the voucher account.
  - **A wrong one dated on or after the start** is recorded again like any voucher now, from the voucher account. If the account does not
    hold its value yet, enter that as income first.
  - **A wrong one dated before the start** is [replaced](#mistakes-from-before-the-start), which pays nothing. Do **not** enter income
    for it: the account would show vouchers that do not exist.

An accountant should confirm that assistance is an expense when a voucher is handed out, and not when it is bought.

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
`no_payment` (goods, and vouchers handed out by an earlier version) or `not_recorded`, never the account or its balance.

## Reports

Reports are worked out from posted transactions each time; no totals are stored. Drafts never count.

| Route | Shows | Needs |
|---|---|---|
| `GET /financial-accounts/{id}/statement` | Opening balance, every movement with the balance after it, closing balance | `financial_accounts.view_balances` and `financial_transactions.view` for the account |
| `GET /financial-reports/balances` | Accounts at the end of `as_of` (by default today), by type and together; today also the number of drafts | `financial_accounts.view_balances`; only one's own accounts, also in the totals |
| `GET /financial-reports/income`, `/expenses` | By category and by branch | `financial_reports.view` |
| `GET /financial-reports/assistance-payments` | What was paid, and what was handed out unpaid | `financial_reports.view`; single deliveries also need `assistance_distributions.view` |
| `GET /financial-reports/summary` | Income, expenses, the part that was assistance, and the difference, by branch | `financial_reports.view` |

All but `balances` need `from` and `to`, both included. Lists of single transactions or deliveries cover at most 366 days, and are
read in pages with `page` and `per_page`, at most and by default 500. `last_page` tells how many there are. Totals and balances
always cover everything. Each page is read on its own: while days are open, compare the totals to see whether something was added,
or send a `closing_id`.

`scope` says what the totals cover: `organization`, `own_branches` or `branch`, and in balances `organization` or `own_accounts`.
Anything but `organization` can be a part only.

Totals accept a `branch_id`. A branch one cannot reach is refused in the same way as one that does not exist.

- **`financial_reports.view` shows totals of one's branches whichever account paid**, also to people without any account. Grant it
  carefully. What belongs to the whole organization has no branch, and is only shown with organization-wide access.
- **Transfers and opening balances are neither income nor expenses.** They appear in statements and balances.
- The `total` of `balances` includes vouchers in hand. `by_type` shows them apart from money.
- **A reversal is subtracted from its category, on its own date**, and never counted as the opposite. `recorded` less `corrected`
  and `refunded` gives `total`, which can be negative if something from an earlier period was reversed.
- Names of payers and payees, and reasons for reversals, are in statements only with `financial_transactions.view_sensitive`.

**Assistance** is reported in parts that are never added up:

| Part | Meaning |
|---|---|
| `paid` | Payments from accounts less what was corrected or refunded. The same money as in the expenses |
| `vouchers` | Handed out by an earlier version, without a payment. Later ones are `paid` |
| `not_recorded` | Money delivered before the start of finance, so without a payment |
| `returned_from_before_start` | Money of such a delivery that came back. Income, not a negative expense |

`vouchers` and `not_recorded` count as reversed on the day of the reversal, which PostgreSQL fixes at that moment. Goods have no amount of money and are left out, as is
whatever is approved or allocated but not delivered. Recipients are never shown.

Totals follow the branch in which something was delivered. Single deliveries are listed for people who can also open the request now,
so after a family has moved to another branch, the list can be shorter than the totals.

### Reports of closed days

`is_closed` says that every day of the report is closed. Such a report stays the same: later corrections and refunds have open
dates, and a line does not mention a reversal from after the period. If it is false, the figures can still change.

Books can be opened again, though. Each closing therefore remembers the last transaction number it covered, and each delivery of
money the last closing before it. A report of closed days
returns a `closing_id`; **sending it back gives the same figures again**, even after the books were opened, changed and
closed once more. Keep it with every report that is handed on.

- Names of categories, accounts and branches are always the present ones. Their codes never change.
- A wrong delivery from before the start can still be [recorded again](#mistakes-from-before-the-start) with its old date. So
  assistance reports that reach back before the start, or were made before the setup, are never `is_closed` and offer no
  `closing_id`. One from the list of closings can still be sent, and then always gives the same figures.
- What a person sees also depends on their present branches, accounts and permissions.
- Closings made before this version did not record what they covered. Their days are closed, but `closing_id` is null.

Whoever opens a statement or the list of single deliveries is [logged](#security-log), with the account, the period and whether names
were included. Totals are not logged, and neither are the list of transactions and what a report showed.

Every report is read from a single moment, so its parts fit together while others post. Its routes use `tenant:snapshot`, a
read-only transaction at `REPEATABLE READ`; `ReportService` refuses to run without it.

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
| `financial_reports.view` | See [totals](#reports) of one's branches, without accounts |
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
| Numbers of posted transactions run on without gaps; nobody chooses one | Trigger with a lock. SQL that posts by hand must lock the accounts first, like the application; otherwise the two can wait for each other, and PostgreSQL ends one of them |
| Only income, and not its reversal, and what belongs to a delivery may be posted by whoever recorded it | Check constraint |
| No overspending, one opening balance and nothing before it, active accounts only | Trigger that locks the accounts. It can wait until two postings are both done, but never be skipped |
| An account ends only when empty and without drafts | Trigger |
| Nothing is posted in closed books; a posting and a closing wait for each other | Trigger with a shared lock |
| Posting, closing and ending an account are refused at any isolation level but `READ COMMITTED`, at which the checks above are certain | Trigger. The application always asks for this level |
| Only past days are closed; opening again has a reason; no closing is changed or deleted | Trigger, column privileges |
| A closing records the last transaction number, after waiting for all postings that had begun | Trigger |
| A delivery of money records the last closing before it, and the day of its reversal, which must be open | Trigger, column privileges |
| A delivery of money and its payment match and are reversed together; nothing else is linked to a payment | Triggers at the end of the transaction, unique index |
| Whoever pays or takes back is active and has the permissions, branch and account | Triggers |
| Vouchers are paid from an account for vouchers, and come back to one; money never does | Triggers |
| Only vouchers from before this rule have no payment, and the application cannot mark others so | Trigger, column privileges |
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
| `GET /financial-accounts/{id}/statement`, `GET /financial-reports/…` | See [Reports](#reports) |
| `GET`, `POST /financial-setup` | `financial_periods.close` |
| `GET /financial-closings`, `POST /financial-closings`, `POST /financial-closings/reopen` | `financial_periods.close` |
| `POST /financial-transactions/{id}/post` | `financial_transactions.post` |
| `POST /financial-transactions/{id}/cancel` | `financial_transactions.post`, or having recorded it |

## Security log

`financial_account.` `created`, `changed`, `deactivated`, `reactivated`, `assigned`, `unassigned`; `financial_category.`
`created`, `updated`; `financial_transaction.` `recorded`, `reversal_recorded`, `updated`, `posted`, `cancelled`; `financial_closing.` `closed`, `reopened`;
`financial_setup.completed`. For views: `financial_account.statement_viewed`, `financial_report.deliveries_viewed`. Entries hold IDs and field names:
never amounts, names, reasons or account numbers.

## Simultaneous work

A delivery locks the family or beneficiary, the request and its allocations first, and then goes on as below. Posting locks the draft, then its accounts by ID, then shares the lock on closing, then the
number series. Closing takes only its own lock, waits for postings that have begun and makes later ones wait. `FinanceConcurrencyTest` proves with separate
processes that two payments cannot spend the same money, opposite transfers do not block each other, and one draft,
submission or reversal is not saved or posted twice.

## After going back to a backup

This adds to [Going back to a backup](assistance.md#going-back-to-a-backup) for organizations that used finance at the time of the backup or
since. [Documents](documents.md#after-going-back-to-a-backup) have additions of their own. Accounts, transactions, payments and closings since then are gone, although **the money really moved**. Follow
the steps there, and add what follows. The application stays closed.

Nothing in the application guides or checks this work. It was tried only with invented data, for one organization. That is no
substitute for practising a restore.

**Access (6.1).** Also repeat `financial_account.assigned` and `.unassigned`, so that nobody gets back an account that was taken
from them. The line names the account and the person; whether they were its custodian is in the old database. An account that is
itself lost is made again in 6.2; assign its people then.

**The work (6.2).** Keep to the order of the log, together with the lines about assistance. Look up in the old database what the log
leaves out. What is made again has a new ID, so note which one belongs to the old ID.

| In the log | What to do |
|---|---|
| `financial_account.created`, `financial_category.created` | Make it again **with the same code**, and an account with the same type and branch, which cannot be changed later |
| `financial_account.changed`, `.deactivated`, `.reactivated`, `financial_category.updated` | Repeat it |
| `financial_setup.completed` | Set up again with the old `starts_on` and the same two categories, at this place in the log |
| `financial_transaction.recorded`, `.updated`, `.reversal_recorded` | Nothing yet: wait for `posted` |
| `financial_transaction.posted` | If its row in the old database has an `assistance_distribution_id`, nothing: it comes with the delivery or its reversal. Otherwise [enter it again](#entering-a-transaction-again) and have it posted. If a rule asks for evidence first, its document must be uploaded, scanned and accepted again before: see [documents](documents.md#after-going-back-to-a-backup) |
| `financial_transaction.cancelled` | If the backup still has the draft, cancel it again. Otherwise nothing |
| `financial_account.statement_viewed`, `financial_report.deliveries_viewed` | Nothing: these only say who looked |
| `financial_closing.closed`, `.reopened` | Repeat it with the old `closed_through`, at this place in the log. If a closing comes too early, what belongs in those days is refused. For this and the setup, send the confirmations it asks for, as the numbers are now |
| `assistance_distribution.recorded` for money | First see [vouchers without a payment](#money-whose-delivery-cannot-be-recorded). Record the others again with [the right date](#the-date-of-a-delivery) and the old account and method. Its payment is made at the same time |
| `assistance_distribution.reversed` for money | Reverse it again with the old `reversal_kind`, `returned_on` and account |

Drafts that nobody had posted are gone too. Tell the people who recorded them.

### Entering a transaction again

- Use the final content, the real date and **the old `client_reference`**. Then the same transaction cannot be entered twice.
- **Whoever recorded it at first must not post it now**, except income. The application knows only the person who enters it this
  time, so **nothing enforces this**. The first person is `recorded_by_user_id` in the old database.
- A reversal names the original as it is now, with the old kind, and for a refund the old date and account.
- Post a new opening balance and the reversal of the wrong one together again.
- If the backup still has the draft, compare it with the old database and have it posted. If it was edited since, whoever recorded
  it edits it again. If they cannot, cancel it and enter it with a new `client_reference`.

### The date of a delivery

The payment has the date of the delivery. So for money, **use the real date wherever the application accepts it**, also for a
delivery from before the setup. It does if the allocation is in the backup.

If the allocation had to be made again, a date before today is refused:

- **Made on or after the start of finance:** use today's date and write the real one in the notes. If it was a
  refund later, that needs today's date as well. Keep a list of these deliveries: they count in the wrong month, and differ from
  the bank statement and cash book.
- **Made before the start of finance: do not enter it.** With today's date it would be paid from money that the opening balance
  already leaves out. Entered before the setup, it would even prevent the old start. Treat it like a delivery that the application refuses:
  close the request after its last line, and note it for the list of step 5.

### Money whose delivery cannot be recorded

For example because its request was made after the backup. The guide says to write it down and to tell the organization. The
account would still show money that is no longer there. So if it was handed out on or after the start of finance, also record **an
expense** at this place in the log: the real amount, date, account and method, in an expense category made for this, such as
"Assistance lost in a restore". Someone else posts it. Do not name the recipient in it.

- The category for assistance is refused, because only deliveries use it. So **reports of assistance leave this money out**, although
  the expenses contain it. Tell the organization, and have its accountant confirm this treatment.
- If the delivery was reversed later, reverse this expense at that place in the log.
- Goods were not paid from an account. Record nothing for them. The same holds for vouchers without a payment in the old database, which an
  earlier version handed out. If the backup lacks one, compare its date with the start of finance in the old database:
  - **Before the start:** record it again at its place in the log, like other deliveries from before the start.
  - **On or after the start: do not enter it, also not where the log has it before the setup.** There the application would still accept it,
    but then refuse the old start. Treat it like a delivery that the application refuses, and note it for the organization. If it was
    entered already, reverse it before setting finance up.

### Comparing the money

After the comparison in 6.4, save this as `compare-finance.sql`. Run it on both databases in the same way as `compare.sql`, also with
`umask 077`, writing to `finance-before.txt` and `finance-now.txt`, and compare the two with `diff`. If it ends with an error in the old
database because a table or column does not exist, the migrations of finance never all ran there.

```sql
SELECT line FROM (
    SELECT concat_ws('|', 'setup', s.tenant_id, s.starts_on, a.code, r.code) AS line FROM financial_setups s
        JOIN financial_categories a ON a.id = s.assistance_category_id JOIN financial_categories r ON r.id = s.refund_category_id
    UNION ALL SELECT concat_ws('|', 'closing', tenant_id, number, coalesce(closed_through::text, 'open')) FROM financial_closings
    UNION ALL SELECT concat_ws('|', 'account', a.tenant_id, a.code, a.type, coalesce(a.branch_id::text, 'organization'),
        CASE WHEN a.is_active THEN 'active' ELSE 'inactive' END, CASE WHEN a.allows_overdraft THEN 'overdraft' END, 'balance ' || (
            SELECT coalesce(sum(CASE WHEN t.destination_account_id = a.id THEN t.amount ELSE -t.amount END), 0.00) FROM financial_transactions t
            WHERE t.status = 'posted' AND a.id IN (t.source_account_id, t.destination_account_id))) FROM financial_accounts a
    UNION ALL SELECT concat_ws('|', 'account user', s.tenant_id, a.code, s.user_id, CASE WHEN s.is_custodian THEN 'custodian' END)
        FROM financial_account_assignments s JOIN financial_accounts a ON a.id = s.financial_account_id WHERE s.ended_at IS NULL
    UNION ALL SELECT concat_ws('|', 'category', tenant_id, code, direction, CASE WHEN is_active THEN 'active' ELSE 'inactive' END) FROM financial_categories
    UNION ALL SELECT concat_ws('|', CASE WHEN x.id IS NULL THEN 'transaction' ELSE 'payment' END, t.tenant_id,
        coalesce(x.assistance_request_id, t.client_reference), t.type, t.status, t.transaction_date, t.amount,
        'from ' || s.code, 'to ' || d.code, 'category ' || c.code, 'branch ' || t.branch_id, t.method,
        t.reversal_kind || ' of ' || CASE WHEN x.id IS NULL THEN o.client_reference::text ELSE 'payment' END)
        FROM financial_transactions t LEFT JOIN assistance_distributions x ON x.id = t.assistance_distribution_id
        LEFT JOIN financial_accounts s ON s.id = t.source_account_id LEFT JOIN financial_accounts d ON d.id = t.destination_account_id
        LEFT JOIN financial_categories c ON c.id = t.category_id LEFT JOIN financial_transactions o ON o.id = t.reverses_transaction_id
        WHERE t.status <> 'cancelled'
) AS present ORDER BY line COLLATE "C";
```

**Every line that differs must be repeated or explained.** `balance` is the first thing to look at: if it differs, a transaction is missing, too
many or wrong. An equal balance is no proof, because two mistakes can cancel each other out. A payment with today's date differs, as does one
of a request that was made again. An expense for money whose delivery cannot be recorded stands only in the restored database,
and its lost payment only in the old one. The query does not show who recorded or posted something, names, descriptions or
references.

**Then compare with the real money**, also if there was no difference: count every cashbox, and look at the balance of every bank account
and e-wallet, and count the vouchers, taking into account cheques and transfers still on their way. If the old database cannot be read, this and the
organization's receipts are all there is. Look for the cause of a difference. Do not make it disappear with an invented
income or expense.

**Tell the organization (6.5)** as well which payments have today's date, which expenses replace a lost delivery, and which drafts are
gone. Transaction numbers since the backup are given out again, so an old printout may name another transaction. Reports made since the backup have
to be made again: a `closing_id` from that time no longer exists.

`finance-before.txt` and `finance-now.txt` show all accounts and movements. Protect and delete them like the other copies.

## Milestone 6 Deployment Instructions

Run the commands where the owner role's credentials are configured, not on a production web or queue server.

**First create the role `charity_scanner`**, as in [the guide for documents](documents.md#installing-this-version). Without it, `2027_01_04_000001` is refused; those before it have
then run, and it can be run again later.

**Migrate before the new code is in use.** Without the new tables, deliveries cannot be recorded or listed. The previous version
works with the new tables as long as no organization is set up.

```bash
php artisan migrate --database=pgsql_owner --force
```

This runs `2026_12_27_000001`, `2026_12_28_000001`, `2026_12_29_000001`, `2026_12_30_000001` and `2026_12_31_000001` to `2026_12_31_000004`, `2027_01_01_000001`,
`2027_01_02_000001`, `2027_01_03_000001`, `2027_01_04_000001`, `2027_01_05_000001`, `2027_01_06_000001`, `2027_01_07_000001`, `2027_01_08_000001`, `2027_01_09_000001`, `2027_01_10_000001`, `2027_01_11_000001` and `2027_01_12_000001`. The first fails, changing nothing, if a request holds money in
another currency or a quantity that is not a number. Do not roll them back once accounts are in use: that deletes them. The third
refuses to be rolled back while there are reversals of any organization. `2026_12_31_000004` refuses, before anything is changed, while
there is a setup, a cheque or a reversal with a kind, and the three from `2027_01_01_000001` to `2027_01_03_000001` while any closing has recorded what it covered
or the timezone of an organization was changed so that the day of an earlier reversal would be lost (the last two of them).
`2027_01_03_000001` also refuses once there is an account for vouchers, and `2027_01_04_000001` to `2027_01_12_000001` once there is a document or if the one before would refuse, the last five also once there is a rule for evidence, and the last three once there is a hold or a period for documents. `2027_01_02_000001` works out the days of earlier reversals, with the organization's
present timezone, and `2027_01_03_000001` marks all earlier deliveries as made before vouchers had accounts. Nothing else about existing
deliveries changes, and no migration sets an organization up.

**Organizations that are already set up cannot hand out vouchers for money after `2027_01_03_000001`** until they have an account for them
that holds enough. [Those in hand](#vouchers-for-money) are entered first.

```bash
php artisan db:seed --class=PermissionSeeder --force
```

Then assign the permissions to roles. At least two people are needed: one records and another posts. People who
deliver or reverse money also need the financial permission [above](#payments-of-assistance), and the account.

- [ ] `php artisan migrate:status --database=pgsql_owner` shows all twenty as `Ran`.
- [ ] The query below returns 13 rows, all `t`.
- [ ] If an earlier version of finance was in use: [the numbers](#numbers-from-before-the-upgrade) are right.
- [ ] A user with `financial_accounts.view` but no assignment gets an empty list from `GET /financial-accounts`.

```sql
SELECT relname, relrowsecurity AND relforcerowsecurity AS isolated FROM pg_class
WHERE relkind = 'r' AND relname LIKE 'financial\_%';
```

### Numbers from before the upgrade

Since `2027_01_12_000001` PostgreSQL gives out the numbers of transactions. It neither checks nor changes earlier ones. This does, as the owner role, for every organization; it changes nothing:

```sql
DO $$
DECLARE
    organization uuid;
    posted bigint;
    highest bigint;
BEGIN
    FOR organization IN SELECT id FROM tenants LOOP
        PERFORM set_config('app.current_tenant_id', organization::text, true);
        SELECT count(*), COALESCE(max(transaction_number), 0) INTO posted, highest FROM financial_transactions WHERE status = 'posted';
        RAISE NOTICE '% %: % posted, highest number %', CASE WHEN posted = highest THEN 'right' ELSE 'LOOK AT' END, organization, posted, highest;
    END LOOP;
END $$;
```

Where the two differ, numbers were skipped, which no version of the application does: find out how. They cannot be changed any more, and new ones follow the highest. If that is close to 2147483647, the largest possible, stop: soon nothing more could be posted.
