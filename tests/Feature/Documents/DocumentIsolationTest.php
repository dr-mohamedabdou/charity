<?php

namespace Tests\Feature\Documents;

use App\Domain\Tenancy\Models\Tenant;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Finance\FinanceTestCase;
use Tests\Feature\RunsConcurrently;

/** Row-level security, privileges, constraints and triggers, using plain queries as the runtime role and as the scanner's. */
class DocumentIsolationTest extends FinanceTestCase
{
    use InventedFiles, RunsConcurrently;

    private const CHECK = '23514';

    private const FOREIGN_KEY = '23503';

    private const TABLES = ['document_events', 'document_scans', 'documents', 'financial_transaction_documents'];

    private const MIGRATION = 'migrations/2027_01_04_000001_create_document_tables.php';

    /** A transaction, document and user of each tenant. */
    private array $a;

    private array $b;

    protected bool $isSetUp = false;

    protected function setUp(): void
    {
        parent::setUp();

        // Scans are dated by PostgreSQL.
        $this->travelBack();
        $this->a = $this->build($this->tenantA, 'A1', $this->admin->id);
        $this->b = $this->build($this->tenantB, 'B1', $this->createUser($this->tenantB, 'b@b.test')->id);
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            pg_close($connection);
        }
        DB::disconnect('pgsql_scanner');

