# Financial documents: approved design (Milestone 6D)

**Status: decisions D1 to D14 approved as recommended on 2026-12-27.** What is built so far is in [documents.md](../documents.md); the rest is only planned.
The questions at the end of section 11 are open. This does not make finance ready for real money; those conditions stay separate.

## 1. Summary

- **Storage:** private, encrypted files on the application's own server, reached only through the application. Moving to private
  object storage later needs a copy of the files, not a redesign.
- **Scanning:** ClamAV on the same server. A file cannot be opened, previewed or accepted until a scan found nothing. If the scanner
  is down, files wait.
- **Trust:** three separate facts are recorded, and none leads to the next by itself:

| Fact | Means | Decided by |
|---|---|---|
| **Uploaded** | Someone sent this file | The uploader |
| **Scanned** | The scanner found nothing known to be harmful. It says nothing about what the file shows | The scanner |
| **Accepted** | Someone else looked at it and found that it supports this transaction | A person with their own permission |

"Accepted" does not mean genuine. A forged receipt can pass a scan and be accepted by mistake.

- **Requirements:** each organization chooses, by type and amount, between no document, "follow up" and "before posting". PostgreSQL enforces the last.
- **Posted transactions stay as they are.** Documents are kept beside them and change no amount, date, status or balance.

## 2. What the project already decides

| Already so | Effect on 6D |
|---|---|
| The approved architecture names S3-compatible object storage and short-lived links | Local storage first **departs from it** and was approved as D1 |
| It prefers explicit link tables for sensitive data | A link table for financial transactions, no general "entity type" column |
| Security events go to a log file kept for 90 days | Too short for evidence. Documents get their own permanent history in PostgreSQL |
| No worker runs in the background; jobs run inside the request | Scanning needs a scheduled process: something new to install and watch |
| Laravel's default private disk has `serve => true`, which adds a `/storage/{path}` address for signed links, outside the organization check | Documents use their own disk with `serve => false`, and a test that no such address reaches them |
| A delivery of assistance creates and posts its payment in one step | A document cannot be accepted before it. See section 6 |

## 3. Storage

| | Private folder on the server | Private object storage (S3-compatible) |
|---|---|---|
| Privacy | Outside the web root, readable only by the application and scanner accounts | Private bucket; one wrong setting or leaked key can expose everything |
| Encryption | Files encrypted by the application before writing, plus an encrypted disk | The same, plus the provider's own |
| Backups | We must do them, off the server | Durable, but **not a backup** against deletion or a stolen key |
| Availability | As good as the one server | Usually better; adds a dependency on the internet and a provider |
| Cost | Disk space of the server | Roughly USD 7 to 23 per TB and month in comparisons I found, some with charges for downloads. For small charities, volume is not the cost |
| Portability | Plain copy | Good between S3-compatible services |
| Egyptian law | Files are where the database is, so no **additional** transfer | A provider abroad may need its own licence (section 7) |
| Several application servers | Not without shared storage | Yes |

**Recommendation: the private folder first.** All charities share one application server today, the files are few and small, and it adds neither a provider
nor a transfer abroad. It is only acceptable **with** a daily encrypted copy on another machine and a practised restore.

