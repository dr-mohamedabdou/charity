<?php

namespace Tests\Feature\Assistance;

use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;

/** What docs/assistance.md says about requests from before the sixth migration, with its own SQL. */
class EarlierRequestsTest extends AssistanceTestCase
{
    public function test_the_list_shows_what_authors_decided(): void
    {
        $editor = $this->createUser($this->tenantA, 'editor@a.test', [], ['A1']);
        $this->shareRole($editor, $this->checker);
        [$clean, $byAuthor, $byEditor, $approved, $withdrawn] = array_map($this->writtenByTheOfficer(...), ['clean', 'author', 'editor', 'approved', 'withdrawn']);
        $this->decideStep($this->checker, $clean);
        $this->decidedBefore($byAuthor, $this->officer);
        $this->decidedBefore($byEditor, $editor);
        $this->decidedBefore($approved, $this->officer);
        $this->decideStep($this->director, $approved);
        $this->send($this->officer, 'POST', "/assistance-requests/{$withdrawn->id}/withdraw")->assertOk();
        $list = fn (Tenant $tenant) => array_column($this->documented($tenant, 0), 'decided_by_author', 'id');

        $expected = [$clean->id => false, $byAuthor->id => true, $byEditor->id => false, $approved->id => true];
        $this->assertEquals($expected, $list($this->tenantA));
        $this->assertSame([], $list($this->tenantB));

        // Only the security log knew the editor. Recording one twice does no harm, and only works in the right organization.
        $edit = ['<entity_id>' => $byEditor->id, '<actor_id>' => $editor->id];
        $this->documented($this->tenantA, 1, $edit);
        $this->documented($this->tenantA, 1, $edit);
        $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, fn () => $this->documented($this->tenantB, 1, $edit));
        $this->assertEquals([...$expected, $byEditor->id => true], $list($this->tenantA));
    }

    public function test_they_are_handled_while_the_application_is_closed(): void
    {
        [$first, $second] = array_map($this->writtenByTheOfficer(...), ['first', 'second']);
        $this->decidedBefore($first, $this->officer);
        $this->decidedBefore($second, $this->officer);

        config(['app.maintenance.driver' => 'array']);
        $this->app->maintenanceMode()->activate(['secret' => 'invented-secret', 'status' => 503]);
        $withdraw = fn () => $this->send($this->officer, 'POST', "/assistance-requests/{$first->id}/withdraw");
        $decide = fn (string $decision) => $this->send($this->director, 'POST', "/assistance-requests/{$second->id}/{$decision}",
            ['step_id' => $this->currentStep($second), 'comment' => 'Invented comment']);

        // Nobody can finish the round meanwhile, except those with the link.
        $withdraw()->assertServiceUnavailable();
        $decide('approve')->assertServiceUnavailable();
        $this->get('http://charity-a.charity.test/invented-secret')->assertRedirect()->assertCookie('laravel_maintenance', encrypted: false);

        $this->withCredentials()->withUnencryptedCookie('laravel_maintenance', MaintenanceModeBypassCookie::create('invented-secret')->getValue());
        $withdraw()->assertOk();
        $decide('return')->assertOk();
        $this->assertSame(['withdrawn', 'returned'], [$this->statusOf($first), $this->statusOf($second)]);
    }

    private function writtenByTheOfficer(string $type): AssistanceRequest
    {
        return $this->submit($this->draft(['assistance_type_id' => $this->supportType($type, ['requires_eligibility' => false])->id]), $this->admin);
    }

    /** As it was possible before: the first step decided by someone who wrote the request. */
    private function decidedBefore(AssistanceRequest $request, User $actor): void
    {
        $this->owner()->transaction(function ($owner) use ($request, $actor) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            // The owner role meets no policy.
            $round = $owner->table('approval_requests')->where('assistance_request_id', $request->id)->first();
            $owner->table('approval_actions')->insert([
                'tenant_id' => $round->tenant_id, 'approval_request_id' => $round->id, 'workflow_version_id' => $round->workflow_version_id, 'step_id' => $round->current_step_id,
                'submitted_by_user_id' => $round->submitted_by_user_id, 'actor_user_id' => $actor->id, 'action' => 'approve', 'created_at' => now(),
            ]);
            $owner->table('approval_requests')->where('id', $round->id)->update([
                'current_step_id' => $owner->table('approval_workflow_steps')->where('workflow_version_id', $round->workflow_version_id)->where('step_order', 2)->value('id'),
            ]);
        });
    }

    /** Runs one of the documented transactions as the owner role, and returns the rows of its last statement. */
    private function documented(Tenant $tenant, int $block, array $values = []): array
    {
        preg_match_all('/```sql\nBEGIN;\n(.*?)\n(?:ROLLBACK|COMMIT);\n```/s', file_get_contents(base_path('docs/assistance.md')), $blocks);
        $this->assertCount(2, $blocks[1]);
        $sql = strtr($blocks[1][$block], ['<organization ID>' => $tenant->id, ...$values]);

        return $this->owner()->transaction(function ($owner) use ($sql) {
            foreach (array_filter(array_map(trim(...), explode(';', $sql))) as $statement) {
                $rows = $owner->select($statement);
            }

            return $rows;
        });
    }
}
