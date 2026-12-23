<?php

namespace Tests\Feature\Assistance;

use App\Domain\Assistance\Services\AssistanceRequestService;
use App\Domain\Identity\Models\User;
use App\Domain\SocialAssessment\Services\AssistanceTypeService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Feature\RunsConcurrently;
use Throwable;

/** The sixth migration of Milestone 5, and rolling the milestone back, on a database that is in use. */
class AuthorApprovalMigrationTest extends AssistanceTestCase
{
    use RunsConcurrently;

    private const CREATES_REQUESTS = '2026_12_26_000003_create_assistance_request_tables';

    private const KEEPS_AUTHORS = '2026_12_26_000006_keep_authors_from_approving';

    public static function migrationsThatDeleteRecords(): array
    {
        return [[self::CREATES_REQUESTS], [self::KEEPS_AUTHORS]];
    }

    #[DataProvider('migrationsThatDeleteRecords')]
    public function test_it_is_not_rolled_back_once_there_are_requests(string $migration): void
    {
        $request = $this->draft();
        $this->assertRollbackRefused($migration);

        $editor = $this->approverWhoWrites('editor');
        $this->act(AssistanceRequestService::class, 'update', $editor, $request, ['notes' => 'Invented']);
        $this->submit($request);
        $this->assertRollbackRefused($migration);

        // Nothing is lost, so the editor still cannot decide.
        $this->assertSame([$editor->id], $this->withDatabaseTenant($this->tenantA, fn () => DB::table('assistance_request_editors')->pluck('user_id')->all()));
        $this->assertForbidden(fn () => $this->decideStep($editor, $request));
    }

    #[DataProvider('migrationsThatDeleteRecords')]
    public function test_nor_when_only_a_suspended_organization_has_any(string $migration): void
    {
        $administrator = $this->createAdministrator($this->tenantB, 'admin@b.test');
        $family = $this->family('F1', 'B1', $this->tenantB);
        $this->asTenant($this->tenantB, function () use ($administrator, $family) {
            $type = $this->app->make(AssistanceTypeService::class)->create($administrator, ['code' => 'food', 'name' => 'Food']);
            $this->app->make(AssistanceRequestService::class)->create($administrator, ['family_id' => $family->id, 'assistance_type_id' => $type->id]);
        });
        $this->owner()->table('tenants')->where('id', $this->tenantB->id)->update(['status' => 'suspended']);
        $this->createTenant('charity-c');

        $this->assertRollbackRefused($migration);
    }

    #[DataProvider('migrationsThatDeleteRecords')]
    public function test_nor_when_one_is_being_started(string $migration): void
    {
        $session = $this->connect();
        pg_query_params($session, 'insert into assistance_requests (id, tenant_id, family_id, assistance_type_id, assistance_type_name, created_by_user_id)
            values ($1, $2, $3, $4, $5, $6)', [(string) Str::uuid(), $this->tenantA->id, $this->family->id, $this->food->id, 'Food', $this->officer->id]);

        $options = array_map(fn ($name, $value) => "{$name}={$value}", array_keys($this->only($migration)), $this->only($migration));
        $rollback = new Process([PHP_BINARY, 'artisan', 'migrate:rollback', ...$options, '--force'], base_path(),
            ['APP_ENV' => 'testing', 'DB_DATABASE' => DB::getDatabaseName(), 'DB_URL' => ''], timeout: 20);
        $rollback->start();

        try {
            $this->waitUntilBlocked(1, 'pgsql_owner');
            pg_query($session, 'commit');
        } catch (Throwable $e) {
            $rollback->stop();

            throw $e;
        } finally {
            pg_close($session);
        }

        $this->assertStringContainsString('There are already assistance requests.', $this->outcome($rollback));
        $this->assertTrue($this->isInstalled());
        $this->assertSame(1, $this->withDatabaseTenant($this->tenantA, fn () => DB::table('assistance_requests')->count()));
    }

    public function test_requests_from_before_it_are_kept_and_protected(): void
    {
        [$author, $submitter] = [$this->approverWhoWrites('author'), $this->approverWhoWrites('submitter')];

        // Without requests it can be rolled back, and run again. Whatever came later goes with it, and returns.
        $later = $this->owner()->table('migrations')->where('migration', '>=', self::KEEPS_AUTHORS)->count();
        $this->assertGreaterThan(0, $later);

        try {
            Artisan::call('migrate:rollback', ['--database' => 'pgsql_owner', '--step' => $later, '--force' => true]);
            $this->assertFalse($this->isInstalled());
            $request = $this->submit($this->draft(actor: $author), $submitter);
            $before = $this->rows();
        } finally {
            Artisan::call('migrate', ['--database' => 'pgsql_owner', '--force' => true]);
        }

        $this->assertTrue($this->isInstalled());
        // Later migrations may add columns, but keep these values.
        foreach ($this->rows() as $table => $rows) {
            $this->assertSame($before[$table], array_map(fn ($row, $old) => array_intersect_key($row, $old ?? []), $rows, $before[$table]), $table);
        }
        foreach ([$author, $submitter] as $user) {
            $this->assertForbidden(fn () => $this->decideStep($user, $request));
        }
        $this->decideStep($this->checker, $request);
    }

    private function assertRollbackRefused(string $migration): void
    {
        try {
            Artisan::call('migrate:rollback', [...$this->only($migration), '--force' => true]);
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('There are already assistance requests.', $e->getMessage());
            $this->assertTrue($this->isInstalled());

            return;
        }

        // For the tests that follow.
        Artisan::call('migrate:fresh', ['--database' => 'pgsql_owner', '--force' => true]);
        $this->fail('The migration was rolled back.');
    }

    /** @return array<string, string> */
    private function only(string $migration): array
    {
        return ['--database' => 'pgsql_owner', '--path' => "database/migrations/{$migration}.php"];
    }

    private function isInstalled(): bool
    {
        $parts = [
            $this->owner()->table('migrations')->where('migration', self::KEEPS_AUTHORS)->exists(),
            $this->owner()->scalar("select to_regclass('assistance_request_editors') is not null"),
            $this->owner()->table('pg_policies')->where('policyname', 'approval_actions_not_by_author')->exists(),
        ];
        $this->assertCount(1, array_unique($parts), 'Partly installed.');

        return $parts[0];
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        $tables = ['assistance_requests', 'assistance_request_revisions', 'assistance_request_items', 'approval_requests', 'approval_actions'];

        return $this->withDatabaseTenant($this->tenantA, fn () => array_combine($tables,
            array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $tables)));
    }

    private function approverWhoWrites(string $name): User
    {
        $user = $this->createUser($this->tenantA, "{$name}@a.test", ['assistance_requests.view', 'assistance_requests.create', 'assistance_requests.submit'], ['A1']);
        $this->shareRole($user, $this->checker);

        return $user;
    }
}
