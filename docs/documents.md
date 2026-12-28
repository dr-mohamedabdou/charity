# Financial documents

Receipts, invoices and other evidence for financial transactions. The approved design, with its reasons, is in
[financial-documents-design.md](architecture/financial-documents-design.md). Code: `app/Domain/Documents`.

**Files can be uploaded, are scanned, can be downloaded, count as evidence once someone accepted them, and can be removed, deleted and restored (phases 6D.1 to 6D.5).**
**This is not permission to use real documents.** The independent review (6D.6), by another AI agent, found mistakes that were fixed since. A second review of those fixes found smaller ones, and so did a review of all of Milestone 6, also fixed. All reviews were by AI agents, and nobody has reviewed the last fixes yet. And for each installation someone must have set up
[backups of the files, the key and the list](#backups), carried out [one restore](#after-going-back-to-a-backup) with them, and had the
[period](#how-long-documents-are-kept) confirmed.

| Built | Not built yet |
|---|---|
| Tables, isolation between organizations, permanent history | Any screen: all of this is only an interface for one |
| Encrypted files outside the web root | A program that makes backups. This guide only says what they must contain |
| Uploading, with checks of the content | Messages to people when something waits for them |
| Scanning with ClamAV, through a database role that alone can save results | |
| Removing leftovers, warnings | |
| Lists, downloads, marking as ordinary, showing the history | |
| Acceptance, rules, the check when posting, the list of missing evidence | |
| Removing from a draft, deletion by two people, holds, a period, going back to a backup | |

## Three facts, kept apart

**Uploaded** is a row in `documents`. **Scanned** is what `document_states` shows. **Accepted** is [a person's decision](#evidence). None follows from another,
and "clean" says only that a scanner found nothing it knows.

| State | When |
|---|---|
| `waiting` | No scan yet |
| `clean` | The latest result, with signatures at most 3 days old at that time |
| `unscannable` | The latest result |
| `infected` | Any scan ever found something; a later one does not undo it |
| `failed` | Only failed attempts so far. A failed scan after another result changes nothing |
| `removed` | The uploader [took it out of a draft](#removing-and-deleting), whatever the scan said |
| `deleted` | Two people decided it, or it was removed 30 days ago. This counts above all others, and at once, even if the file is still there for a minute |

New code must take the state from `document_states` and allow only `clean`.

## Uploading

`POST /financial-transactions/{transaction}/documents` with `file` and `client_reference`. It needs `financial_transactions.view` and `financial_documents.upload`,
and access to one of the transaction's accounts. Drafts and posted transactions accept documents, cancelled ones do not. The name of the file is returned only with
`financial_documents.view_sensitive`.

`FileInspector` decides from the bytes. The ending of the name must fit, and what the browser says is ignored.

| Refused | How it is noticed |
|---|---|
| Everything but PDF, JPEG and PNG | The first bytes |
| Incomplete and damaged images | The parts of the file are followed to its end; PNG also has checksums. A photo without its end mark is refused even if some programs show it |
| Images over 100 million pixels | The size in the header. Nothing is unpacked |
| Incomplete PDFs | The end is missing. **Damage in the middle is not noticed** |
| PDFs with a password or restrictions | They have an entry `/Encrypt` |
| More than 10 MB, or more than ten for a transaction | Before anything is saved. Files that are `infected`, `unscannable`, `removed` or `deleted` do not count among the ten, but with them there are at most 30. If a later scan can read unscannable ones after all, a transaction can have more than ten usable documents |
| More than 30 attempts a minute by a person, or 600 saved an hour by an organization | Refused attempts do not count for the organization |
| Everything, once the disk is 85% full | `DOCUMENTS_MAX_DISK_USAGE` |

A PDF may still contain scripts, links or other files. So it is only offered for download, never shown inside the application's pages.

## Scanning

`php artisan documents:scan` hands waiting files to ClamAV's daemon over a socket on the same server. It uses only the role `charity_scanner`.

| What happens | Then |
|---|---|
| Nothing found | `clean` |
| Something found | `infected`. The file is deleted at once; the record stays, with what was found |
| Something found **later**, in a file that was clean before | `infected`, so blocked. The encrypted file **is kept**: it may be evidence, and the finding may be wrong |
| Encrypted, or beyond a limit of ClamAV | `unscannable`. The nightly run and `--again` try it once more. The file is deleted after 7 days if it never was clean, unless its transaction is [on hold](#removing-and-deleting) |
| No answer about this file, not enough time, or the file cannot be read | `failed`. Four more attempts within a day, then only with `--again` |
| The key is missing or wrong | Nothing is recorded, and files keep waiting |
| ClamAV is off, its signatures are missing or almost 3 days old, or its settings hide something | Nothing is recorded, and files keep waiting |

Before trusting it, each run that has work gives ClamAV three harmless files: the EICAR test file, an encrypted PDF, and one that unpacks to 30 MB. **This
shows that it runs with the right settings, not that it finds every virus.** No scanner does.

Organizations take turns, one file each, also from one run to the next. If the time was not enough to look at every organization, the next run goes on with the
others, and the security log says `document_scanner.out_of_time`. The nightly run begins with the files whose last scan is longest ago, and also says so if some of them are left. If that is there often, raise `--seconds` in the service.

`GET /financial-documents/scanning` shows people with `financial_documents.manage_rules` and access to the whole organization how many files wait, whether one has
waited for more than 15 minutes, how many were given up, and how many were ever infected, also if they were removed or deleted since (`is_infected`); and the last 50 that are blocked, with their transactions. Only the
numbers cover the whole organization: a document is named only to people who may see the documents of its transaction. The security log says `document_scanner.unavailable` at most
every 15 minutes, only while files wait; `document_scanner.crashed` for anything unexpected; and `financial_document.contents_not_deleted` if an infected file
could not be deleted. **Nobody gets a message**: there is no mail or notification in this system yet.

## Lists and downloads

| Request | Needs, besides access to one of the transaction's accounts |
|---|---|
| `GET /financial-transactions/{transaction}/documents` | `financial_transactions.view`, `financial_documents.view` |
| `GET /financial-documents/{document}/download` | The same; `financial_documents.view_sensitive` for a sensitive one; and the state `clean` |
| `GET /financial-documents/{document}/history` | The same as for the download, but in any state |
| `POST /financial-documents/{document}/sensitivity` with `is_sensitive` | The first two, and `financial_documents.view_sensitive` |

One account must open the transaction with all permissions: they are not added up from different branches.

- **The list** shows all documents of a transaction, also those that this person cannot open: `state`, `can_download`, `is_sensitive`, and `is_added_after_closing` if the
  day of the transaction was already closed when the document came. Without `view_sensitive`, names of files are left out, and a download is called `document-….pdf`.
- **A download** is decrypted, and compared with the checksum of the upload, each time. It leaves only after its record is saved for good; if that fails, nothing is sent. `HEAD` is refused, because nothing would be sent. It
  is never shown as a page, nor kept by the browser or a shared cache. There are no links that work without signing in. At most 60 attempts a minute for each person.
- **A copy that someone downloaded is outside our control.** The record says that a file was sent, not that it arrived or was read.
- **Refused downloads** are recorded too, except beyond the 60 a minute, and if the document belongs to another organization: there it does not exist. A file that is missing or damaged gives an error, and
  `financial_document.unreadable` in the security log.
- **Sensitive** is every new document, even for its uploader. Someone else with `view_sensitive` can mark it as ordinary, but never for assistance or
  money that came back from it. Anyone with `view_sensitive` can mark it as sensitive again. `document_sensitivity` shows what counts; new code must take it from there, not from the column
  `documents.is_sensitive`, which only says how a document began.
- **The history** shows people by ID, and the results of scans.

**Found infected later:** nobody can open the file any more, administrators included, and the administrators' overview shows it with `was_clean`. The encrypted
content is kept, which was approved as an exception to deleting infected files at once. Whoever downloaded it before is in the history; tell them.

## Evidence

| Request | Does |
|---|---|
| `POST /financial-documents/{document}/accept` with `version` | Makes a clean document count for its transaction. The version is that of the transaction, as the person saw it |
| `POST /financial-documents/{document}/reject` with `reason` | Says that it is no evidence. Also takes back an acceptance, as long as the transaction is a draft |
| `POST /financial-documents/{document}/withdraw` with `reason` | For accepted evidence that turns out to be wrong after posting. It never counts again; upload another one |
| `GET /financial-transactions/{transaction}/evidence` | `mode`: for a draft what is needed now, for a posted one what was needed then. It needs only `financial_transactions.view`. With `financial_documents.view` also `has_evidence`, whether there is some now, and `was_met_at_posting` |
| `GET /financial-documents/missing` | Posted transactions of one's accounts that need evidence and have none, oldest first |
| `GET`, `POST /financial-document-rules` with `kind`, `amount_from`, `mode` | The rules, all there ever were, and a new one |

**Accepted does not mean genuine.** A forged receipt can pass the scan and be accepted by mistake.

- **Who decides:** someone with `financial_transactions.view`, `financial_documents.view` and `financial_documents.accept`, for a sensitive document also
  `financial_documents.view_sensitive`, and access to one of the transaction's accounts. **Never whoever uploaded it or recorded the transaction**, administrators
  included. Whoever posts may decide too, so two people are enough. Nothing checks that they opened the file; the history shows whether they did.
- **An acceptance is for the draft as it was.** After any change to the draft it no longer counts, and must be given again.
- The latest decision counts, and all of them stay in the history. A rejected document can be accepted after a second look.
- If the scanner finds something later, or can no longer scan the file, the acceptance stays in the history but does not count: `decision` is `accepted` and `is_evidence` is false.
- `is_same_file_used_elsewhere` warns whoever may decide that the identical file belongs to another transaction that was not cancelled. **A new photo of the same receipt is not noticed.**
- `reason` is shown to people who may open the document.

### Rules

Without a rule, nothing is asked for. Each organization adds its own, with `financial_documents.manage_rules` and access to the whole organization.

| `mode` | Posting | Afterwards |
|---|---|---|
| `none` | Allowed | |
| `follow_up` | Allowed | Listed as missing until a document is accepted |
| `before_posting` | **Refused by PostgreSQL** without accepted evidence. No permission changes that, but see [what it cannot prevent](#what-before_posting-cannot-prevent) | Listed if the evidence is withdrawn |

| `kind` | Which | Modes |
|---|---|---|
| `income`, `expense`, `transfer`, `opening_balance` | Those types, except what follows | All |
| `refund` | Money that came back, also from assistance | `none`, `follow_up` |
| `assistance` | Payments of assistance | `none`, `follow_up` |
| | Corrections of mistakes need no document. Their written reason explains them | |

- **The rule with the highest `amount_from` that is reached applies.** For example `follow_up` from 0 and `before_posting` from 5000.
- Rules are never changed or removed. A new one for the same kind and amount replaces the old one; to take back a step, give it the mode of the step below.
- **The rule at the moment of posting counts**, also for drafts recorded earlier. A later one changes nothing for what is posted, and what was posted before the first rule is never listed.
- Money for assistance and refunds has changed hands already, so recording it never waits.
- With `before_posting` for income, someone else must accept, although one person can otherwise post it.
- A charity where only one person handles finance cannot use `before_posting`.
- If the scanner is down for long, nothing can be accepted. Someone can add a rule with `follow_up` meanwhile; that stays on record.
- A mistake whose correction is posted leaves the list: nobody has a receipt for it. A refunded transaction stays, with `is_reversed`, until a document is accepted.

#### What `before_posting` cannot prevent

It applies to the kinds that it was set for. **Refunds never wait**, and may leave another account than the one that received the money. So one person could record and post an invented income,
and with a second person's posting "refund" it from another account, without any document. Whoever uses `before_posting` for expenses or transfers should have **at least `follow_up` for
`income` and `refund`**, so that both appear in the list of missing evidence, and look at it.

**Closing the books** does not wait for evidence. Its answer says in `missing_evidence` how many transactions of the days just closed still lack it, in the whole
organization. Documents can be added and accepted afterwards, because they change no figure.

## Removing and deleting

| Request | Does |
|---|---|
| `POST /financial-documents/{document}/remove` | Takes a wrong file out of a draft. Only its uploader can, with the permissions for uploading |
| `POST /financial-documents/{document}/restore` | Brings it back within 30 days, or later as long as the transaction is [on hold](#removing-and-deleting) and the file is there, unless the draft was cancelled. Anyone who may upload to the transaction. A place among the ten must be free |
| `POST /financial-documents/{document}/deletion` with `ground`, `reason` | Asks for permanent deletion |
| `POST /financial-documents/{document}/deletion/confirm` with `request_id` | **Another person** confirms it. This is final. Refused if whoever asked has lost the permission or the account since: decline it, and ask again |
| `POST /financial-documents/{document}/deletion/decline` with `request_id`, `reason` | Declines it; also whoever asked. It can be asked for again |
| `GET /financial-documents/deletion-requests` | What waits for a second person, in one's accounts, oldest first |
| `GET /financial-documents/past-period` | Documents that [need not be kept any longer](#how-long-documents-are-kept) |
| `GET`, `POST /financial-transactions/{transaction}/document-hold` with `is_on_hold`, `reason` | Whether the documents of a transaction are on hold, and the history of that; places or releases it |
| `GET`, `POST /financial-document-periods` with `years` | The period of the organization, all there ever were, and a new one |

- **Removed** documents count for nothing: they are no evidence and nobody can open them. After 30 days the file is deleted by itself. Once a transaction is posted, its
  documents cannot be removed; accepted evidence that is wrong is [withdrawn](#evidence).
- **Permanent deletion** needs two people, each with `financial_transactions.view`, `financial_documents.view` and `financial_documents.delete`, for a sensitive document also
  `financial_documents.view_sensitive`, and access to one of the transaction's accounts. Administrators are no exception. It works for posted transactions as well.
  `ground` is `must_not_be_here`, for a document that should never have been uploaded, or `period_over`. With `must_not_be_here` nothing makes them wait for the end of the period, **so only
  these two people prevent the deletion of evidence that the law asks to keep.** Give the permission to few, and not to people who record or post.
- **What happens then:** nobody can open the document from that moment. The next run of `documents:scan`, usually within a minute, deletes the file and replaces the name of the file in the record by `deleted`, because
  names often name people. If the timers do not run, the file stays. The record, its checksum, who uploaded and accepted it and why it was deleted
  stay for good. So **do not write personal details into the reason.** The transaction does not change, but
  if a rule asks for evidence, it is listed as [missing](#rules) again.
- **Deletion does not reach** copies that someone downloaded, nor [backups](#backups): there the file remains until they are deleted.
- **On hold**, nothing of the transaction is removed or deleted, not even what was decided before, until the clean-up program has recorded the deletion. From then on the document is `deleted`, and a hold comes too late, even if the file itself could not be deleted yet. **One exception:** a file in which the first scan finds something is deleted at once all the same. For a dispute or an audit. It needs
  `financial_documents.manage_rules` for the whole organization, and the right to see the transaction's documents. A hold covers only this transaction, not its reversal.

### How long documents are kept

**Until an organization sets a period, nothing of a posted transaction counts as no longer needed.** A period is at least 5 years, the approved starting point. **An accountant or lawyer must confirm for each organization
how long is right**; this software does not know the law. The latest period counts, for all documents.

| Transaction | Kept until |
|---|---|
| Posted | Its date plus the years of the period **and one more**, because the period begins with the end of the financial year, and nobody told the system when that is. If it was reversed, the date of the later of the two counts for the original |
| Cancelled | One year after the cancellation, whatever the period |
| Draft | No end |

`kept_until` in the list of documents shows it. **Nothing is deleted because its time is over**: such documents only appear in `past-period`, and two people decide, with the ground `period_over`.

### The list of deleted documents

Before a file is deleted, its ID is written to a list, `DOCUMENTS_DELETION_LIST`. **Going back to a backup would otherwise bring back what people had deleted.** It holds a time, the ID of the organization and that of
the document. If it cannot be written, for example because the disk is full, or a line of it cannot be read, nothing that people decided is deleted for any organization; `documents:scan` ends with an error, and the security log says `financial_document.contents_not_deleted`. It must not be inside
`DOCUMENTS_ROOT`. Never shorten it, and never replace it by an older copy. While the database
still knows the deletions, the next run adds what is missing on the list, and `documents:check` names it as `not listed`. After going back to a backup, the database does not know them: then only the list does.

### In the security log

`financial_document.removed`, `.restored`, `.deletion_requested`, `.deletion_declined`, `.deletion_confirmed`; `financial_document_hold.placed`, `.released`;
`financial_document_period.set`; and from the program that deletes `financial_document.contents_deleted` or `.contents_not_deleted`.

## Leftover files

If an upload fails between saving the file and its record, the file is removed; if the server stops just then, it stays. `php artisan documents:clean-up`
moves files that are more than a day old and have no record to `.set-aside` in the same folder, and deletes them 30 days later.

After going back to a backup, files uploaded since then look just like that. So the command changes nothing

- until someone confirms, with `--accept-database`, that the files belong to the present database, and again whenever the database is another one;
- if a file without a record had one before. After a snapshot of the disk or server is restored, the database looks like the same one, so each file is marked, by the
  permissions `0400`, once the scanner or this command has seen its record. `--accept-database` removes the mark from files without a record, which are then leftovers;
- if more than 100 files have no record. Compare them with the records first. If they are leftovers, confirm their number, for example `--leftovers=140`.

A file that this user cannot move is named in the security log as `document_file.not_set_aside`. The others are set aside all the same, but the command ends with an error.

A file uploaded just before the snapshot was restored, and seen by neither, is set aside like a leftover. Moving it back within 30 days saves it.

## Enforced by PostgreSQL

Row-level security is forced on `documents`, `document_scans`, `financial_transaction_documents`, `document_events`, `financial_document_decisions`,
`financial_document_rules`, `financial_evidence_checks`, `document_keeping_steps`, `financial_document_holds`, `financial_document_periods` and `document_erasures`. No row can be changed or
deleted by the application, and times are set by PostgreSQL. The one exception: a trigger replaces the name of a file that was deleted.

| Rule | By |
|---|---|
| The application cannot save the result of a scan | Only `charity_scanner` has the privilege, and the application's role cannot become it |
| The scanner sees neither file names nor who uploaded, and of other tables only the IDs of organizations; of removals, deletions and holds only what and when, not who or why | Privileges for single columns, and one function |
| A result belongs to exactly the uploaded bytes | Foreign key that includes the SHA-256 |
| PDF, JPEG or PNG, up to 10 MB; no path in the name | Constraints. They check what is recorded, **not** the file itself: `FileInspector` does that |
| A document belongs to one transaction, for good | Primary key, and a check at the commit |
| At most ten for a transaction, and 30 with those that cannot be used, also at the same moment | Trigger with a lock |
| Only a clean document is accepted, for the present version, by someone with the permissions who neither uploaded nor recorded | Trigger that locks the draft |
| Every change to a draft raises its version | Trigger. Otherwise direct SQL could change the amount after an acceptance |
| No posting without the evidence that a rule asks for; and what was asked for is saved | Trigger when posting. The application cannot write that record by itself |
| A new rule waits for postings that have begun, and later ones wait for it | Lock |
| New documents are sensitive | Default that the application cannot choose |
| Only a clean document has a record of a download | Trigger. The application sends a file only after that record is saved |
| Nobody marks their own document as ordinary, and nobody one for assistance | Trigger, which needs the link to the transaction first; and the view ignores older marks that break this |
| A history has only known events, begins with one upload by the uploader, and each entry is later than the last | Constraint, and trigger with a lock |
| Which mark counts, also of two at the same moment | Trigger with a lock, and one view |
| Only the uploader removes, only from a draft; it comes back only within 30 days or on hold, and if there is room | Trigger that locks the draft |
| Two different people delete, each with the permissions and an account, also the first one still at the confirmation; `period_over` only when it is | Trigger with a lock |
| On hold, nothing is removed, asked for, confirmed or deleted | Triggers with the same lock, also when the scanner's role says that a file is gone |
| Only the program that deletes says that a file is gone, and only if that was decided. `listed`, for after a restore, it can say of any document, also of one on hold | Privilege of `charity_scanner`, and trigger |
| A period is at least 5 years; periods and holds are set by someone with the permission for the whole organization | Constraint and triggers |
| Posted transactions stay as they are | Nothing is added to `financial_transactions` |
| No rollback once there is a document | The migration's `down()` |

**Whom an entry names is not checked**, except for the upload and for marks: direct SQL as the application's role could record a download by somebody else. It could
also accept a document, or ask for and confirm its deletion, in the name of someone who has the permissions. New events must be added
to the constraint `document_events_known_check`.

`charity_scanner` protects against mistakes in the application and against SQL injection. It does **not** protect against someone who controls the server and
reads both passwords.

## The files

`DocumentStore` writes each file once, as `{organization}/{document}`, encrypted with AES-256-GCM, readable only by the operating system's user of the
application. It notices when a file was changed, damaged or exchanged for another one. It checks nobody's rights; whoever calls it must.

The disk `documents` has no web address, unlike Laravel's default `local` disk. Leave `serve` off, and keep `DOCUMENTS_ROOT` outside every folder that the web server delivers.

### The key

Make one, and put the line that it prints into `.env`. The name before the colon is yours to choose, but must be a new one each time:

```bash
echo "DOCUMENTS_KEY=2027a:$(openssl rand -base64 32)"
```

- **Whoever loses the key loses all documents.** Keep a second copy away from the server, apart from the backups of the database and files, and
  check that it is the same.
- To change it, move the old one to `DOCUMENTS_PREVIOUS_KEYS`, separated by commas. It is needed as long as any file uses it.
- Do not use `APP_KEY`.
- Never give another key an old name. The files `.key-…` in the folder hold a fingerprint of each key, not the key, and a wrong one is refused.

## Installing this version

**1. Create the scanner's role before migrating.** The migration refuses to run without it. On a new installation, `database/setup/create-databases.sql` creates it. On an
existing one, run this as a PostgreSQL administrator, with a password of its own. For another database than `charity`, change its name:

```sql
CREATE ROLE charity_scanner LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;
\password charity_scanner
GRANT CONNECT ON DATABASE charity TO charity_scanner;
```

If the role has another name, set `DB_SCANNER_USERNAME` where migrations are run.

**2. Migrate and seed the permissions**, as in the [instructions for finance](finance.md#milestone-6-deployment-instructions). `2027_01_04_000001_create_document_tables`
changes no existing table. `2027_01_05_000001_let_the_scanner_find_tenants` adds only a function,
and `2027_01_06_000001_open_documents` a view and two triggers. The code of 6D.3 needs it: with the older database, uploads and lists fail.
`2027_01_07_000001_strengthen_document_history` replaces that view and one trigger function, and adds a constraint and an index.
`2027_01_08_000001_accept_documents_as_evidence` adds three tables, two views and two triggers on `financial_transactions`. **From then on each posting needs them**,
but nothing else changes until an organization adds its first rule. The code of 6D.4 needs it: with the older database, nothing can be posted.
`2027_01_09_000001_begin_document_histories_with_the_upload` adds one trigger.
`2027_01_10_000001_keep_and_delete_documents` adds four tables, three views and six functions, and replaces the view `document_states` and the function that limits the number of documents. The code of 6D.5 needs
it: with the older database, documents cannot be uploaded, listed or scanned. `2027_01_11_000001_strengthen_the_keeping_of_documents` replaces two of the functions.

**3. Verify.** The query returns 11 rows, all `t`:

```sql
SELECT relname, relrowsecurity AND relforcerowsecurity AS isolated FROM pg_class
WHERE relkind = 'r' AND relname IN ('documents', 'document_scans', 'document_events', 'financial_transaction_documents',
    'financial_document_decisions', 'financial_document_rules', 'financial_evidence_checks', 'document_keeping_steps',
    'financial_document_holds', 'financial_document_periods', 'document_erasures');
```

**4. The key and the folder.** Put `DOCUMENTS_KEY` ([above](#the-key)) and `DOCUMENTS_ROOT` into `.env`. The folder must belong to the application's user of
the operating system, `www-data` in what follows:

```bash
install -d -o www-data -g www-data -m 700 /var/lib/charity/documents /var/lib/charity/deletions
```

Set `DOCUMENTS_DELETION_LIST=/var/lib/charity/deletions/list.txt`, so that a new release does not begin with an empty one. If `DOCUMENTS_ROOT` is a disk of its own, let the empty folder below it belong to root: then nothing is
written there while the disk is missing.

**5. The size of uploads.** In PHP's settings for the web server `upload_max_filesize = 11M` and `post_max_size = 12M`, and in nginx `client_max_body_size 12m`. PHP's
default is 2 MB.

**6. ClamAV.** It needs about 3 GiB of memory of its own. On Ubuntu:

```bash
apt-get install clamav-daemon clamav-freshclam
```

Add these to `/etc/clamav/clamd.conf`, or change them if they are there. Without the first two, ClamAV calls files clean that it could not look into:

```
AlertEncrypted yes
AlertExceedsMax yes
StreamMaxLength 25M
MaxFileSize 25M
MaxScanSize 100M
```

ClamAV writes each file unencrypted to `/tmp` while it scans, and leaves it there if it crashes. Give it a `/tmp` of its own that exists only in memory and only while it
runs, in `/etc/systemd/system/clamav-daemon.service.d/charity.conf`:

```ini
[Service]
TemporaryFileSystem=/tmp:size=512M,mode=1777
```

There must be no line `TCPSocket`: anyone who reaches the port could use or stop the scanner. Then `systemctl daemon-reload` and `systemctl restart clamav-daemon`; it starts
only once `freshclam` has loaded the signatures. `freshclam` must be able to
reach `database.clamav.net` every day. The server's clock should use UTC; otherwise the age of the signatures is wrong by the difference.

**7. The scanner's password** goes into `/etc/charity/scanner.env`, owned by root with mode 600, **not** into `.env`:

```
DB_SCANNER_PASSWORD=...
APP_CONFIG_CACHE=/etc/charity/no-cached-configuration.php
```

The second line is needed because `php artisan config:cache` would otherwise hide the password from the command. The file that it names must not exist. Never run `config:cache` with
the password set.

**8. Run the commands** with systemd, which reads that file as root and starts them as `www-data`. `/etc/systemd/system/charity-documents@.service`:

```ini
[Unit]
Description=Charity documents: %i

[Service]
Type=oneshot
User=www-data
WorkingDirectory=/srv/charity
EnvironmentFile=/etc/charity/scanner.env
ExecStart=/usr/bin/php artisan documents:%i
```

For the nightly second scan, `/etc/systemd/system/charity-documents-recent.service` is the same with `documents:scan --recent` at the end, and `charity-documents-check.service` with `documents:check --contents`. Then four timers, each with its own time and unit:

| File in `/etc/systemd/system` | `OnCalendar=` | `Unit=` |
|---|---|---|
| `charity-documents-scan.timer` | `*-*-* *:*:00` | `charity-documents@scan.service` |
| `charity-documents-recent.timer` | `*-*-* 01:30:00` | `charity-documents-recent.service` |
| `charity-documents-clean-up.timer` | `*-*-* 04:30:00` | `charity-documents@clean-up.service` |
| `charity-documents-check.timer` | `*-*-* 05:30:00` | `charity-documents-check.service` |

```ini
[Timer]
OnCalendar=*-*-* *:*:00
Unit=charity-documents@scan.service

[Install]
WantedBy=timers.target
```

**9. Verify**, then confirm once that the files belong to this database, and start the timers:

```bash
systemd-run --pipe --wait -p User=www-data -p WorkingDirectory=/srv/charity -p EnvironmentFile=/etc/charity/scanner.env php artisan documents:scan --check
```

```bash
systemd-run --pipe --wait -p User=www-data -p WorkingDirectory=/srv/charity -p EnvironmentFile=/etc/charity/scanner.env php artisan documents:clean-up --accept-database
```

```bash
systemctl daemon-reload && systemctl enable --now charity-documents-scan.timer charity-documents-recent.timer charity-documents-clean-up.timer charity-documents-check.timer
```

The first of these also checks the scanner's login to the database, the folder and the keys.

The scanner needs a direct connection to PostgreSQL, or a pooler that keeps one for the whole session. With PgBouncer's `transaction` mode, two runs could scan at the same time.

Keep the password only on the server that scans. Someone who can run programs as `www-data` there can still read it from the running command, so it stops
mistakes and SQL injection, not an intruder on that server.

## Backups

**This software makes no backups.** Whoever runs the server must, every day, of four things. Each is useless or dangerous without the others:

| What | How |
|---|---|
| The database | **First.** `pg_dump` as [described for assistance](assistance.md#milestone-5-deployment-instructions) |
| The files | **Then** all of `DOCUMENTS_ROOT`, with its hidden files `.key-…` and `.database`. In this order each record has its file. The other way round, a file uploaded in between would be missing for good |
| The key | Once, and whenever it changes. **Never together with the files**, or whoever finds the backup can read them. In two places away from the server |
| The list of deleted documents | At least as often as the files, **by itself, and only ever the latest**. If it is missing, a restore brings back what people had deleted, and nobody notices |

- **Encrypt the backups**, and keep the passphrase in two places away from the server and from the backups. In the example below it is also on the server, readable only by root: that protects copies elsewhere, not against someone who controls the server. The files are encrypted already, but the database is not: it has the names of files, reasons and beneficiaries.
- **Delete them after at most 90 days.** Until then a deleted document still exists in them. Tell people who ask for a deletion.
- Where they may be stored, also in which country, is one of the questions for a lawyer in the [design](architecture/financial-documents-design.md).
- One copy must be out of reach of whoever breaks into the server.

An example, all as root, with the passphrase in a file that only root can read. Each makes a new file and gives it its name only once it is complete. **If a command ends with an error, there is no new backup**, so
have someone told:

```bash
(umask 077; set -o pipefail; runuser -u postgres -- pg_dump --format=custom charity | gpg --batch --yes --pinentry-mode loopback --passphrase-file /root/backup-passphrase --symmetric --output database.dump.gpg.part && mv database.dump.gpg.part database.dump.gpg)
```

```bash
(umask 077; set -o pipefail; tar --create --directory=/var/lib/charity/documents . | gpg --batch --yes --pinentry-mode loopback --passphrase-file /root/backup-passphrase --symmetric --output documents.tar.gpg.part && mv documents.tar.gpg.part documents.tar.gpg)
```

**A backup that nobody has restored is only a hope.** Each night, `documents:check --contents` decrypts every file and compares it with its record. It changes nothing, ends with an error if a file is missing or damaged, still there although it was deleted, or not on the list of deletions, and
names it there and in the security log, as `document_file.missing`, `.damaged`, `.not_deleted` or `.not_listed`. If there are too many files for one night, run it with `--contents` once a week and without on the other days. Look at it before old backups are deleted: they may hold the last good copy.

## After going back to a backup

This adds to [Going back to a backup](assistance.md#going-back-to-a-backup). Follow the steps there, with these additions. Put the passphrase of the backups into `/root/backup-passphrase`, readable only by root. **Stop the four timers first**, and start them only at the very end.
Do not run `documents:scan` before [the first scan](#the-first-scan-after-a-restore) either, except with `--check`: it deletes what was decided to be deleted, and **the restored database does not know of a hold, or of a document brought back, since the backup.**

**Before step 2: save the list** of deleted documents from the old server, if it can still be read. It is newer than any copy.

**With step 2: restore the files** into a new, empty folder, never over the old one, from the backup made **right after** that of the database. As root:

```bash
install -d -o www-data -g www-data -m 700 /var/lib/charity/documents-restored
(set -o pipefail; gpg --batch --pinentry-mode loopback --passphrase-file /root/backup-passphrase --decrypt documents.tar.gpg | tar --extract --preserve-permissions --directory=/var/lib/charity/documents-restored) && echo complete
```

**Only if it says `complete`.** Otherwise the backup is damaged or was changed: empty the new folder and use another backup.

```bash
chown -R www-data:www-data /var/lib/charity/documents-restored
mv /var/lib/charity/documents /var/lib/charity/documents-before-restore
mv /var/lib/charity/documents-restored /var/lib/charity/documents
```

The restored folder then has the old name, so that the settings and the backups go on using the right one. If the folder is a disk of its own, it cannot be renamed: then change `DOCUMENTS_ROOT` **and the command for the backup** instead.
The backup of the database is decrypted like this, and then used as the other guide says, also only if it says `complete`:

```bash
(umask 077; gpg --batch --pinentry-mode loopback --passphrase-file /root/backup-passphrase --output before-update.dump --decrypt database.dump.gpg) && echo complete
```

That file is not encrypted and has all personal data. Only root can read it; `pg_restore` as another user can get it through `<`. Delete it afterwards.

If only the database was damaged, still do not use the present files without comparing them, as below. Put the key, `DOCUMENTS_ROOT`, and
`DOCUMENTS_DELETION_LIST` into `.env`, and the list in its place, owned by `www-data`. Run `php artisan config:clear`.

**After step 5**, on the server that scans. Each like the commands in [step 9](#installing-this-version), with `systemd-run`, and go on only if it ends without an error:

| Command | Expect |
|---|---|
| `php artisan documents:scan --check` | "works". Otherwise the key, the folder or ClamAV is wrong |
| `php artisan documents:delete-again` | Shows which files on the list came back, and deletes nothing yet. "On the list" must be the number of different documents in the list you saved, usually its lines. **If a wrong list were used, the wrong files would be gone for good.** If it is the right one, run it again with the `--confirm=` that it shows; the code is another one if the list or the documents changed meanwhile. An incomplete last line is an error: the copy may be cut off. If one file cannot be deleted, the others are, and it ends with an error. Holds do not stop it, because these files were deleted before |
| `php artisan documents:check --contents` | `Problems: 0`. It names each file otherwise, also a deletion that is not on the list. **Write down each line "the next run of documents:scan deletes"**: see step 6 |

- **`delete-again` says that there is no list:** find it. Only if no document was ever deleted, make an empty file in its place. If the list is lost, look for `financial_document.contents_deleted` in the security logs since the backup:
  a line for each, made of the time, `tenant_id` and `entity_id`, separated by a space, is the list.
- **Missing or damaged:** look for the file in the old folder and in other backups. Files never change, so any copy that passes this check is the right one. If there is none, tell the organization: the transaction needs its evidence again.
- **"Files without a record"** were uploaded after the backup of the database. Their record is lost, and with it the transaction that they belong to. Keep the old folder and database until step 6 is done.

**In step 6: repeat what was lost**, before anyone else uses the application and once access is right again (6.1), in three passes:

1. Through the whole log: holds, and documents brought back.
2. [The first scan](#the-first-scan-after-a-restore).
3. Everything else in the order of the log, together with [finance](finance.md#after-going-back-to-a-backup).

| In the security log | What to do |
|---|---|
| `financial_document_hold.placed`, `.released` | Place or release it again, so that it is as it was at the end. The reason is in the old database. For a transaction that is itself lost, do it in the third pass |
| `financial_document_period.set` | Set it again |
| `financial_document.restored` | If the restored database still calls it `removed`, **first place its transaction on hold**, or the first scan can delete it for good. Then have it brought back, which works after the 30 days too while on hold, and then release the hold. If its transaction or its record is lost as well, there is nothing to bring back: upload it again in the third pass |
| `financial_document.removed`, `.deletion_requested`, `.deletion_declined` | Ask the people to do it again, if it still matters |
| `financial_document.contents_deleted` | Nothing: `delete-again` did it |
| `.deletion_confirmed` without `.contents_deleted` | Two people decide again |
| `financial_document.downloaded` | Nothing. But the history no longer shows who had the file. Keep the log |
| Uploads, acceptances, rejections, rules | Upload and decide again, at their place in the log. **A new upload must be scanned before it can be accepted**, and an expense may need accepted evidence before it is posted again: run the scan by hand each time. **Whoever uploaded the document or recorded the transaction at first must not accept it now.** The application knows only the people of this time, so nothing enforces this; the first ones are in the old database. An uploaded file is not found through the log alone; people may still have the receipt |

### The first scan after a restore

After the first pass, run `php artisan documents:check` once more. **What it still says the next run deletes must be right**: compare each with the log, and place a hold where in doubt.
For those marked `unscannable`, the log does not help, because it does not name scans that found nothing. Such a file may have been scanned clean since the backup. So place its transaction on hold until the second scan below is done.

Only then run it by hand, like the commands after step 5. It deletes what `check` named, and scans what waits:

```bash
systemd-run --pipe --wait -p User=www-data -p WorkingDirectory=/srv/charity -p EnvironmentFile=/etc/charity/scanner.env php artisan documents:scan
```

**Then run it once more with `--again`**, right away and also if `check` named nothing. It tries every file that is `failed` or `unscannable` again. Without this, a file that was scanned clean since the backup can pass its 7 days during
the third pass, and the next scan deletes it. For what `GET /financial-documents/scanning` still shows as `unscannable`, place the transaction on hold where in doubt.

From then on the scan can run as often as the third pass needs it. Leave the timers off: the clean-up must wait until the end.

**If a rule asks for evidence before posting and the receipt cannot be found**, the transaction cannot be posted again, and neither can what depends on it. The organization decides whether to make the rule milder for a moment:

1. In `GET /financial-document-rules`, find the rule that asks for it, among those with `is_current`, and note its `kind` and `amount_from`.
2. Add a rule with **the same `kind` and the same `amount_from`**, not the amount of the transaction, and with `follow_up`. With another amount, it would stay in force beside the old rule.
3. Post the transaction. It is listed as missing evidence.
4. Add the rule once more with the same two values and `before_posting`. If the answer is "This is the rule already.", step 2 used another amount: add `before_posting` for that amount too.
5. Look at the list of rules again: only those with `is_current` count. No `follow_up` that you added may be among them.

All of this stays on record.

### The end of a restore

Confirm that the files belong to this database. Only then are those without a record leftovers, which are **deleted 30 days later**:

```bash
systemd-run --pipe --wait -p User=www-data -p WorkingDirectory=/srv/charity -p EnvironmentFile=/etc/charity/scanner.env php artisan documents:clean-up --accept-database
```

Then start the timers, and open one document of each organization in the application. **Delete `documents-before-restore` together with the old database**, once step 6 is done and nothing is missing: what people delete from now on would live on there. **A restore without an error does not mean that the database is ready**: that is what the steps of the other guide are for.

**Tried once, on 2026-12-27, with invented data:** a database, the files and a key were restored on another PostgreSQL server, with documents deleted before, during and after the backup, and one uploaded in between. All deleted ones stayed deleted,
the others could be opened and were the same byte for byte. A wrong key, a missing list and missing hidden files were noticed. ClamAV was replaced by an imitation, `www-data` and systemd were not used, and the steps of the other guide were not repeated. The commands for backing up and restoring files were run once more as written here after a review found mistakes in them. **That does not
replace practising it on the real servers.**

## Tests

`tests/Feature/Documents`, as the application's and the scanner's roles. They need `DB_SCANNER_PASSWORD` in `.env` of the
development machine. `ClamAvTest` uses ClamAV itself with a single signature, that of the EICAR test file, and skips that part where it is not installed. ClamAV shows a date only
for official signatures, so the date is tested with a replacement.
