# Financial documents

Receipts, invoices and other evidence for financial transactions. The approved design, with its reasons, is in
[financial-documents-design.md](architecture/financial-documents-design.md). Code: `app/Domain/Documents`.

**Files can be uploaded, are scanned, can be downloaded, and count as evidence once someone accepted them (phases 6D.1 to 6D.4).** But
**backups do not cover the files**, and nothing can be removed yet. So do not let anyone upload real documents before 6D.5.

| Built | Not built yet |
|---|---|
| Tables, isolation between organizations, permanent history | Removal, deletion on request, retention, backup and restore of files (6D.5) |
| Encrypted files outside the web root | |
| Uploading, with checks of the content | |
| Scanning with ClamAV, through a database role that alone can save results | |
| Removing leftovers, warnings | |
| Lists, downloads, marking as ordinary, showing the history | |
| Acceptance, rules, the check when posting, the list of missing evidence | |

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
| More than 10 MB, or more than ten for a transaction | Before anything is saved. Files that are `infected` or `unscannable` do not count among the ten, but with them there are at most 30. If a later scan can read unscannable ones after all, a transaction can have more than ten usable documents |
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
| Encrypted, or beyond a limit of ClamAV | `unscannable`. The nightly run and `--again` try it once more. The file is deleted after 7 days if it never was clean |
| No answer about this file, not enough time, or the file cannot be read | `failed`. Four more attempts within a day, then only with `--again` |
| The key is missing or wrong | Nothing is recorded, and files keep waiting |
| ClamAV is off, its signatures are missing or almost 3 days old, or its settings hide something | Nothing is recorded, and files keep waiting |

Before trusting it, each run that has work gives ClamAV three harmless files: the EICAR test file, an encrypted PDF, and one that unpacks to 30 MB. **This
shows that it runs with the right settings, not that it finds every virus.** No scanner does.

Organizations take turns, one file each, also from one run to the next. If the time was not enough to look at every organization, the next run goes on with the
others, and the security log says `document_scanner.out_of_time`. The nightly run begins with the files whose last scan is longest ago, and also says so if some of them are left. If that is there often, raise `--seconds` in the service.

`GET /financial-documents/scanning` shows people with `financial_documents.manage_rules` and access to the whole organization how many files wait, whether one has
waited for more than 15 minutes, how many were given up, and how many were infected; and the last 50 that are blocked, with their transactions. Only the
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
`financial_document_rules` and `financial_evidence_checks`. No row can be changed or
deleted by the application, and times are set by PostgreSQL.

| Rule | By |
|---|---|
| The application cannot save the result of a scan | Only `charity_scanner` has the privilege, and the application's role cannot become it |
| The scanner sees neither file names nor who uploaded, and of other tables only the IDs of organizations | Privileges for single columns, and one function |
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
| Posted transactions stay as they are | Nothing is added to `financial_transactions` |
| No rollback once there is a document | The migration's `down()` |

**Whom an entry names is not checked**, except for the upload and for marks: direct SQL as the application's role could record a download by somebody else. It could
also accept a document in the name of someone who has the permissions. New events must be added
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

**3. Verify.** The query returns 7 rows, all `t`:

```sql
SELECT relname, relrowsecurity AND relforcerowsecurity AS isolated FROM pg_class
WHERE relkind = 'r' AND relname IN ('documents', 'document_scans', 'document_events', 'financial_transaction_documents',
    'financial_document_decisions', 'financial_document_rules', 'financial_evidence_checks');
```

**4. The key and the folder.** Put `DOCUMENTS_KEY` ([above](#the-key)) and `DOCUMENTS_ROOT` into `.env`. The folder must belong to the application's user of
the operating system, `www-data` in what follows:

```bash
install -d -o www-data -g www-data -m 700 /var/lib/charity/documents
```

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

For the nightly second scan, `/etc/systemd/system/charity-documents-recent.service` is the same with `documents:scan --recent` at the end. Then three timers, each with its own time and unit:

| File in `/etc/systemd/system` | `OnCalendar=` | `Unit=` |
|---|---|---|
| `charity-documents-scan.timer` | `*-*-* *:*:00` | `charity-documents@scan.service` |
| `charity-documents-recent.timer` | `*-*-* 01:30:00` | `charity-documents-recent.service` |
| `charity-documents-clean-up.timer` | `*-*-* 04:30:00` | `charity-documents@clean-up.service` |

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
systemctl daemon-reload && systemctl enable --now charity-documents-scan.timer charity-documents-recent.timer charity-documents-clean-up.timer
```

The first of these also checks the scanner's login to the database, the folder and the keys.

The scanner needs a direct connection to PostgreSQL, or a pooler that keeps one for the whole session. With PgBouncer's `transaction` mode, two runs could scan at the same time.

Keep the password only on the server that scans. Someone who can run programs as `www-data` there can still read it from the running command, so it stops
mistakes and SQL injection, not an intruder on that server.

## After going back to a backup

[That guide](assistance.md#going-back-to-a-backup) does not cover files yet, and must be extended in 6D.5, **before** anyone uploads real documents. Stop the three
timers before restoring. Do not use `--accept-database` afterwards until the files were compared with the records: files without one are deleted 30 days later.

## Tests

`tests/Feature/Documents`, as the application's and the scanner's roles. They need `DB_SCANNER_PASSWORD` in `.env` of the
development machine. `ClamAvTest` uses ClamAV itself with a single signature, that of the EICAR test file, and skips that part where it is not installed. ClamAV shows a date only
for official signatures, so the date is tested with a replacement.
