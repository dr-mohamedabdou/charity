<?php

namespace Tests\Feature\Assistance;

use App\Domain\Assistance\Services\AssistanceRequestService;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** The sixth migration of Milestone 5, on a database that is in use. */
class AuthorApprovalMigrationTest extends AssistanceTestCase
{
    private const MIGRATION = '2026_12_26_000006_keep_authors_from_approving';

    public function test_it_is_not_rolled_back_once_there_are_requests(): void
    {
        $request = $this->draft();
        $this->assertRollbackRefused();

        $editor = $this->approverWhoWrites('editor');
        $this->act(AssistanceRequestService::class, 'update', $editor, $request, ['notes' => 'Invented']);
        $this->submit($request);
        $this->assertRollbackRefused();

        // Nothing is lost, so the editor still cannot decide.
        $this->assertSame([$editor->id], $this->withDatabaseTenant($this->tenantA, fn () => DB::table('assistance_request_editors')->pluck('user_id')->all()));
        $this->assertForbidden(fn () => $this->decideStep($editor, $request));
    }

    public function test_requests_from_before_it_are_kept_and_protected(): void
    {
        [$author, $submitter] = [$this->approverWhoWrites('author'), $this->approverWhoWrites('submitter')];

        // Without requests it can be rolled back, and run again.
        $this->migrate('migrate:rollback');

        try {
            $this->assertFalse($this->isInstalled());
            $request = $this->submit($this->draft(actor: $author), $submitter);
            $before = $this->rows();
        } finally {
            $this->migrate('migrate');
        }

        $this->assertTrue($this->isInstalled());
        $this->assertSame($before, $this->rows());
        foreach ([$author, $submitter] as $user) {
            $this->assertForbidden(fn () => $this->decideStep($user, $request));
        }
        $this->decideStep($this->checker, $request);
    }

    private function assertRollbackRefused(): void
    {
        try {
            $this->migrate('migrate:rollback');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('There are already assistance requests.', $e->getMessage());
            $this->assertTrue($this->isInstalled());

            return;
        }

        $this->migrate('migrate');
        $this->fail('The migration was rolled back.');
    }

    /** Only this migration, whatever comes after it. */
    private function migrate(string $command): void
    {
        Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => 'database/migrations/'.self::MIGRATION.'.php', '--force' => true]);
    }

    private function isInstalled(): bool
    {
        $parts = [
            $this->owner()->table('migrations')->where('migration', self::MIGRATION)->exists(),
            $this->owner()->scalar("select to_regclass('assistance_request_editors') is not null"),
            $this->owner()->table('pg_policies')->where('policyname', 'approval_actions_not_by_author')->exists(),
        ];
        $this->assertCount(1, array_unique($parts), 'Partly installed.');

        return $parts[0];
    }

    private function rows(): string
    {
        return $this->withDatabaseTenant($this->tenantA, fn () => json_encode(array_map(fn ($table) => DB::table($table)->orderBy('id')->get(),
            ['assistance_requests', 'assistance_request_revisions', 'assistance_request_items', 'approval_requests', 'approval_actions'])));
    }

    private function approverWhoWrites(string $name): User
    {
        $user = $this->createUser($this->tenantA, "{$name}@a.test", ['assistance_requests.view', 'assistance_requests.create', 'assistance_requests.submit'], ['A1']);
        $this->shareRole($user, $this->checker);

        return $user;
    }
}
