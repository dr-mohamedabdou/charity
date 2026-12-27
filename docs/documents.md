# Financial documents

Receipts, invoices and other evidence for financial transactions. The approved design, with its reasons, is in
[financial-documents-design.md](architecture/financial-documents-design.md). Code: `app/Domain/Documents`.

**Only the foundation exists (phase 6D.1).** Nobody can upload, open or accept a document yet, no scanner runs, and no transaction
requires one.

| Built | Not built yet |
|---|---|
| Tables, isolation between organizations, permanent history | Uploading, and the checks of a file's content (6D.2) |
| A database role that alone can save the result of a scan | The scanner itself (6D.2) |
| Encrypted files outside the web root | Lists, downloads, marking as ordinary (6D.3) |
| Six permissions, which nothing checks yet | Acceptance, rules, the check when posting, and their tables (6D.4) |
| | Removal, deletion, retention, backup and restore of files (6D.5) |

## Three facts, kept apart

**Uploaded** is a row in `documents`. **Scanned** is what `document_states` shows. **Accepted** will be a person's decision. None follows from another,
and "clean" says only that a scanner found nothing it knows.

| State | When |
|---|---|
| `waiting` | No scan yet |
| `clean` | The latest result, with signatures at most 3 days old at that time |
| `unscannable` | The latest result |
| `infected` | Any scan ever found something; a later one does not undo it |
| `failed` | Only failed attempts so far. A failed scan after another result changes nothing |

New code must take the state from `document_states` and allow only `clean`.

## Enforced by PostgreSQL

Row-level security is forced on `documents`, `document_scans`, `financial_transaction_documents` and `document_events`. No row can be changed or
deleted by the application, and times are set by PostgreSQL.

| Rule | By |
|---|---|
| The application cannot save the result of a scan | Only `charity_scanner` has the privilege, and the application's role cannot become it |
| The scanner sees neither file names nor who uploaded, and no other table | Privileges for single columns |
| A result belongs to exactly the uploaded bytes | Foreign key that includes the SHA-256 |
| PDF, JPEG or PNG, up to 10 MB; no path in the name | Constraints. They check what is recorded, **not** the file itself: that is part of 6D.2 |
| A document belongs to one transaction, for good | Primary key, and a check at the commit |
| At most ten for a transaction, also at the same moment | Trigger with a lock |
| New documents are sensitive | Default that the application cannot choose |
| Posted transactions stay as they are | Nothing is added to `financial_transactions` |
| No rollback once there is a document | The migration's `down()` |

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
changes no existing table.

**3. Verify.** The query returns 4 rows, all `t`:

```sql
SELECT relname, relrowsecurity AND relforcerowsecurity AS isolated FROM pg_class
WHERE relkind = 'r' AND relname IN ('documents', 'document_scans', 'document_events', 'financial_transaction_documents');
```

`DB_SCANNER_PASSWORD` and `DOCUMENTS_KEY` are not needed until files can be uploaded. Do not put the scanner's password on web servers.

After [going back to a backup](assistance.md#going-back-to-a-backup), files are not covered yet. That guide must be extended in 6D.5, **before** anyone
uploads real documents.

## Tests

`tests/Feature/Documents`, as the application's and the scanner's roles. They need `DB_SCANNER_PASSWORD` in `.env`.
