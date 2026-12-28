# Milestone 6 notes

The rules are in [finance.md](../finance.md). This records the decisions behind them, approved 2026-12-22.

Built in separate parts: 6.0 stricter assistance amounts, 6A accounts and posting, 6B income, expenses, transfers and
reversals, 6C.0 closing of books, 6C.1 setup and payments of assistance, 6C.2 reports, 6D documents.

| Question | Decision |
|---|---|
| Donors and receipts? | Later; income is recorded without a donor register |
| Zakat and restricted funds? | Separate categories or accounts; to be confirmed with a local accountant |
| Who can use an account? | Those assigned to it, besides the permission and branch; or someone who oversees accounts |
| Who posts? | Someone other than the recorder, except income at the counter and payments for deliveries |
| Who reverses a delivery of money? | Someone other than the person who recorded it |
| Vouchers? | At first they posted no payment. Since 2026-12-26 they are paid from an account that holds those bought in advance |
| Cheques? | A method of delivery, paid when handed over |
| Deliveries dated in closed books? | Refused |
| Foreign currency? | Later; accounts are in the organization's currency |
| Must an organization use finance? | No, but once set up, every delivery of money needs a payment |
| Documents? | Last, in 6D. [Design](../architecture/financial-documents-design.md) approved 2026-12-27; [built so far](../documents.md): 6D.1 to 6D.5, all but the independent review |
| Separate lines and expenses tables? | No; one row per transaction, so a transfer cannot be half saved |

## Scope change: closing of books moved from 6B to 6C

Approved 2026-12-22. The approved plan had closing in 6B. It was left out of the scope given for 6B, and has deliberately been
moved to the beginning of 6C.

**It is a prerequisite for the rest of 6C, not an optional reporting feature.** Payments of assistance, reports and setup
are not started until closing is built and tested, because they depend on it:

- Setup closes the books through the day before an organization starts, so that earlier deliveries are not paid again.
- Deliveries dated in closed books are refused.
- A report of a past month can only be relied on if that month can no longer change.

Closing also changes what 6B built: nothing can be posted with a date in closed books, and a correction of a transaction in
closed books is dated on the first open day instead of the original's date.

**Status:** closing (6C.0) was built on its own and accepted. Setup and payments of assistance (6C.1) followed. Reports (6C.2)
were built last.

## Choices made while building

- Categories have a permanent code, like the other definitions of the organization.
- Whoever sets accounts up can see them, but not their balances or transactions unless assigned.
- PostgreSQL checks limits when a transaction is posted, not when a draft is saved. A draft may therefore ask for more than
  the account holds.
- The balance limit applies to the present balance, not to each past day.
- A wrong opening balance and its replacement can be posted together. One after the other would be refused once some of the
  money was spent, and the mistake could never be corrected.
- The check of a posting can be postponed to the end of a transaction for this. It then refuses if it cannot see the
  accounts, so changing the tenant in between does not avoid it.
- Recording a transfer needs access to both accounts. A cashier who only reaches their own cashbox cannot record handing
  money to the main account; someone who reaches both does.
- A reversal's reason is shown only with `financial_transactions.view_sensitive`, because it can name people.
- Closing with drafts in the period is possible, but only by confirming how many there are. Refusing it altogether would
  let one forgotten draft in one branch hold up the whole organization.
- Today cannot be closed. Otherwise a correction would have no open day.
- One permission covers closing and opening again, as approved.
- For payments of assistance, PostgreSQL also checks the rights of the person named, because one person posts them alone.
- Setup names the two categories used for assistance. A list of suggested categories was left out.
- Setup accepts a mistake posted before the start if it was also corrected before the start. Refusing it would leave the
  organization without any possible start, because what is posted cannot be removed.
- The reason for reversing a delivery stays with the delivery. Finance only sees that it was reversed.
- `voucher` paid nothing at first, so it could be chosen to avoid a payment. That is no longer possible.
- The review of 6C.1 led to seven changes: recording a delivery from before the start again, corrected mistakes that no longer
  prevent an opening balance, no posting before the setup, a reserved category, a permission for vouchers, rules for cheques and
  opening balances, and a rollback that refuses before it changes anything.
- Refunds stay final, with one exception, approved 2026-12-23: income from a refund of a delivery made before the start is
  corrected when that delivery is recorded again.
- Corrections of what was posted earlier are possible before the setup, approved on the same day.
- A closing date alone cannot repeat an old report, because books can be opened again. A closing therefore records the last
  transaction number. Times would not do: a closing can begin before a posting that it then waits for.
- Saving finished reports was left out. The same figures can be worked out again, and stored copies could disagree with them.
- A statement needs permission for the account's balance and its transactions. `financial_reports.view` opens no account.
- Vouchers without a payment count as reversed on the day of the reversal, because no payment gives another date.
- The review of 6C.2 found that times are not enough for deliveries either. They now record the closing before them and the day of
  their reversal. A `closing_id` is offered only if it repeats the report.
