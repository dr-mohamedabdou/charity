# Operational finance

Cashboxes, bank accounts and e-wallets, and the money that enters, leaves or moves between them. This is not
double-entry bookkeeping: there is no ledger, chart of accounts, budget or bank connection. The decisions behind it are in
the [Milestone 6 notes](implementation/milestone-6-notes.md).

**So far (part 6A):** accounts, assignments, categories, opening balances and posting. Not yet: recording income, expenses
and transfers, reversals and closing (6B); payments of assistance and reports (6C); documents (6D). Until 6C, delivering
money for an approved request has no effect here. **Do not use this for real money before 6B**, because a wrong posted
amount cannot be corrected yet.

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

`draft` → `posted`, or `draft` → `cancelled`. Only posted transactions count and have a number. Numbers run on without gaps
for the whole organization. Drafts are never deleted.

- Only the person who recorded a draft can edit it; someone else can cancel it.
- **Someone else must post it.** The only exception will be income received at the counter.
- Posting names the draft's `version`, so nobody posts something they have not seen.
- A posted transaction never changes.
- An account has one opening balance, and nothing is dated before it. Without one, an account starts at zero.

## Permissions

| Permission | Allows |
|---|---|
| `financial_accounts.view` | See one's accounts, without balances; account numbers are shortened |
| `financial_accounts.view_balances` | See balances and the number of drafts |
| `financial_accounts.manage` | Set accounts up, assign people, record opening balances; shows full account numbers |
| `financial_accounts.oversee` | Reach every account in one's branches without an assignment |
| `financial_categories.manage` | Manage categories; also needs organization-wide access |
| `financial_transactions.view` | See the transactions of one's accounts |
| `financial_transactions.post` | Post or cancel what others recorded |

No permission for families, assistance or approvals opens any of this. The reserved codes `finance.view` and
`finance.manage` were never used and have been retired. Databases that were already seeded keep them, without effect.

## Enforced by PostgreSQL

Besides row-level security, forced on all five tables:

| Rule | How |
|---|---|
| References stay in the tenant; accounts have the transaction's and the organization's currency | Composite foreign keys |
| Each type has the right accounts and category; a transfer has both sides in one row | Check constraint, foreign key |
| Amounts are positive numbers | Check constraint |
| What is recorded starts as a draft; posted and cancelled transactions never change | Column privileges, policy |
| Nothing is edited in the act of posting | Trigger |
| Only income may be posted by whoever recorded it | Check constraint |
| No overspending, one opening balance and nothing before it, active accounts only | Trigger that locks the accounts |
| An account ends only when empty and without drafts | Trigger |
| Income and expenses of a branch's account belong to that branch | Trigger |
| One current assignment per person and one custodian per account | Partial unique indexes |

Permissions and assignments are enforced by the application, like all access within a tenant.

## Routes

| Route | Permission |
|---|---|
| `GET /financial-accounts`, `GET /financial-accounts/{id}` | `financial_accounts.view` |
| `POST /financial-accounts`, `PATCH /financial-accounts/{id}` | `financial_accounts.manage` |
| `POST /financial-accounts/{id}/deactivate`, `/reactivate` | `financial_accounts.manage` |
| `GET /financial-accounts/{id}/events` | `financial_accounts.manage` |
| `GET`, `POST /financial-accounts/{id}/assignments`, `POST /financial-account-assignments/{id}/end` | `financial_accounts.manage` |
| `POST /financial-accounts/{id}/opening-balance` | `financial_accounts.manage` |
| `GET /financial-categories` | `financial_transactions.view` or `financial_categories.manage` |
| `POST /financial-categories`, `PATCH /financial-categories/{id}` | `financial_categories.manage` |
| `GET /financial-transactions`, `GET /financial-transactions/{id}` | `financial_transactions.view` |
| `PATCH /financial-transactions/{id}` | `financial_accounts.manage`, and having recorded it |
| `POST /financial-transactions/{id}/post` | `financial_transactions.post` |
| `POST /financial-transactions/{id}/cancel` | `financial_transactions.post`, or having recorded it |

## Security log

`financial_account.` `created`, `changed`, `deactivated`, `reactivated`, `assigned`, `unassigned`; `financial_category.`
`created`, `updated`; `financial_transaction.` `recorded`, `updated`, `posted`, `cancelled`. Entries hold IDs and field names:
never amounts, names or account numbers.

## Simultaneous work

Posting locks the draft, then its accounts by ID, then the number series. `FinanceConcurrencyTest` proves with separate
processes that two payments cannot spend the same money and that opposite transfers do not block each other.

## Milestone 6 Deployment Instructions

Run the commands where the owner role's credentials are configured, not on a production web or queue server.

```bash
php artisan migrate --database=pgsql_owner --force
```

This runs `2026_12_27_000001` and `2026_12_28_000001`. The first fails, changing nothing, if a request holds money in
another currency or a quantity that is not a number. Do not roll them back once accounts are in use: that deletes them.

```bash
php artisan db:seed --class=PermissionSeeder --force
```

Then assign the permissions to roles. At least two people are needed: one records and another posts.

- [ ] `php artisan migrate:status --database=pgsql_owner` shows both as `Ran`.
- [ ] The query below returns 5 rows, all `t`.
- [ ] A user with `financial_accounts.view` but no assignment gets an empty list from `GET /financial-accounts`.

```sql
SELECT relname, relrowsecurity AND relforcerowsecurity AS isolated FROM pg_class
WHERE relkind = 'r' AND relname LIKE 'financial\_%';
```