        parent::tearDown();
    }

    public function test_rows_are_visible_only_to_their_tenant(): void
    {
        foreach (['pgsql' => [...self::TABLES, 'document_states', 'document_sensitivity'], 'pgsql_scanner' => ['document_scans', 'documents', 'document_states']] as $connection => $tables) {
            foreach ($tables as $table) {
                foreach ([$this->tenantA, $this->tenantB] as $tenant) {
                    $this->assertSame([$tenant->id], $this->as($connection, $tenant, fn ($db) => $db->table($table)->pluck('tenant_id')->all()), $table);
                }
                $this->assertSame(0, DB::connection($connection)->transaction(fn ($db) => $db->table($table)->count('tenant_id')), $table);
            }
        }
    }

    public function test_the_view_uses_the_readers_rights(): void
    {
        foreach (['document_states', 'document_sensitivity'] as $view) {
            $this->assertStringContainsString('security_invoker=true', DB::scalar('select reloptions::text from pg_class where relname = ?', [$view]));
        }
    }

    public function test_another_tenants_rows_and_references_are_refused(): void
    {
        $foreign = fn (array $row) => ['tenant_id' => $this->tenantB->id, ...$row];
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->upload(document: $foreign(['uploaded_by_user_id' => $this->b['user']])));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->event($this->b['document'], $foreign(['event' => 'uploaded', 'actor_user_id' => $this->b['user']])));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->scan($this->b['document'], 'failed', $foreign([])));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->upload(link: $foreign(['financial_transaction_id' => $this->b['transaction']])));

        // A row of this tenant that names something of the other one.
        $this->assertSqlState(self::FOREIGN_KEY, fn () => $this->upload(document: ['uploaded_by_user_id' => $this->b['user']]));
        $this->assertSqlState(self::FOREIGN_KEY, fn () => $this->upload(link: ['financial_transaction_id' => $this->b['transaction']]));
        $this->assertSqlState(self::FOREIGN_KEY, fn () => $this->event($this->b['document'], ['event' => 'uploaded']));
        $this->assertSqlState(self::FOREIGN_KEY, fn () => $this->event($this->a['document'], ['actor_user_id' => $this->b['user']]));
        $this->assertSqlState(self::FOREIGN_KEY, fn () => $this->scan($this->b['document'], 'failed'));

        $keys = DB::select("select pg_get_constraintdef(oid) as definition from pg_constraint where contype = 'f' and conrelid::regclass::text = any (?)", ['{'.implode(',', self::TABLES).'}']);
        $this->assertCount(11, $keys);
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^FOREIGN KEY \(tenant_id(\) REFERENCES tenants\(id|, .+\) REFERENCES \w+\(tenant_id, .+)\) ON DELETE RESTRICT$/', $key->definition);
        }
    }

    public function test_nothing_can_be_changed_deleted_or_backdated(): void
    {
        foreach (self::TABLES as $table) {
            foreach (['pgsql', 'pgsql_scanner'] as $connection) {
                foreach (["update {$table} set tenant_id = tenant_id", "delete from {$table}", "truncate {$table} cascade"] as $sql) {
                    $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->as($connection, $this->tenantA, fn ($db) => $db->statement($sql)));
                }
            }
        }
        $columns = DB::table('information_schema.column_privileges')->where('privilege_type', 'UPDATE')->whereIn('table_name', self::TABLES);
        $this->assertSame(0, $columns->count());

        $early = '2020-01-01';
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->upload(document: ['created_at' => $early]));
        // Marking it as ordinary will be a step of its own.
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->upload(document: ['is_sensitive' => false]));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->upload(link: ['created_at' => $early]));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->event($this->a['document'], ['created_at' => $early]));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->scan($this->a['document'], 'failed', ['scanned_at' => $early]));
        $this->assertTrue($this->inA(fn () => DB::table('documents')->value('is_sensitive')));
    }

    public function test_the_history_cannot_be_invented_or_seem_older(): void
    {
        $document = $this->a['document'];
        $someone = $this->createUser($this->tenantA, 'someone@a.test')->id;
        foreach (['scanned', 'accepted', 'opened'] as $unknown) {
            $this->assertSqlState(self::CHECK, fn () => $this->event($document, ['event' => $unknown]));
        }
        // One upload, first of all, by the uploader.
        $this->assertSqlState(self::CHECK, fn () => $this->event($document, ['event' => 'uploaded']));
        $new = $this->upload();
        foreach (['download_refused', 'marked_ordinary'] as $tooEarly) {
            $this->assertSqlState(self::CHECK, fn () => $this->event($new, ['event' => $tooEarly, 'actor_user_id' => $someone]));
        }
        $this->assertSqlState(self::CHECK, fn () => $this->event($new, ['event' => 'uploaded', 'actor_user_id' => $someone]));
        $this->event($new, ['event' => 'uploaded']);

        // A transaction that began before what others have saved meanwhile.
        $other = $this->connect();
        $this->event($document);
        pg_query_params($other, 'insert into document_events (tenant_id, document_id, event, actor_user_id) values ($1, $2, $3, $4)', [$this->tenantA->id, $document, 'marked_ordinary', $someone]);
        pg_query($other, 'commit');
        $history = fn () => $this->inA(fn () => DB::table('document_events')->where('document_id', $document)->orderBy('created_at')->pluck('event')->all());
        $this->assertSame(['uploaded', 'download_refused', 'marked_ordinary'], $history());

        // Also if the clock of the server was set back.
        $this->owner()->transaction(function ($owner) use ($document) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $owner->update("update document_events set created_at = created_at + interval '1 hour' where document_id = ?", [$document]);
        });
        $this->event($document, ['event' => 'marked_sensitive']);
        $this->event($document);
        $this->assertSame(['uploaded', 'download_refused', 'marked_ordinary', 'marked_sensitive', 'download_refused'], $history());
        $this->assertTrue($this->inA(fn () => DB::table('document_sensitivity')->where('document_id', $document)->value('is_sensitive')));

        // At a stricter level PostgreSQL would not see a finding that was just saved.
        pg_query($other, 'begin isolation level repeatable read');
        pg_query_params($other, "select set_config('app.current_tenant_id', $1, true)", [$this->tenantA->id]);
        $this->assertFalse(@pg_query_params($other, 'insert into document_events (tenant_id, document_id, event, actor_user_id) values ($1, $2, $3, $4)', [$this->tenantA->id, $document, 'download_refused', $someone]));
        $this->assertStringContainsString('READ COMMITTED', pg_last_error($other));
    }

    public function test_the_application_cannot_call_a_file_clean(): void
    {
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->inA(fn () => DB::table('document_scans')->insert($this->scanRow($this->a['document'], 'clean'))));
        $scanner = config('database.connections.pgsql_scanner.username');
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->inA(fn () => DB::statement("set local role {$scanner}")));
        $this->assertSame('failed', $this->state());
    }

    public function test_the_scanner_reaches_nothing_else(): void
    {
        $role = DB::connection('pgsql_scanner')->selectOne('select rolname, rolsuper, rolbypassrls, rolcreaterole, rolcreatedb,
            (select count(*) from pg_auth_members where member = r.oid or roleid = r.oid) as memberships from pg_roles r where rolname = current_user');
        $this->assertSame(['rolname' => config('database.connections.pgsql_scanner.username'), 'rolsuper' => false, 'rolbypassrls' => false, 'rolcreaterole' => false, 'rolcreatedb' => false, 'memberships' => 0], (array) $role);
        $this->assertNotSame(DB::scalar('select current_user'), $role->rolname);

        // Every table and view, so that a later one cannot be opened to it unnoticed.
        $granted = DB::connection('pgsql_scanner')->select(<<<'SQL'
            select c.relname as name, string_agg(a.attname, ' ' order by a.attnum) filter (where has_column_privilege(c.oid, a.attnum, 'SELECT')) as reads,
                string_agg(a.attname, ' ' order by a.attnum) filter (where has_column_privilege(c.oid, a.attnum, 'INSERT')) as writes,
                bool_or(has_table_privilege(c.oid, 'UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER') or has_column_privilege(c.oid, a.attnum, 'UPDATE, REFERENCES')) as more
            from pg_class c join pg_attribute a on a.attrelid = c.oid and a.attnum > 0 and not a.attisdropped
            where c.relnamespace = 'public'::regnamespace and c.relkind in ('r', 'v', 'm', 'p')
                and (has_any_column_privilege(c.oid, 'SELECT, INSERT, UPDATE, REFERENCES') or has_table_privilege(c.oid, 'DELETE, TRUNCATE, TRIGGER'))
            group by c.relname order by c.relname
            SQL);
        $this->assertSame([
            ['document_erasures', 'document_id tenant_id kind created_at', 'document_id tenant_id kind', false],
            ['document_erasures_due', 'tenant_id document_id kind', null, false],
            // Neither who decided nor why.
            ['document_keeping_steps', 'tenant_id document_id step created_at', null, false],
            ['document_scans', 'id tenant_id document_id result sha256 finding scanner signatures_at scanned_at', 'id tenant_id document_id result sha256 finding scanner signatures_at', false],
            ['document_states', 'tenant_id document_id state', null, false],
            ['documents', 'id tenant_id storage encryption_key mime_type size_bytes sha256 created_at', null, false],
            ['financial_document_hold_states', 'tenant_id financial_transaction_id', null, false],
            ['financial_document_holds', 'tenant_id financial_transaction_id step created_at', null, false],
            ['financial_transaction_documents', 'document_id tenant_id financial_transaction_id', null, false],
        ], array_map(fn ($row) => array_values((array) $row), $granted));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->as('pgsql_scanner', $this->tenantA, fn ($db) => $db->table('documents')->pluck('original_name')));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => DB::connection('pgsql_scanner')->select("select * from resolve_tenant_by_slug('charity-a')"));

        // Functions that act with the owner's rights: one, which tells nothing but IDs. The application may not even call that.
        $callable = fn (string $connection) => array_column(DB::connection($connection)->select("select proname from pg_proc
            where pronamespace = 'public'::regnamespace and prosecdef and has_function_privilege(oid, 'EXECUTE') order by proname"), 'proname');
        $this->assertSame(['list_tenants_for_scanning'], $callable('pgsql_scanner'));
        $this->assertNotContains('list_tenants_for_scanning', $callable('pgsql'));
        $this->assertNotContains('erase_document_name', $callable('pgsql'));
        $ids = [$this->tenantA->id, $this->tenantB->id];
        $this->assertEqualsCanonicalizing($ids, array_intersect(array_column(DB::connection('pgsql_scanner')->select('select id from list_tenants_for_scanning() as id'), 'id'), $ids));
    }

    public function test_the_state_follows_from_the_scans(): void
    {
        $steps = function (string ...$results) {
            $id = $this->upload();
            $states = [$this->state($id)];
            foreach ($results as $result) {
                $this->scan($id, $result);
                $states[] = $this->state($id);
            }

            return $states;
        };
        $this->assertSame(['waiting', 'failed', 'clean', 'clean'], $steps('failed', 'clean', 'failed'));
        $this->assertSame(['waiting', 'clean', 'unscannable', 'clean'], $steps('clean', 'unscannable', 'clean'));
        $this->assertSame(['waiting', 'clean', 'infected', 'infected', 'infected'], $steps('clean', 'infected', 'clean', 'unscannable'));

        // At the same moment, the one that is not clean counts, in either order.
        foreach ([['clean', 'unscannable'], ['unscannable', 'clean']] as $results) {
            $id = $this->upload();
            $this->as('pgsql_scanner', $this->tenantA, fn ($db) => array_map(fn ($result) => $db->table('document_scans')->insert($this->scanRow($id, $result)), $results));
            $this->assertSame('unscannable', $this->state($id));
        }
    }

    public function test_a_result_needs_its_proof(): void
    {
        $id = $this->upload();
        // For other bytes than the uploaded ones.
        $this->assertSqlState(self::FOREIGN_KEY, fn () => $this->scan($id, 'clean', ['sha256' => hash('sha256', 'other')]));
        $this->assertSqlState(self::FOREIGN_KEY, fn () => $this->scan($id, 'infected', ['sha256' => hash('sha256', 'other')]));
        foreach ([['sha256' => null], ['scanner' => null], ['signatures_at' => null], ['signatures_at' => now()->subDays(3)->subMinute()], ['finding' => 'x']] as $wrong) {
            $this->assertSqlState(self::CHECK, fn () => $this->scan($id, 'clean', $wrong));
        }
        foreach ([['sha256' => null], ['scanner' => null], ['finding' => null]] as $wrong) {
            $this->assertSqlState(self::CHECK, fn () => $this->scan($id, 'infected', $wrong));
        }
        $this->assertSqlState(self::CHECK, fn () => $this->scan($id, 'fine'));
        $this->assertSame('waiting', $this->state($id));
        $this->scan($id, 'clean', ['signatures_at' => now()->subDays(3)->addMinute()]);
        $this->assertSame('clean', $this->state($id));
    }

    public function test_only_allowed_files_are_recorded(): void
    {
        foreach ([
            ['mime_type' => 'text/html'], ['mime_type' => 'image/svg+xml'], ['size_bytes' => 0], ['size_bytes' => 10485761], ['sha256' => str_repeat('A', 64)], ['sha256' => 'abc'],
            ['original_name' => ''], ['original_name' => '../x.pdf'], ['original_name' => 'a\\b.pdf'], ['original_name' => "a\nb.pdf"], ['storage' => ''], ['encryption_key' => ''],
        ] as $wrong) {
            $this->assertSqlState(self::CHECK, fn () => $this->upload(document: $wrong));
        }
        $this->upload(document: ['size_bytes' => 10485760, 'original_name' => 'إيصال الكهرباء.pdf']);
        $this->assertSqlState(self::CHECK, fn () => $this->event($this->a['document'], ['event' => 'Opened by Mona']));

        // Sent twice.
        $reference = (string) Str::uuid();
        $this->upload(document: ['client_reference' => $reference]);
        $this->assertSqlState('23505', fn () => $this->upload(document: ['client_reference' => $reference]));
    }

    public function test_a_document_belongs_to_exactly_one_transaction(): void
    {
        $this->assertSqlState(self::CHECK, fn () => $this->inA(function () {
            DB::table('documents')->insert($this->documentRow());
            // What the commit does.
            DB::statement('set constraints all immediate');
        }));
        $this->assertSqlState('23505', fn () => $this->inA(fn () => DB::table('financial_transaction_documents')->insert([
            'tenant_id' => $this->tenantA->id, 'document_id' => $this->a['document'], 'financial_transaction_id' => $this->transaction($this->tenantA, 'A1', $this->admin->id),
        ])));
    }

    public function test_a_transaction_has_at_most_ten_documents_even_at_the_same_time(): void
    {
        for ($i = 1; $i < 9; $i++) {
            $this->upload();
        }

        // Another session adds the tenth, and has not finished yet.
        $other = $this->connect();
        [$document, $link] = [$this->documentRow(), ['tenant_id' => $this->tenantA->id, 'financial_transaction_id' => $this->a['transaction']]];
        pg_insert($other, 'documents', $document) ?: $this->fail(pg_last_error($other));
        pg_insert($other, 'financial_transaction_documents', [...$link, 'document_id' => $document['id']]) ?: $this->fail(pg_last_error($other));
        $this->assertSqlState('55P03', fn () => $this->inA(function () {
            DB::statement("set local lock_timeout = '200ms'");
            $this->insertBoth();
        }));
        // One for another transaction does not wait.
        $unrelated = $this->transaction($this->tenantA, 'A1', $this->admin->id);
        $this->inA(function () use ($unrelated) {
            DB::statement("set local lock_timeout = '5s'");
            $this->insertBoth(link: ['financial_transaction_id' => $unrelated]);
        });
        pg_query($other, 'commit');

        $this->assertSqlState(self::CHECK, fn () => $this->upload());
        $this->assertSame(10, $this->inA(fn () => DB::table('financial_transaction_documents')->where('financial_transaction_id', $this->a['transaction'])->count()));

        // At a stricter level, a count would miss what others just saved.
        try {
            DB::statement('set session characteristics as transaction isolation level repeatable read');
            $this->assertSqlState(self::CHECK, fn () => $this->upload(link: ['financial_transaction_id' => $this->transaction($this->tenantA, 'A1', $this->admin->id)]));
        } finally {
            DB::statement('set session characteristics as transaction isolation level read committed');
        }
    }

    public function test_documents_change_nothing_about_a_posted_transaction(): void
    {
        $this->setUpFinance();
        $box = $this->account('POSTED');
        $transaction = $this->postDraft($this->recorded('income', $box, 25), $this->admin);
        $before = $this->inA(fn () => (array) DB::table('financial_transactions')->find($transaction->id));

        $this->upload(link: ['financial_transaction_id' => $transaction->id]);
        $this->assertSame($before, $this->inA(fn () => (array) DB::table('financial_transactions')->find($transaction->id)));
        $this->assertSame(2500, $this->balance($box));
    }

    public function test_the_migration_needs_a_separate_role_and_is_not_undone_once_there_are_documents(): void
    {
        $migration = require database_path(self::MIGRATION);
        $undo = fn (Closure $then) => $this->asOwner(function () use ($migration, $then) {
            $this->dropWhatCameLater();
            // Its view reads these tables.
            (require database_path('migrations/2027_01_06_000001_open_documents.php'))->down();
            $migration->down();
            $then();
        });
        $this->assertSqlState(self::CHECK, fn () => $undo(fn () => null));

        $this->owner()->statement('TRUNCATE tenants CASCADE');
        // Forward again, and then not with a wrong role.
        $undo(fn () => $migration->up());
        $scanner = config('database.connections.pgsql_scanner.username');
        foreach (['nobody_invented' => 'does not exist', config('database.connections.pgsql.username') => 'must be restricted', config('database.connections.pgsql_owner.username') => 'must be restricted'] as $name => $message) {
            config(['database.connections.pgsql_scanner.username' => $name]);
            try {
                $undo(fn () => $migration->up());
                $this->fail("Accepted {$name}.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
        config(['database.connections.pgsql_scanner.username' => $scanner]);
    }

    /** As the owner role, and undone in the end. */
    private function asOwner(Closure $callback): void
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_owner');
        DB::beginTransaction();
        try {
            $callback();
        } finally {
            DB::rollBack();
            DB::setDefaultConnection($default);
        }
    }

    private function as(string $connection, Tenant $tenant, Closure $callback): mixed
    {
        return DB::connection($connection)->transaction(function ($db) use ($tenant, $callback) {
            $db->select("select set_config('app.current_tenant_id', ?, true)", [$tenant->id]);

            return $callback($db);
        });
    }

    private function inA(Closure $callback): mixed
    {
        return $this->withDatabaseTenant($this->tenantA, $callback);
    }

    private function build(Tenant $tenant, string $branch, string $user): array
    {
        $transaction = $this->transaction($tenant, $branch, $user);
        $own = ['tenant_id' => $tenant->id];
        $document = $this->withDatabaseTenant($tenant, function () use ($own, $user, $transaction) {
            $id = $this->insertBoth([...$own, 'uploaded_by_user_id' => $user], [...$own, 'financial_transaction_id' => $transaction]);
            DB::table('document_events')->insert([...$own, 'document_id' => $id, 'event' => 'uploaded', 'actor_user_id' => $user]);

            return $id;
        });
        $this->as('pgsql_scanner', $tenant, fn ($db) => $db->table('document_scans')->insert($this->scanRow($document, 'failed', $own)));

        return compact('transaction', 'document', 'user');
    }

    private function transaction(Tenant $tenant, string $branch, string $user): string
    {
        return $this->withDatabaseTenant($tenant, function () use ($tenant, $branch, $user) {
            [$account, $category, $id] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
            $code = strtoupper(Str::random(8));
            DB::table('financial_accounts')->insert(['id' => $account, 'tenant_id' => $tenant->id, 'code' => $code, 'name' => 'n', 'type' => 'cashbox', 'branch_id' => $this->branches[$branch], 'currency' => 'EGP']);
            DB::table('financial_categories')->insert(['id' => $category, 'tenant_id' => $tenant->id, 'code' => $code, 'name' => 'n', 'direction' => 'income']);
            DB::table('financial_transactions')->insert(['id' => $id, 'tenant_id' => $tenant->id, 'type' => 'income', 'transaction_date' => '2026-06-10', 'amount' => 5, 'currency' => 'EGP',
                'destination_account_id' => $account, 'category_id' => $category, 'client_reference' => (string) Str::uuid(), 'recorded_by_user_id' => $user]);

            return $id;
        });
    }

    private function upload(array $document = [], array $link = []): string
    {
        return $this->inA(fn () => $this->insertBoth($document, $link));
    }

    private function insertBoth(array $document = [], array $link = []): string
    {
        $row = $this->documentRow($document);
        DB::table('documents')->insert($row);
        DB::table('financial_transaction_documents')->insert(['tenant_id' => $this->tenantA->id, 'document_id' => $row['id'], 'financial_transaction_id' => $this->a['transaction'] ?? null, ...$link]);

        return $row['id'];
    }

    private function documentRow(array $values = []): array
    {
        return ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantA->id, 'storage' => 'documents', 'encryption_key' => 'k', 'original_name' => 'invented.pdf', 'mime_type' => 'application/pdf',
            'size_bytes' => 5, 'sha256' => hash('sha256', 'invented'), 'client_reference' => (string) Str::uuid(), 'uploaded_by_user_id' => $this->admin->id, ...$values];
    }

    private function event(string $document, array $values = []): void
    {
        $this->inA(fn () => DB::table('document_events')->insert(['tenant_id' => $this->tenantA->id, 'document_id' => $document, 'event' => 'download_refused', 'actor_user_id' => $this->admin->id, ...$values]));
    }

    private function scan(string $document, string $result, array $values = []): void
    {
        $this->as('pgsql_scanner', $this->tenantA, fn ($db) => $db->table('document_scans')->insert($this->scanRow($document, $result, $values)));
    }

    private function scanRow(string $document, string $result, array $values = []): array
    {
        return ['tenant_id' => $this->tenantA->id, 'document_id' => $document, 'result' => $result, 'sha256' => hash('sha256', 'invented'), 'scanner' => 'Invented 1.0',
            'finding' => $result === 'infected' ? 'Invented.Finding' : null, 'signatures_at' => now()->subHour(), ...$values];
    }

    private function state(?string $document = null): string
    {
        return $this->inA(fn () => DB::table('document_states')->where('document_id', $document ?? $this->a['document'])->value('state'));
    }
}
