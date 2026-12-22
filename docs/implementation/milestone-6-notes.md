# Milestone 6 notes

The rules are in [finance.md](../finance.md). This records the decisions behind them, approved 2026-12-22.

Built in separate parts: 6.0 stricter assistance amounts, 6A accounts and posting, 6B income, expenses, transfers,
reversals and closing, 6C payments of assistance, reports and setup, 6D documents.

| Question | Decision |
|---|---|
| Donors and receipts? | Later; income is recorded without a donor register |
| Zakat and restricted funds? | Separate categories or accounts; to be confirmed with a local accountant |
| Who can use an account? | Those assigned to it, besides the permission and branch; or someone who oversees accounts |
| Who posts? | Someone other than the recorder, except income at the counter and payments for deliveries |
| Who reverses a delivery of money? | Someone other than the person who recorded it |
| Vouchers? | They post no payment |
| Cheques? | A method of delivery, paid when handed over |
| Deliveries dated in closed books? | Refused |
| Foreign currency? | Later; accounts are in the organization's currency |
| Must an organization use finance? | No, but once set up, every delivery of money needs a payment |
| Documents? | Last, in 6D, after deciding on private storage and virus scanning |
| Separate lines and expenses tables? | No; one row per transaction, so a transfer cannot be half saved |

## Choices made while building

- Categories have a permanent code, like the other definitions of the organization.
- Whoever sets accounts up can see them, but not their balances or transactions unless assigned.
- PostgreSQL checks limits when a transaction is posted, not when a draft is saved. A draft may therefore ask for more than
  the account holds.
- The balance limit applies to the present balance, not to each past day.
- What an account manager typed as an account number is shortened in the account's history as well.