I do not recommend running our own object storage: it is one more service to secure. MinIO, the usual choice, was
[archived by its owner in April 2026](https://github.com/minio/minio).

**What a file looks like:** its name is a random ID in a folder for the organization. The original name is only in the database. A file is written once and
never changed. The application encrypts it with a key that is kept outside the database, the file folder and their backups.
**Whoever loses that key loses all documents**, so it needs a separate, tested copy. Each document notes which key it uses, so that keys can be changed.

**Example of the volume** (an assumption, not a measurement): 200 documents a month of 1 MB each is about 2.4 GB a year for one charity.

**Move to object storage when** any of these is true: a second application server, more than about 200 GB, or a backup that no longer
finishes at night. The steps: copy files, compare each checksum, write new files to the new place, switch reading, keep the old files until a restore was practised.
Each document records its place, so both can be in use meanwhile.

## 4. Uploading and scanning

**Accepted:** PDF, JPEG and PNG, up to 10 MB each and 10 per transaction. No Office files, archives, web pages, SVG or HEIC. An iPhone photo in HEIC must
be sent as JPEG; the message says so.

**Checks before anything is stored:** permission, size, extension **and** actual content. The type is read from the bytes, never taken from the browser, and must fit the
extension. Images must be readable and within a pixel limit, which stops small files that unpack to huge ones. PDFs with a password are refused,
because they cannot be scanned. Uploads are limited per person and per organization.

A file is **not** rewritten or compressed, because then it would no longer be the original. So active content in a PDF and the location stored in a phone
photo stay in it. That is one reason why files are only downloaded, not shown in the browser, and count as sensitive unless someone decides otherwise.

**States**

| State | When | Opened or accepted? | What happens |
|---|---|---|---|
| Waiting | Uploaded, not yet scanned | No | Scanned within about a minute |
| Clean | Nothing found, by a scanner with current signatures | Opened: yes. Accepted: by a person | |
| Infected | Something found | No, by nobody | The bytes are deleted at once, unless the file was clean before (D5). Uploader, time, checksum and finding stay. The administrator is told |
| Not scannable | Damaged, encrypted or over a scanner limit | No | Bytes deleted after 7 days; the uploader can send another file |
| Failed | Error or timeout | No | Tried again 5 times over a day, then an administrator must act |
| Scanner unavailable | Down, or signatures older than 3 days | No | Files stay waiting, and administrators see a warning. **Never treated as clean** |

- The scanner reads the stored bytes and compares their SHA-256 with the uploaded ones. It is compared again at every download.
- The scan result is written by a **separate database role**, `charity_scanner`. The application's role cannot write it, so a mistake in the application, or direct SQL as
  that role, cannot declare a file clean.
- By default, ClamAV may let a file pass that is over its limits or encrypted, without a warning. Its settings must report both. This is from my knowledge, not checked against the version
  you would install, so tests must prove it on that version.
- Recent files are scanned again nightly for 30 days, because new signatures may find what was missed. If one is found, downloading stops and an administrator is told.
  An acceptance already given stays in the history and is marked as doubtful.
- ClamAV asks for [at least 3 GiB of memory](https://docs.clamav.net), without other programs on the server. **This is likely the largest cost of 6D.**
- It must be reachable only on the server itself, not over the network.
- Files are not sent to online scanning services: that would give receipts with names to a third party.

A scan is one safeguard. ClamAV misses new or targeted malware, so people still need protection on their own computers.

## 5. Who may do what

Every permission also needs access to the transaction, as today: its organization, its branch, and an account that the person was assigned to or may oversee.

| New permission | Allows |
|---|---|
| `financial_documents.view` | See that documents exist, their state, and open those not marked sensitive |
| `financial_documents.view_sensitive` | Also see original file names and open sensitive ones |
| `financial_documents.upload` | Add documents, and remove one's own while that is allowed |
| `financial_documents.accept` | Accept or reject documents that others uploaded; also needs `view`, and `view_sensitive` for sensitive ones |
| `financial_documents.delete` | Request or confirm the permanent deletion of a file (section 7) |
| `financial_documents.manage_rules` | Set requirements and the retention period; also needs organization-wide access |

**Suggested roles.** They are examples; nobody receives these permissions automatically except Organization Administrators, as with earlier modules.

| | View | Sensitive | Upload | Accept | Delete | Rules |
|---|---|---|---|---|---|---|
| Organization Administrator | Yes | Yes | Yes | Yes | Yes | Yes |
| Cashier or recorder | Yes | No | Yes | No | No | No |
| Finance manager (posts) | Yes | Yes | Yes | Yes | No | No |
| Auditor | Yes | If needed | No | No | No | No |
| Social worker, approver of assistance | No | No | No | No | No | No |

**Also for administrators, and enforced by PostgreSQL:** nobody accepts a document that they uploaded, or for a transaction that they recorded. Whoever posts may
also accept, so **two people are enough**, as today. A charity where only one person handles finance cannot use "before posting".

**Sensitive by default.** Each new document is sensitive, because receipts usually show names, signatures or phone numbers. Someone with `view_sensitive` who did not upload it can
mark it as ordinary, for example an electricity bill. For assistance payments, that is not possible. An uploader without `view_sensitive` can therefore not open
their own file again.

**Beneficiaries' documents do not belong here.** National IDs, medical reports and assessments are not proof of a payment. The screen and guide must say so; the software cannot detect it.

**Downloads:** the application checks session, permission, branch, account and scan state **each time** and then sends the file as a download, never as a page. It is not kept in shared caches. There is no
link that works without signing in. This is safer than a short-lived link, which anyone who receives it can use until it expires. After a move to
object storage it can stay so, or use links of at most 60 seconds, created after the same check.

**History:** each upload, scan result, opening, refused opening, acceptance, rejection, replacement and deletion is recorded with person and time. If an
opening cannot be recorded, the file is not sent. File names and contents are never recorded there. A copy that someone downloaded is outside
our control; the history only shows who opened it.

## 6. Requirements, and how they fit finance

### Rules

A rule has a type of transaction, an amount from which it applies, and one of three modes. The rule with the highest amount that is reached applies.

| Mode | Posting | Afterwards |
|---|---|---|
| **None** (when no rule exists) | Allowed | Documents can still be added |
| **Follow up** | Allowed | Listed as missing until one is accepted, with the number of days. Changed after the review of 6D.4: or until it is corrected as a mistake |
| **Before posting** | Refused by PostgreSQL without an accepted document | |

- **There is no "post anyway" button.** An exception for urgent cases becomes the usual way. If the evidence normally comes later, "follow up" is the right mode.
- If the scanner is down for long, someone with `manage_rules` can change the mode. That is recorded for good.
- Rules are never edited, only replaced by newer ones. The one in force **at the moment of posting** counts, also for drafts recorded earlier.
- An acceptance is for the draft as it was. If its amount, date, account or anything else changes, it no longer counts and must be given again.

### By type

| Type | Modes possible | Suggested start |
|---|---|---|
| Expense | All | "Follow up" from 0; "before posting" from an amount you choose |
| Income | All. "Before posting" means that someone else must accept, although income can otherwise be posted by one person | "Follow up" |
| Transfer | All | "Follow up": deposit slip or signed handover |
| Opening balance | All | "Follow up": bank statement or signed cash count |
| Refund | None or "follow up" | "Follow up" |
| Reversal of a mistake | None only, because its written reason explains it | None |
| Payment of assistance | None or "follow up" | "Follow up": signed receipt or transfer slip |

**Why assistance and refunds never wait:** the money has already changed hands. Refusing to record it would make the books wrong. A delivery and its payment also stay one step, as
decided. The approval of the request remains the control before the money is given.

### Posting

Posting locks the transaction, as today. PostgreSQL then checks, in the same step, which rule applies and whether a clean, accepted document for **this version** exists, and saves the result: rule, mode, met or missing.
If that fails, nothing is posted. Accepting, rejecting and removing a document lock the same transaction first, and changing a rule waits for postings that have begun. So
no document can disappear between check and posting.

Files are not part of a database transaction. So a file is written **first** and its record afterwards. If that fails, only an unreadable file without a record is left, which a clean-up removes after a day. The opposite, a record without its file, cannot result from a failed upload.

### Existing and older transactions

Transactions posted before the first rule are **not** listed as missing evidence. They show "no requirement at that time". Documents can be added to them. Nobody has to upload old paper, and no
old record is changed.

### Closed periods and reversals

- A document **can** be added to a posted transaction in a closed period, because it changes no figure. It shows when it was added and that the period was already closed.
- Closing shows how many documents are missing in those days, and does not refuse. Refusing could keep books open for months because of one lost receipt.
- A reversal does not touch the original's documents. Both keep their own.
- The existing reports stay as they are. "Missing documents" is a new list.
- If an accepted document turns out to be wrong after posting, it is marked as withdrawn, with a reason. The transaction then counts as missing evidence again. It is **not** reversed automatically: a person decides that.

### Alternatives considered

| Alternative | Why not |
|---|---|
| Uploading is enough, without acceptance | Any picture would satisfy the rule. Contradicts your design principle |
| Acceptance by a third person, neither recorder nor poster | Stronger, but small charities would need three people for each expense |
| One document for several transactions | Practical for invoices paid in parts, but one receipt could cover two payments unnoticed. First version: one document, one transaction. The person who accepts is warned if the same file is already used in the organization, without details that they may not see. A new photo of the same receipt is **not** noticed |

## 7. Keeping and deleting

### What I found about the law. This is not legal advice

- **Tax:** books and supporting documents are kept [five years after the tax return is filed](https://www.pwc.com/m1/en/tax/documents/2020/egyptian-government-issues-unified-tax-procedures-law-no-206-2020.pdf) (PwC's summary of Law 206 of 2020).
- **Associations (Law 149 of 2019):** they must keep records of [expenses, bank accounts and donations](https://www.mondaq.com/terrorism-homeland-security-defence/1449102/overview-of-law-governing-non-governmental-organizations-in-egypt). **I found no period in years**, and could not open the text of the regulations.
- **Personal data (Law 151 of 2020):** the time to comply [ended on 1 November 2026](https://www.aoshearman.com/en/insights/ao-shearman-on-data/egypt-personal-data-protection-law-grace-period-ends-and-full-compliance-is-required). Summaries by law firms, which I saw only as search extracts, say that
  [data about children always count as sensitive](https://chambers.com/practice-guides/guides/data-protection-privacy-2026/egypt/law-and-practice), that sensitive data and storage abroad need a licence, and that a breach is reported within 72 hours. I found
  no answer on whether charities are exempt or whether financial data count as sensitive.

**This last point concerns the whole platform, not just documents:** it already holds beneficiaries' data. A lawyer should look at it before go-live, wherever the server is.

### Rules

- **Nothing is deleted automatically** in the first version. Each organization sets a period; documents past it appear in a list, and people decide.
- **Suggested minimum: 5 full financial years after the year of the transaction.** That may be too short, because the tax period starts only with the return. A lawyer or accountant must confirm it.
- A case under dispute or audit can be put on hold, which prevents deletion.

| Situation | What happens |
|---|---|
| Wrong file, transaction still a draft | The uploader removes it. The file is recoverable for 30 days, then deleted |
| Wrong file, transaction posted | It is withdrawn with a reason, and a new one is added. The old one stays, but no longer counts |
| Draft cancelled | Its documents stay for one year, then appear in the list |
| Posted or reversed | Kept for the full period, both sides |
| **A file that must not be here**, such as a stranger's ID | **Permanent deletion** also after posting: one person requests, another confirms, with a reason. The bytes go; the record of who, when, checksum and why stays. If it was required evidence, it counts as missing again |

The database refuses to delete the record itself in all of these cases.

### Backups

- **Order:** the database first, then the files. Then every file the backup names is in it.
- **Deleted files remain in older backups** until those expire. Suggested: backups kept at most 90 days. Tell people so when they ask for deletion.
- A list of permanent deletions is kept **outside** the backup and applied again after a restore. Otherwise a deleted ID comes back.
- **After a restore, the clean-up of files without a record must stay off** until the comparison is done: files uploaded since the backup would look like leftovers and be deleted.
- Restoring needs database, files and key. The present guide covers only the database and must be extended.
- Storage that forbids any deletion protects against attackers, but also prevents deleting a file that must go. So it suits short-lived backups, not the files themselves.

## 8. Database and API outline

All tables have forced row-level security and foreign keys that include the organization.

| Table | Content | Changes allowed |
|---|---|---|
| `documents` | Place, file name, type, size, SHA-256, key used, uploader, sensitive or not | Only the sensitivity, and removal or deletion marks |
| `document_scans` | Result, scanner and signature version, time | Only added, only by `charity_scanner` |
| `financial_transaction_documents` | Which document belongs to which transaction; one each | Only added |
| `financial_document_decisions` | Accepted, rejected or withdrawn; by whom, reason, version of the draft | Only added |
| `financial_document_rules` | Type, amount, mode, valid from, by whom | Only added |
| `financial_evidence_checks` | At posting: rule, mode, met or missing | Only added, by PostgreSQL |
| `document_events` | History of access and changes | Only added |

`financial_transactions` gets **no new column**. It gets one more trigger, which can only refuse a posting and save its check. The existing triggers stay as they are.

| Request | Purpose |
|---|---|
| `POST /financial-transactions/{transaction}/documents` | Upload. A `client_reference` prevents a double upload |
| `GET /financial-transactions/{transaction}/documents` | List with states |
| `GET /financial-documents/{document}/file` | Download |
| `POST /financial-documents/{document}/accept`, `/reject`, `/withdraw` | Decide |
| `POST /financial-documents/{document}/remove` | Remove one's own from a draft |
| `POST /financial-documents/{document}/deletion`, `/deletion/confirm` | Permanent deletion by two people |
| `PATCH /financial-documents/{document}/sensitivity` | Mark as ordinary or sensitive |
| `GET /financial-documents/missing` | Missing evidence for one's accounts |
| `GET`, `POST /financial-document-rules` | Requirements |

Packages: none for the first version. Object storage later needs Laravel's official S3 adapter. ClamAV is a system program.

## 9. Threats and failures

| Threat or failure | Answer | What remains |
|---|---|---|
| Harmful file | Allowed types, scan, download only | New malware; protection of each computer is needed |
| File disguised as a PDF or image | Type from content, no display in the browser | A file valid as two types; it is still only downloaded |
| Access by another organization or branch | Row-level security, the same account check as for transactions, tests | A mistake in a new query; tests must cover each request |
| A guessed or forwarded address | Random IDs, sign-in and check each time | A colleague with a valid session |
| A stolen disk, bucket or file backup | Encrypted, key elsewhere | Someone who controls the running server has both |
| Database backup stolen | It holds file names and history, not the files | Its own encryption is needed |
| Forged receipt | Someone else must accept; the history shows who | **Not solved by software** |
| Same receipt used twice | Warning for the identical file | A second photo |
| Payment split to stay under the amount | The rule from 0 lists each part as missing | Someone has to read the list |
| Two people work together, or one uses two sign-ins | The history | Same limit as for posting today |
| Loosening a rule, posting, tightening it again | Every rule is kept, and each posting saves the rule used | Noticed afterwards, not prevented |
| Direct SQL as the application's role | Cannot write scan results, change decisions or post without the required evidence | It can name any person as the one who accepts. The same open limit as in the go-live requirements for approvals |
| Scanner down | Files wait; "before posting" waits as well | Work can stop. Warning after 15 minutes |
| Disk full | Uploads are refused before that, at 85% | PostgreSQL shares the disk unless files have their own. **Recommended: their own** |
| File missing or changed | Checksum; a nightly check compares records with files | Restore it from the backup |
| Key lost | A tested second copy | **All documents are lost** |

## 10. Phases and tests

Each phase is authorized on its own, and reviewed before the next. The tables for decisions, rules and checks of evidence come in 6D.4, together with what
protects them.

| Phase | Content | Done when |
|---|---|---|
| **6D.1 Foundation** | Tables, roles, permissions, encrypted storage | Isolation tests pass as `charity_app`; direct SQL is refused |
| **6D.2 Upload and scan** | Upload, scanner, states | No path opens a file that is not clean |
| **6D.3 Access** | List, download, sensitivity, history | Every request refuses a wrong organization, branch, account and permission |
| **6D.4 Acceptance and rules** | Accept, reject, rules, posting check, missing list | Races are proven with separate connections; all earlier finance tests pass unchanged |
| **6D.5 Keeping and restoring** | Removal, deletion, holds, backup and restore guide | A restore of database, files and key was carried out with invented data |
| **6D.6 Independent review** | Separate review of all of it | Findings decided |

**Tests**

- PostgreSQL only, as the application's role. Every new protection is also removed once, to see that a test notices.
- Scanning runs against a **real ClamAV**, with the harmless EICAR test file, created during the test. A replacement stands in only for "down", "slow" and "error".
- Disguised files, wrong types, damaged and encrypted PDFs, huge images, and names with `../`, control characters and Arabic.
- Two people at once: accept and edit, accept and post, remove and post, change a rule and post.
- A crash between writing the file and its record. A failed posting leaves nothing.
- Rollback refuses once there is a document, and the test shows that the earlier migrations are not undone first.
- Only invented files, made by the tests. No real receipts.

## 11. Decisions

| | Question | Approved |
|---|---|---|
| **D1** | Where are files stored at first? | Private, encrypted folder on the server. This departs from the approved architecture, which names object storage |
| **D2** | Encrypt files in the application as well as the disk? | Yes, with a tested second copy of the key |
| **D3** | Which files? | PDF, JPEG, PNG; 10 MB each; 10 per transaction. Approved with 6D.4: unusable files do not count among them, but with them there are at most 30 |
| **D4** | How are files scanned? | ClamAV on the server with its own database role; no scan, no access |
| **D5** | What happens to infected files? | Delete the bytes at once, keep the record. Approved with 6D.3: a file that was clean before is blocked, but its bytes are kept |
| **D6** | Who accepts? | Neither the uploader nor the recorder. The poster may |
| **D7** | Are documents sensitive by default? | Yes. Always for assistance |
| **D8** | Can a transaction be posted without required evidence? | Not in "before posting", without exceptions. "Follow up" allows it and lists it |
| **D9** | Does a missing document ever stop assistance, refunds or reversals? | No |
| **D10** | Do missing documents prevent closing a period? | No, they are shown |
| **D11** | How long are documents kept? | At least 5 full financial years after the transaction's year, nothing automatic, **to be confirmed by a lawyer or accountant** |
| **D12** | Permanent deletion of evidence for posted transactions? | Only for files that must not be here, by two people |
| **D13** | How long are backups kept? | At most 90 days |
| **D14** | One document for several transactions? | Not in the first version |

**Still open, for the owner of the platform:**

1. In which country is, or will be, the server? And the backups?
2. Can the server have at least 3 GiB of additional memory for the scanner?
3. From which amount should an expense need a document **before** posting? It can stay open until 6D.4, because each organization sets its own.

**For a lawyer or accountant:** the period for keeping documents, the licences under Law 151, whether scanned copies are enough or the paper must be kept too, and what a charity must tell people whose names
are on receipts. Until they answer the third, **tell charities to keep the paper originals.**

## 12. What I could not check

- The original texts of the laws and most of the linked pages: they cannot be opened from here. I relied on search extracts, some of which disagree on details.
- The behaviour of ClamAV on your server. Prices are from comparison sites and change.
- Your hosting: I do not know its size, place or present backups.

Further reading: [OWASP on file uploads](https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html),
[comparison of storage prices](https://tech-insider.org/backblaze-b2-vs-wasabi-vs-s3-2026/),
[Egypt's data protection regulations](https://cms.law/en/are/legal-updates/egypt-s-pdpl-executive-regulations-issued-one-year-compliance-countdown-begins).
