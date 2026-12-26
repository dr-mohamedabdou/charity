<?php

namespace Tests\Feature\Assistance;

use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;

/** What docs/assistance.md says about requests from before the sixth migration, with its own SQL. */
class EarlierRequestsTest extends AssistanceTestCase
{
    private const HEADING = 'Requests from before the sixth migration';

    public function test_the_list_shows_what_authors_decided(): void
    {
        $editor = $this->createUser($this->tenantA, 'editor@a.test', [], ['A1']);
        $this->shareRole($editor, $this->checker);
        $names = ['clean', 'author', 'submitter', 'editor', 'approved', 'withdrawn', 'returned'];
        $requests = array_combine($names, array_map($this->writtenByTheOfficer(...), $names));
        $this->decideStep($this->checker, $requests['clean']);
        foreach (['author' => $this->officer, 'editor' => $editor, 'approved' => $this->officer, 'returned' => $this->officer] as $name => $actor) {
            $this->decidedBefore($requests[$name], $actor);
        }
        $this->decideStep($this->director, $requests['approved']);
        // Someone else submitted it again, so the one who did so first could decide.
        $this->decideStep($this->checker, $requests['submitter'], 'return');
        $this->submit($requests['submitter'], $this->officer);
        $this->decidedBefore($requests['submitter'], $this->admin);
        // What an author decided in a round that was returned no longer counts.
        $this->decideStep($this->director, $requests['returned'], 'return');
        $this->send($this->officer, 'POST', "/assistance-requests/{$requests['withdrawn']->id}/withdraw")->assertOk();

        $expected = ['clean' => false, 'author' => true, 'submitter' => true, 'editor' => false, 'approved' => true, 'returned' => false];
        $this->assertDecidedByAuthor($expected, $requests);
        $this->assertSame([], $this->listed($this->tenantB));

        // Only the security log knew the editor. Recording one twice does no harm, and only works in the right organization.
        $edit = ['<entity_id>' => $requests['editor']->id, '<actor_id>' => $editor->id];
        $this->documentedSql(self::HEADING, 1, $this->tenantA, $edit);
        $this->documentedSql(self::HEADING, 1, $this->tenantA, $edit);
        $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, fn () => $this->documentedSql(self::HEADING, 1, $this->tenantB, $edit));
        $this->assertDecidedByAuthor([...$expected, 'editor' => true], $requests);
    }

    /** Reversing a delivery opens a completed or closed request again. */
    public function test_the_list_shows_requests_that_can_be_opened_again(): void
    {
        $requests = [];
        foreach (['completed' => 1000, 'closed' => 400] as $end => $quantity) {
            $requests[$end] = $request = $this->writtenByTheOfficer($end, [['kind' => 'money', 'quantity' => 1000]]);
            $this->decidedBefore($request, $this->officer);
            $this->decideStep($this->director, $request);
            $allocation = $this->allocate($request, 1000);
            $delivery = $this->deliver($request, [$allocation->id => $quantity], ['delivery_method' => 'cash']);
            if ($end === 'closed') {
                $this->send($this->admin, 'POST', "/assistance-requests/{$request->id}/close", ['reason' => 'Invented'])->assertOk();
            }
            $this->assertSame($end, $this->statusOf($request));
            $this->assertDecidedByAuthor(array_map(fn () => true, $requests), $requests);

            // What the documentation says to do if a delivery has to be reversed.
            $this->send($this->admin, 'POST', "/assistance-distributions/{$delivery->id}/reverse", ['reason' => 'Invented'])->assertOk();
            $this->assertSame('approved', $this->statusOf($request));
            $this->assertDecidedByAuthor(array_map(fn () => true, $requests), $requests);
            $this->send($this->admin, 'POST', "/assistance-requests/{$request->id}/close", ['reason' => 'Invented'])->assertOk();
            $this->send($this->admin, 'POST', "/assistance-requests/{$request->id}/distributions", $this->delivery([$allocation->id => 1], ['delivery_method' => 'cash']))
                ->assertUnprocessable();
        }
    }

    /** Why the documentation asks to close it after each reversal: the application does not keep it closed. */
    public function test_every_reversal_opens_them_again(): void
    {
        $request = $this->writtenByTheOfficer('twice', [['kind' => 'money', 'quantity' => 1000]]);
        $this->decidedBefore($request, $this->officer);
        $this->decideStep($this->director, $request);
        $allocation = $this->allocate($request, 1000);
        $deliveries = array_map(fn ($quantity) => $this->deliver($request, [$allocation->id => $quantity], ['delivery_method' => 'cash']), [300, 700]);
        $this->assertSame('completed', $this->statusOf($request));

        foreach ($deliveries as $delivery) {
            $this->send($this->admin, 'POST', "/assistance-distributions/{$delivery->id}/reverse", ['reason' => 'Invented'])->assertOk();
            $this->assertSame('approved', $this->statusOf($request));
            $this->assertDecidedByAuthor(['twice' => true], ['twice' => $request]);
            $this->send($this->admin, 'POST', "/assistance-requests/{$request->id}/close", ['reason' => 'Invented'])->assertOk();
            $this->assertSame('closed', $this->statusOf($request));
        }
    }

    public function test_the_list_shows_whose_editors_may_be_unknown(): void
    {
        $requests = array_combine(['before', 'after'], array_map($this->writtenByTheOfficer(...), ['before', 'after']));
        foreach ($requests as $request) {
            $this->decideStep($this->checker, $request);
            $this->decideStep($this->director, $request);
        }
        $this->asOwner(function ($owner) use ($requests) {
            $owner->table('assistance_requests')->where('id', $requests['before']->id)->update(['created_at' => '2026-03-31 23:59:59+00']);
            $owner->table('assistance_requests')->where('id', $requests['after']->id)->update(['created_at' => '2026-04-01 00:00:00+00']);
        });

        $unknown = fn (string $first) => array_column($this->listed($this->tenantA, $first), 'edits_unknown', 'id');
        $this->assertEquals([$requests['before']->id => true, $requests['after']->id => false], $unknown('2026-04-01 00:00 UTC'));
        $this->assertSame([true, true], array_values($unknown('infinity')));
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
        $this->getJson('http://charity-a.charity.test/me')->assertServiceUnavailable();
        // Only says that the server runs, so it does not show whether the application is closed.
        $this->get('http://charity-a.charity.test/up')->assertOk();
        $this->get('http://charity-a.charity.test/invented-secret')->assertRedirect()->assertCookie('laravel_maintenance', encrypted: false);

        $this->withCredentials()->withUnencryptedCookie('laravel_maintenance', MaintenanceModeBypassCookie::create('invented-secret')->getValue());
        $withdraw()->assertOk();
        $decide('return')->assertOk();
        $this->assertSame(['withdrawn', 'returned'], [$this->statusOf($first), $this->statusOf($second)]);
    }

    /** @return list<object> */
    private function listed(Tenant $tenant, string $firstLog = '2026-01-01 00:00 UTC'): array
    {
        return $this->documentedSql(self::HEADING, 0, $tenant, ['<first day of the log>' => $firstLog]);
    }

    /**
     * @param  array<string, bool>  $expected
     * @param  array<string, AssistanceRequest>  $requests
     */
    private function assertDecidedByAuthor(array $expected, array $requests): void
    {
        $listed = array_column($this->listed($this->tenantA), 'decided_by_author', 'id');
        $this->assertCount(count($expected), $listed);
        foreach ($expected as $name => $byAuthor) {
            $this->assertSame($byAuthor, $listed[$requests[$name]->id] ?? null, $name);
        }
    }

    private function writtenByTheOfficer(string $type, ?array $items = null): AssistanceRequest
    {
        return $this->submit($this->draft([
            'assistance_type_id' => $this->supportType($type, ['requires_eligibility' => false])->id, ...($items === null ? [] : ['items' => $items]),
        ]), $this->admin);
    }

    /** As it was possible before: the first step decided by someone who wrote the request. */
    private function decidedBefore(AssistanceRequest $request, User $actor): void
    {
        $this->asOwner(function ($owner) use ($request, $actor) {
            $round = $owner->table('approval_requests')->where('assistance_request_id', $request->id)->where('status', 'in_progress')->first();
            $owner->table('approval_actions')->insert([
                'tenant_id' => $round->tenant_id, 'approval_request_id' => $round->id, 'workflow_version_id' => $round->workflow_version_id, 'step_id' => $round->current_step_id,
                'submitted_by_user_id' => $round->submitted_by_user_id, 'actor_user_id' => $actor->id, 'action' => 'approve', 'created_at' => now(),
            ]);
            $owner->table('approval_requests')->where('id', $round->id)->update([
                'current_step_id' => $owner->table('approval_workflow_steps')->where('workflow_version_id', $round->workflow_version_id)->where('step_order', 2)->value('id'),
            ]);
        });
    }
}
