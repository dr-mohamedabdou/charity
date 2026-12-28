# Milestone 1: Setup

## Requirements

| Software | Version |
|---|---|
| PHP | 8.3 or later, with `pdo_pgsql` |
| Composer | 2.x |
| PostgreSQL | 15 or later (tested on 16.16). Before 15, any role can create tables in the `public` schema |

**The databases must use UTF-8.** Otherwise Arabic text cannot be saved. New databases take the encoding of the server, so check it before step 3 below. This must show `UTF8`:

```bash
psql -U postgres -h 127.0.0.1 -Atc "SELECT pg_encoding_to_char(encoding) FROM pg_database WHERE datname = 'template1'"
```

If it does not, create the PostgreSQL server (cluster) again with UTF-8, as long as it is empty. Nothing in the application checks this.

No PostgreSQL extensions are needed. SQLite and MySQL are not supported, because neither has
row-level security.

## First-time setup

1. Install the dependencies and create the environment file:

   ```bash
   composer install
   cp .env.example .env
   php artisan key:generate
   ```

2. Choose four different passwords and put them in `.env` as `DB_PASSWORD`, `DB_OWNER_PASSWORD`, `DB_AUTH_PASSWORD` and `DB_SCANNER_PASSWORD`.

3. Create the roles and databases, as a PostgreSQL administrator, using the same passwords:

   ```bash
   psql -U postgres -h 127.0.0.1 \
     -v owner_password='OWNER_PASSWORD' -v app_password='APP_PASSWORD' -v auth_password='AUTH_PASSWORD' -v scanner_password='SCANNER_PASSWORD' \
     -f database/setup/create-databases.sql
   ```

   This creates the `charity` and `charity_test` databases, and can safely be run again.

4. Create the tables. Migrations always run as the owner role:

   ```bash
   php artisan migrate --database=pgsql_owner
   ```

   Without `--database=pgsql_owner` the command fails, because the runtime role cannot create tables.

5. Optionally add two fictional charities, `demo-a` and `demo-b`, with suggested roles (local and testing
   environments only). Set `DEV_USER_PASSWORD` in `.env` first to get sample users too:

   ```bash
   php artisan db:seed
   ```

## Environment variables

| Variable | Purpose |
|---|---|
| `TENANT_BASE_DOMAIN` | Tenants are served at `{slug}.{this}`. While empty, no request reaches a tenant |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE` | Shared by both connections |
| `DB_USERNAME`, `DB_PASSWORD` | Runtime role, `charity_app`. Migrations grant privileges to this role |
| `DB_OWNER_USERNAME`, `DB_OWNER_PASSWORD` | Owner role, `charity_owner`. Do not set these on production web or queue servers |
| `DB_AUTH_USERNAME`, `DB_AUTH_PASSWORD` | `charity_auth`, which only [signs people in](../iam-architecture.md#how-postgresql-knows-who-is-signed-in). Needed on web servers |
| `DB_SCANNER_USERNAME`, `DB_SCANNER_PASSWORD` | `charity_scanner`, which only saves results of virus scans. The password belongs to the scanner and to tests, not on web servers |
| `DOCUMENTS_ROOT`, `DOCUMENTS_KEY`, `DOCUMENTS_PREVIOUS_KEYS` | Where uploaded files are, and [the keys](../documents.md#the-key) that encrypt them |
| `DEV_USER_PASSWORD` | Password for the sample users; empty means none are created |
| `SESSION_DOMAIN` | Leave as `null` |

Sessions and cache use files, and the queue runs synchronously, so no extra tables are needed yet.

## Tests

```bash
php artisan test
```

The tests use `charity_test` with all four roles from `.env`. They rebuild that database themselves, and
refuse to run if its name does not end in `_test`. There is no need to run `migrate:fresh` first.
Never run `migrate:fresh` or `db:wipe` against a production database.