- Approved 2026-12-26: views of statements and of single deliveries are logged. Statements show the number of the request also to people
  without permission for assistance, because otherwise a payment could not be traced to its approval.
- Approved on the same day: closing asks to confirm cashboxes and e-wallets that were below zero, instead of refusing, so that one old
  mistake does not hold up the organization. Setup asks to confirm a start more than a year ago. One cheque of any
  organization still prevents rolling back `2026_12_31_000004`: losing its number would be worse.
- Approved on the same day: vouchers for money are bought in advance, never billed later. They are an account like a cashbox, not a
  register of single vouchers, because accounts already have what is needed: two people, a limit, closing, statements and
  reversals. Buying them is a transfer and handing them out is the expense; an accountant has yet to confirm this.
- Vouchers handed out before that keep a mark, `before_voucher_accounts`, that only the migration sets. Their purchase was recorded in
  another way, if at all, so paying them now would count them twice.
- Vouchers dated on or after the start prevent a setup, like all other money, unless they have that mark.
- What an account manager typed as an account number is shortened in the account's history as well.
- Documents, 6D.1: the scanner has its own database role, so that neither a mistake in the application nor SQL injection can call a file clean.
- Whether a file is clean is worked out by one view, not stored, so that it cannot disagree with the scans.
- Documents, 6D.2: scanning runs as a command every minute, not as a queued job, because no queue worker exists and a missed run is simply made up for.
- A file that turns out to be infected only later is blocked but kept, encrypted. The design said only "deleted at once" for infected files; this one may be the evidence for a posted
  transaction, and signatures are sometimes wrong. Approved with 6D.3. Deleting it needs two people, like all deletion (6D.5).
- A file that had a record is marked by its permissions instead of in a list, because the mark must survive when the database, or a list beside it, is an older copy.
- Our checks do not open files. Tools that unpack images and PDFs have weaknesses of their own, and ClamAV does it in a process of its own.
- Documents, 6D.3: a refused download is answered with a response instead of an exception, because an exception undoes the transaction and with it the record of the refusal.
- Downloads are sent in one piece, not streamed: a stream would begin before the record of the download is committed. Files have at most 10 MB.
- Whether a document is sensitive is worked out from its history, not changed in the document, so that it stays certain who decided it.
- The uploader cannot mark their own document as ordinary, as the design says; PostgreSQL enforces it, like the rule for assistance.
- Entries in a document's history are saved one after the other, with a lock until the commit, so that none can appear before one that others have seen already.
- Addresses differ slightly from the design: `/download` instead of `/file`, and `POST` instead of `PATCH` for sensitivity.
- Documents, 6D.4: files that are infected or cannot be scanned do not count among the ten of a transaction, because ten of them would otherwise keep out the real receipt. With them there
  are at most 30. Approved with 6D.4.
- `financial_transactions` has two new triggers, not one as planned. The second makes every change of a draft raise its version. Without it, direct SQL could raise the amount after a
  document was accepted for a smaller one.
- PostgreSQL also checks the permissions of whoever decides on a document, which goes beyond the design. It still cannot know whether that person sent the request.
- A withdrawn document never counts again, but a rejected one can be accepted after a second look. The design left the second open.
- Approved after the review of 6D.4: a mistake leaves the list of missing evidence once its correction is posted. The design kept every transaction there until a document is accepted; a refunded one still stays.
- Documents, 6D.5: the period is counted from the date of the transaction plus one more year, because no organization has told the system when its financial year ends. So documents are never listed too early, but up to a year late.
- Without a period, documents of posted transactions are never listed as no longer needed. A number of years that nobody confirmed would look like advice.
- Holds and the period need `financial_documents.manage_rules` for the whole organization, a permission that exists. The design named none. Whoever asks for deletion can therefore be kept from releasing a hold.
- A file whose deletion is confirmed is deleted by the program that scans, because the web server must not decide what is gone; and until then a hold still saves it.
- The name of a deleted file is replaced in its record. The design only said that the record stays; but the name often is the personal detail that had to go.
- The list of deleted documents is a file outside the database, because anything inside it goes back in time with a backup.
- After the review of 6D.5: infected files are deleted at once even on hold, as approved in D5; files that cannot be scanned are kept while on hold.
- On hold, a removed document can be brought back after the 30 days as well. Otherwise a restore could make someone's decision to keep a file impossible to repeat.
- The database records that a file is deleted before the file is, and the list names it in between. The other way round, a file that could not be deleted was on the list although someone could still bring it back,
  and the next restore would have deleted it.
- After the second review: the database completes the list of deletions, so a lost or damaged line does not matter until a restore. `delete-again` is confirmed with a code made of the documents that it showed.
- After the review of the whole milestone: PostgreSQL gives out the numbers of transactions. The application did before, so with direct SQL the highest number could be used up, and then nothing could be posted.
- After a restore, the scan runs by hand between two passes through the log, because new uploads need it, and because it deletes, holds must be back first.
