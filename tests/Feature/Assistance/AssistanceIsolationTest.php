<?php

namespace Tests\Feature\Assistance;

use App\Domain\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\SocialAssessment\SocialAssessmentTestCase;

/** Row-level security, constraints, policies and totals, using plain queries as the runtime role. */
class AssistanceIsolationTest extends SocialAssessmentTestCase
{
    private const CHECK = '23514';

    private const UNIQUE = '23505';

    private const TABLES = [
        'approval_workflows', 'approval_workflow_versions', 'approval_workflow_steps', 'assistance_requests', 'assistance_request_revisions',
        'assistance_request_items', 'approval_requests', 'approval_actions', 'approval_action_items', 'assistance_approved_items',
        'assistance_allocations', 'assistance_allocation_releases', 'assistance_distributions', 'assistance_distribution_items', 'assistance_request_closures',
        'assistance_request_editors',
    ];

    /** Rows of tenants A and B by table; "first" and "second" steps, and the people involved. */
    private array $a;

    private array $b;

    private User $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminB = $this->createAdministrator($this->tenantB, 'admin@b.test');
        $people = fn ($tenant, $key) => array_map(fn ($name) => $this->createUser($tenant, "{$name}@{$key}.test")->id, ['submitter' => 'submitter', 'first' => 'first', 'second' => 'second']);
        $role = fn ($tenant) => $this->asTenant($tenant, fn () => $this->createRole('approver', ['assistance_requests.approve'])->id);

        $this->a = $this->build($this->tenantA, $this->family->id, $people($this->tenantA, 'a'), $role($this->tenantA));
        $this->b = $this->build($this->tenantB, $this->family('F1', 'B1', $this->tenantB)->id, $people($this->tenantB, 'b'), $role($this->tenantB));
    }

    /** One request, from the type of support to the delivery, or as far as the stage named. */
    private function build($tenant, string $familyId, array $people, string $roleId, string $until = 'delivered'): array
    {
        return $this->withDatabaseTenant($tenant, function () use ($tenant, $familyId, $people, $roleId, $until) {
            $administrator = $tenant->is($this->tenantA) ? $this->admin : $this->adminB;
            $this->presentSignIn($administrator);
            $rows = ['people' => $people, 'role' => $roleId, 'family' => $familyId];
            $add = function (string $table, array $row, ?string $as = null) use (&$rows, $tenant): string {
                $row = ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, ...$row];
                DB::table($table)->insert($row);
                $rows[$as ?? $table] = $row;

                return $row['id'];
            };
            $set = function (string $table, array $values) use (&$rows): void {
                $this->assertSame(1, DB::table($table)->where('id', $rows[$table]['id'])->update($values), $table);
            };

            $type = $add('assistance_types', ['code' => Str::random(8), 'name' => 'n']);
            $eligibility = $add('eligibility_history', ['family_id' => $familyId, 'assistance_type_id' => $type, 'assistance_type_name' => 'n', 'decision_number' => 1, 'status' => 'eligible', 'effective_from' => '2026-01-01', 'decided_on' => '2026-01-01', 'rationale' => 'r', 'decided_by_user_id' => $people['first'], 'created_at' => now()]);
            $workflow = $add('approval_workflows', ['assistance_type_id' => $type, 'name' => 'n']);
            $version = $add('approval_workflow_versions', ['approval_workflow_id' => $workflow, 'version' => 1]);
            $second = $add('approval_workflow_steps', ['workflow_version_id' => $version, 'step_order' => 2, 'name' => 'n', 'role_id' => $roleId], 'second_step');
            $first = $add('approval_workflow_steps', ['workflow_version_id' => $version, 'step_order' => 1, 'name' => 'n', 'role_id' => $roleId]);
            if ($until !== 'workflow') {
                $set('approval_workflow_versions', ['published_at' => now(), 'published_by_user_id' => $administrator->id]);
            }

            $request = $add('assistance_requests', ['family_id' => $familyId, 'beneficiary_id' => null, 'assistance_type_id' => $type, 'assistance_type_name' => 'n', 'created_by_user_id' => $people['submitter']]);
            $add('assistance_request_editors', ['assistance_request_id' => $request, 'user_id' => $people['submitter']]);
            $revision = $add('assistance_request_revisions', ['assistance_request_id' => $request, 'assistance_type_id' => $type, 'family_id' => $familyId, 'beneficiary_id' => null, 'revision_number' => 1, 'reason' => 'r', 'eligibility_decision_id' => $eligibility]);
            $item = $add('assistance_request_items', ['revision_id' => $revision, 'line_number' => 1, 'kind' => 'money', 'description' => null, 'quantity' => 10, 'unit' => 'EGP']);
            if (in_array($until, ['workflow', 'draft'], true)) {
                return $rows;
            }

            $set('assistance_request_revisions', ['submitted_at' => now(), 'submitted_by_user_id' => $people['submitter']]);
            $set('assistance_requests', ['status' => 'in_review', 'request_number' => (int) DB::table('assistance_requests')->max('request_number') + 1]);
            $approval = $add('approval_requests', ['assistance_request_id' => $request, 'revision_id' => $revision, 'workflow_version_id' => $version, 'current_step_id' => $first, 'submitted_by_user_id' => $people['submitter']]);
            if ($until === 'review') {
                return $rows;
            }

            $common = ['approval_request_id' => $approval, 'workflow_version_id' => $version, 'submitted_by_user_id' => $people['submitter'], 'action' => 'approve', 'comment' => null, 'created_at' => now()];
            $action = $add('approval_actions', [...$common, 'step_id' => $first, 'actor_user_id' => $people['first']]);
            $add('approval_action_items', ['approval_action_id' => $action, 'request_item_id' => $item, 'previous_quantity' => 10, 'quantity' => 8]);
            $set('approval_requests', ['current_step_id' => $second]);
            $add('approval_actions', [...$common, 'step_id' => $second, 'actor_user_id' => $people['second']], 'second_action');
            $set('approval_requests', ['current_step_id' => null, 'status' => 'approved', 'finished_at' => now()]);
            $set('assistance_requests', ['status' => 'approved']);
            if ($until === 'decided') {
                return $rows;
            }

            $approved = $add('assistance_approved_items', ['assistance_request_id' => $request, 'revision_id' => $revision, 'approval_request_id' => $approval, 'request_item_id' => $item, 'requested_quantity' => 10, 'approved_quantity' => 8]);
            $allocation = $add('assistance_allocations', ['assistance_request_id' => $request, 'approved_item_id' => $approved, 'quantity' => 6, 'client_reference' => (string) Str::uuid(), 'allocated_by_user_id' => $people['first']]);
            $delivery = $add('assistance_distributions', ['assistance_request_id' => $request, 'kind' => 'money', 'distributed_on' => '2026-06-15', 'delivery_method' => 'cash', 'recipient_beneficiary_id' => null, 'recipient_name' => 'n', 'recipient_relationship' => 'r', 'acknowledgement' => 'none', 'client_reference' => (string) Str::uuid(), 'recorded_by_user_id' => $people['first']]);
            $add('assistance_allocation_releases', ['assistance_request_id' => $request, 'allocation_id' => $add('assistance_allocations', ['assistance_request_id' => $request, 'approved_item_id' => $approved, 'quantity' => 1, 'client_reference' => (string) Str::uuid(), 'allocated_by_user_id' => $people['first']], 'released_allocation'), 'quantity' => 1, 'reason' => 'r', 'released_by_user_id' => $people['first']]);
            $add('assistance_request_closures', ['assistance_request_id' => $request, 'reason' => 'r', 'closed_by_user_id' => $people['first']]);
            $add('assistance_distribution_items', ['distribution_id' => $delivery, 'assistance_request_id' => $request, 'allocation_id' => $allocation, 'quantity' => 4]);

            return $rows;
        });
    }

    /** Another request of tenant A, about another family unless one is given. */
    private function another(string $until, ?string $familyId = null): array
    {
        return $this->build($this->tenantA, $familyId ?? $this->family('F'.Str::random(6))->id, $this->a['people'], $this->a['role'], $until);
    }

    public function test_rows_are_visible_only_to_their_tenant(): void
    {
        foreach ([$this->tenantA, $this->tenantB] as $tenant) {
            $this->withDatabaseTenant($tenant, function () use ($tenant) {
                foreach (self::TABLES as $table) {
                    $this->assertSame([$tenant->id], DB::table($table)->distinct()->pluck('tenant_id')->all(), $table);
                }
            });
        }

        foreach (self::TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
    }

    public function test_another_tenants_rows_cannot_be_written(): void
    {
        foreach (self::TABLES as $table) {
            // The trigger that finds the branch does not even see the subject or the request.
            $about = in_array($table, ['assistance_requests', 'assistance_allocations', 'assistance_distributions'], true);
            $this->assertSqlState($about ? self::FOREIGN_KEY_VIOLATION : self::INSUFFICIENT_PRIVILEGE, $this->insert($table, $this->b[$table]));
        }

        $this->inTenantA(function () {
            $b = $this->tenantB->id;
            $this->assertSame(0, DB::table('assistance_requests')->where('tenant_id', $b)->update(['priority' => 'urgent']));
            $this->assertSame(0, DB::table('approval_workflows')->where('tenant_id', $b)->update(['name' => 'x']));
            $this->assertSame(0, DB::table('assistance_allocations')->where('tenant_id', $b)->update(['updated_at' => now()]));
        })();
    }

    public function test_every_reference_stays_inside_the_tenant(): void
    {
        $references = [];

        foreach (DB::select("select c.conrelid::regclass as table, pg_get_constraintdef(c.oid) as definition from pg_constraint c where c.contype = 'f' and c.conrelid::regclass::text = any (?)",
            ['{'.implode(',', self::TABLES).'}']) as $key) {
            $this->assertSame(1, preg_match('/^FOREIGN KEY \((.+)\) REFERENCES (\w+)\((.+)\) ON DELETE RESTRICT$/', $key->definition, $parts), $key->definition);
            [, $columns, $target] = $parts;

            if ($target === 'tenants' && $columns !== 'tenant_id') {
                $this->assertSame(['tenant_id, currency', 'id, currency_code'], [$columns, $parts[3]]);
                $references[] = "{$key->table}: currency";
            } elseif ($columns !== 'tenant_id') {
                $this->assertStringStartsWith('tenant_id, ', $columns);
                $this->assertStringStartsWith('tenant_id, ', $parts[3]);
                $references[] = "{$key->table}: ".substr($columns, 11)." > {$target}";
            } else {
                $this->assertSame('tenants', $target);
                $references[] = "{$key->table}: tenant";
            }
        }

        $expected = array_map(fn ($table) => "{$table}: tenant", self::TABLES);
        foreach ([
            'approval_workflows' => ['assistance_type_id > assistance_types'],
            'approval_workflow_versions' => ['approval_workflow_id > approval_workflows', 'published_by_user_id > users'],
            'approval_workflow_steps' => ['workflow_version_id > approval_workflow_versions', 'role_id > roles'],
            'assistance_requests' => ['branch_id > branches', 'family_id > families', 'beneficiary_id > beneficiaries', 'assistance_type_id > assistance_types', 'created_by_user_id > users'],
            'assistance_request_closures' => ['assistance_request_id > assistance_requests', 'closed_by_user_id > users'],
            'assistance_request_editors' => ['assistance_request_id > assistance_requests', 'user_id > users'],
            'assistance_allocation_releases' => ['allocation_id, assistance_request_id > assistance_allocations', 'released_by_user_id > users'],
            'assistance_request_revisions' => [
                'assistance_request_id, assistance_type_id > assistance_requests', 'assistance_request_id, family_id > assistance_requests', 'assistance_request_id, beneficiary_id > assistance_requests',
                'eligibility_decision_id, assistance_type_id, family_id > eligibility_history', 'eligibility_decision_id, assistance_type_id, beneficiary_id > eligibility_history', 'submitted_by_user_id > users',
            ],
            'assistance_request_items' => ['revision_id > assistance_request_revisions'],
            'approval_requests' => [
                'revision_id, assistance_request_id > assistance_request_revisions', 'revision_id, submitted_by_user_id > assistance_request_revisions',
                'workflow_version_id > approval_workflow_versions', 'current_step_id, workflow_version_id > approval_workflow_steps',
            ],
            'approval_actions' => [
                'approval_request_id, workflow_version_id > approval_requests', 'approval_request_id, submitted_by_user_id > approval_requests',
                'step_id, workflow_version_id > approval_workflow_steps', 'actor_user_id > users',
            ],
            'approval_action_items' => ['approval_action_id > approval_actions', 'request_item_id > assistance_request_items'],
            'assistance_approved_items' => [
                'revision_id, assistance_request_id > assistance_request_revisions', 'approval_request_id, revision_id > approval_requests',
                'request_item_id, revision_id > assistance_request_items', 'request_item_id, requested_quantity > assistance_request_items',
            ],
            'assistance_allocations' => ['approved_item_id, assistance_request_id > assistance_approved_items', 'branch_id > branches', 'allocated_by_user_id > users'],
            'assistance_distributions' => ['assistance_request_id > assistance_requests', 'branch_id > branches', 'recipient_beneficiary_id > beneficiaries', 'recorded_by_user_id > users', 'reversed_by_user_id > users',
                'replaces_distribution_id, assistance_request_id > assistance_distributions'],
            'assistance_distribution_items' => ['distribution_id, assistance_request_id > assistance_distributions', 'allocation_id, assistance_request_id > assistance_allocations'],
        ] as $table => $keys) {
            array_push($expected, ...array_map(fn ($key) => "{$table}: {$key}", $keys));
        }

        $this->assertEqualsCanonicalizing([...$expected, 'assistance_request_items: currency'], $references);
    }

    public function test_rows_of_different_requests_cannot_be_mixed(): void
    {
        $draft = $this->another('draft', $this->family->id);
        $review = $this->another('review');
        $decided = $this->another('decided');
        $revision = [...$draft['assistance_request_revisions'], 'revision_number' => 2];

        $this->refuse(self::FOREIGN_KEY_VIOLATION, [
            // An eligibility decision about another type, and one about another family.
            ['assistance_request_revisions', [...$this->a['assistance_request_revisions'], 'revision_number' => 2, 'eligibility_decision_id' => $draft['eligibility_history']['id']]],
            ['assistance_request_revisions', [...$review['assistance_request_revisions'], 'revision_number' => 2, 'eligibility_decision_id' => $this->a['eligibility_history']['id']]],
            ['assistance_request_revisions', [...$this->a['assistance_request_revisions'], 'revision_number' => 2, 'eligibility_decision_id' => null, 'family_id' => $review['family']]],
            // Approved items: another request's item, or a requested quantity that was not requested.
            ['assistance_approved_items', $this->approvedItem($decided, ['request_item_id' => $review['assistance_request_items']['id']])],
            ['assistance_approved_items', $this->approvedItem($decided, ['requested_quantity' => 11])],
            ['assistance_approved_items', $this->approvedItem($decided, ['revision_id' => $review['assistance_request_revisions']['id']])],
            ['assistance_allocations', [...$this->a['assistance_allocations'], 'client_reference' => Str::uuid(), 'assistance_request_id' => $decided['assistance_requests']['id']]],
            // The submitter as recorded with the submission.
            ['approval_actions', $this->action($review, ['submitted_by_user_id' => $review['people']['second']])],
        ]);

        // A step of another workflow.
        $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, $this->inTenantA(fn () => DB::table('approval_requests')->where('id', $review['approval_requests']['id'])
            ->update(['current_step_id' => $draft['approval_workflow_steps']['id']])));

        // A delivery can only draw on its own request.
        $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, $this->inTenantA(function () use ($decided) {
            $delivery = [...$this->a['assistance_distributions'], 'id' => (string) Str::uuid(), 'client_reference' => Str::uuid(), 'assistance_request_id' => $decided['assistance_requests']['id']];
            DB::table('assistance_distributions')->insert($delivery);
            DB::table('assistance_distribution_items')->insert([...$this->a['assistance_distribution_items'], 'id' => Str::uuid(), 'quantity' => 1,
                'distribution_id' => $delivery['id'], 'assistance_request_id' => $delivery['assistance_request_id']]);
        }));
        $this->assertSqlState(self::UNIQUE, $this->insert('assistance_request_revisions', $revision));
    }

    public function test_values_are_checked(): void
    {
        $workflow = $this->another('workflow');
        $draft = $this->another('draft');
        $review = $this->another('review');
        $decided = $this->another('decided');
        $request = [...$draft['assistance_requests'], 'family_id' => $this->family('Free')->id];
        $item = [...$draft['assistance_request_items'], 'line_number' => 2];
        $kind = ['kind' => 'in_kind', 'description' => 'd', 'unit' => 'box'];
        $allocation = [...$this->a['assistance_allocations'], 'client_reference' => Str::uuid(), 'quantity' => 1];
        $delivery = [...$this->a['assistance_distributions'], 'client_reference' => Str::uuid()];

        $this->refuse(self::CHECK, [
            ['assistance_types', [...$this->a['assistance_types'], 'code' => 'x', 'requires_eligibility' => false, 'requires_assessment' => true]],
            ['approval_workflow_versions', [...$workflow['approval_workflow_versions'], 'version' => 0]],
            ['approval_workflow_steps', [...$workflow['approval_workflow_steps'], 'step_order' => 0]],
            ['assistance_requests', [...$request, 'beneficiary_id' => $this->person->id]],
            ['assistance_requests', [...$request, 'family_id' => null]],
            ['assistance_requests', [...$request, 'priority' => 'x']],
            ['assistance_requests', [...$request, 'request_number' => 5]],
            ['assistance_request_revisions', [...$review['assistance_request_revisions'], 'revision_number' => 0]],
            ['assistance_request_revisions', [...$review['assistance_request_revisions'], 'revision_number' => 2, 'beneficiary_id' => $this->person->id, 'eligibility_decision_id' => null]],
            ['assistance_request_revisions', [...$review['assistance_request_revisions'], 'revision_number' => 2, 'family_id' => null]],
            ['assistance_request_items', [...$item, 'line_number' => 0]],
            ['assistance_request_items', [...$item, 'kind' => 'x', 'description' => 'd']],
            ['assistance_request_items', [...$item, 'quantity' => 0]],
            ['assistance_request_items', [...$item, 'quantity' => 'NaN']],
            ['assistance_request_items', [...$item, ...$kind, 'estimated_unit_value' => 'NaN']],
            ['assistance_request_items', [...$item, 'unit' => 'box']],
            ['assistance_request_items', [...$item, 'estimated_unit_value' => 1]],
            ['assistance_request_items', [...$item, ...$kind, 'description' => null]],
            ['assistance_request_items', [...$item, ...$kind, 'estimated_unit_value' => -1]],
            ['approval_actions', $this->action($review, ['action' => 'x', 'comment' => 'c'])],
            ['approval_actions', $this->action($review, ['action' => 'return'])],
            ['approval_actions', $this->action($review, ['action' => 'reject'])],
            ['approval_action_items', [...$decided['approval_action_items'], 'approval_action_id' => $decided['second_action']['id'], 'quantity' => 10]],
            ['approval_action_items', [...$decided['approval_action_items'], 'approval_action_id' => $decided['second_action']['id'], 'quantity' => -1]],
            ['approval_action_items', [...$decided['approval_action_items'], 'approval_action_id' => $decided['second_action']['id'], 'previous_quantity' => 'NaN']],
            ['assistance_approved_items', $this->approvedItem($decided, ['approved_quantity' => 11])],
            ['assistance_approved_items', $this->approvedItem($decided, ['approved_quantity' => -1])],
            ['assistance_allocations', [...$allocation, 'quantity' => 0]],
            ['assistance_allocation_releases', [...$this->a['assistance_allocation_releases'], 'quantity' => 0]],
            ['assistance_distributions', [...$delivery, 'delivery_method' => 'x']],
            ['assistance_distributions', [...$delivery, 'kind' => 'x']],
            ['assistance_distributions', [...$delivery, 'delivery_method' => 'home_delivery']],
            ['assistance_distributions', [...$delivery, 'kind' => 'in_kind']],
            ['assistance_distributions', [...$delivery, 'acknowledgement' => 'x']],
            ['assistance_distributions', [...$delivery, 'recipient_beneficiary_id' => $this->person->id]],
            ['assistance_distributions', [...$delivery, 'recipient_name' => null, 'recipient_relationship' => null]],
            ['assistance_distributions', [...$delivery, 'recipient_relationship' => null]],
        ]);

        foreach ([
            ['approval_workflow_versions', $workflow, ['published_at' => now()]],
            ['assistance_requests', $this->a, ['status' => 'x']],
            ['assistance_requests', $draft, ['status' => 'in_review']],
            ['assistance_requests', $draft, ['request_number' => 0, 'status' => 'withdrawn']],
            ['assistance_request_revisions', $draft, ['submitted_at' => now()]],
            ['assistance_request_revisions', $draft, ['submitted_at' => now(), 'submitted_by_user_id' => $draft['people']['submitter'], 'reason' => null]],
            ['approval_requests', $review, ['status' => 'x', 'current_step_id' => null, 'finished_at' => now()]],
            ['approval_requests', $review, ['status' => 'approved', 'finished_at' => now()]],
            ['approval_requests', $review, ['status' => 'approved', 'current_step_id' => null]],
            ['approval_requests', $review, ['finished_at' => now()]],
            ['assistance_distributions', $this->a, ['reversed_at' => now()]],
        ] as [$table, $rows, $values]) {
            $this->assertSqlState(self::CHECK, $this->inTenantA(fn () => DB::table($table)->where('id', $rows[$table]['id'])->update($values)));
        }
    }

    public function test_what_must_be_single_is_single(): void
    {
        $workflow = $this->another('workflow');
        $draft = $this->another('draft');
        $review = $this->another('review');
        $decided = $this->another('decided');
        $default = ['assistance_type_id' => null, 'name' => 'n', 'tenant_id' => $this->tenantA->id];
        $this->insert('approval_workflows', $default)();
        $person = [...$draft['assistance_requests'], 'family_id' => null, 'beneficiary_id' => $this->person->id];
        $this->insert('assistance_requests', $person)();
        $numbered = $this->a['assistance_requests']['id'];

        $this->refuse(self::UNIQUE, [
            ['approval_workflows', $default],
            ['approval_workflows', $this->a['approval_workflows']],
            ['approval_workflow_versions', [...$workflow['approval_workflow_versions'], 'version' => 2]],
            ['approval_workflow_versions', $draft['approval_workflow_versions']],
            ['approval_workflow_steps', $workflow['approval_workflow_steps']],
            ['assistance_requests', $draft['assistance_requests']],
            ['assistance_requests', $review['assistance_requests']],
            ['assistance_requests', $person],
            ['assistance_request_revisions', $review['assistance_request_revisions']],
            ['assistance_request_revisions', [...$draft['assistance_request_revisions'], 'revision_number' => 2]],
            ['assistance_request_editors', $draft['assistance_request_editors']],
            ['assistance_request_items', $draft['assistance_request_items']],
            ['approval_requests', $review['approval_requests']],
            ['approval_requests', $decided['approval_requests']],
            ['approval_action_items', $decided['approval_action_items']],
            ['assistance_approved_items', $this->a['assistance_approved_items']],
            ['assistance_allocations', [...$this->a['assistance_allocations'], 'quantity' => 1]],
            ['assistance_distributions', $this->a['assistance_distributions']],
        ]);

        $this->assertSqlState(self::UNIQUE, $this->inTenantA(fn () => DB::table('assistance_requests')->where('id', $draft['assistance_requests']['id'])
            ->update(['status' => 'in_review', 'request_number' => DB::table('assistance_requests')->where('id', $numbered)->value('request_number')])));
        // Two open rounds for one request, although each has its own revision.
        $this->assertSqlState(self::UNIQUE, $this->inTenantA(function () use ($review) {
            $revision = [...$review['assistance_request_revisions'], 'id' => (string) Str::uuid(), 'revision_number' => 2];
            DB::table('assistance_request_revisions')->insert($revision);
            DB::table('assistance_request_revisions')->where('id', $revision['id'])->update(['submitted_at' => now(), 'submitted_by_user_id' => $review['people']['submitter']]);
            DB::table('approval_requests')->insert([...$review['approval_requests'], 'id' => Str::uuid(), 'revision_id' => $revision['id']]);
        }));
        // The same step twice; and the same person at the next step.
        foreach ([[false, 'second', 'first_step'], [true, 'first', 'second_step']] as [$advance, $actor, $step]) {
            $this->assertSqlState(self::UNIQUE, $this->inTenantA(function () use ($review, $advance, $actor, $step) {
                DB::table('approval_actions')->insert($this->action($review));
                if ($advance) {
                    DB::table('approval_requests')->where('id', $review['approval_requests']['id'])->update(['current_step_id' => $review['second_step']['id']]);
                }
                DB::table('approval_actions')->insert($this->action($review, ['actor_user_id' => $review['people'][$actor],
                    'step_id' => $step === 'second_step' ? $review['second_step']['id'] : $review['approval_workflow_steps']['id']]));
            }));
        }
        $this->assertSqlState(self::UNIQUE, $this->inTenantA(function () {
            $delivery = [...$this->a['assistance_distributions'], 'id' => (string) Str::uuid(), 'client_reference' => Str::uuid()];
            DB::table('assistance_distributions')->insert($delivery);
            foreach ([1, 1] as $quantity) {
                DB::table('assistance_distribution_items')->insert([...$this->a['assistance_distribution_items'], 'id' => Str::uuid(), 'distribution_id' => $delivery['id'], 'quantity' => $quantity]);
            }
        }));
    }

    public function test_each_stage_needs_the_one_before(): void
    {
        $workflow = $this->another('workflow');
        $draft = $this->another('draft');
        $review = $this->another('review');
        $free = $this->family('Free')->id;
        $user = $draft['people']['submitter'];
        $approval = ['assistance_request_id' => $draft['assistance_requests']['id'], 'revision_id' => $draft['assistance_request_revisions']['id'], 'workflow_version_id' => $draft['approval_workflow_versions']['id'],
            'current_step_id' => $draft['approval_workflow_steps']['id'], 'submitted_by_user_id' => $user];
        $published = ['published_at' => now(), 'published_by_user_id' => $user];

        $this->refuse(self::INSUFFICIENT_PRIVILEGE, [
            // Everything starts at the beginning.
            ['approval_workflow_versions', [...$draft['approval_workflow_versions'], 'version' => 2, ...$published]],
            ['assistance_requests', [...$draft['assistance_requests'], 'family_id' => $free, 'status' => 'approved', 'request_number' => 99]],
            ['assistance_request_revisions', [...$review['assistance_request_revisions'], 'revision_number' => 2, 'submitted_at' => now(), 'submitted_by_user_id' => $user]],
            ['approval_requests', [...$approval, 'tenant_id' => $this->tenantA->id, 'status' => 'approved', 'current_step_id' => null, 'finished_at' => now()]],
            // No round under a workflow that is not published.
            ['approval_requests', [...$approval, 'tenant_id' => $this->tenantA->id, 'workflow_version_id' => $workflow['approval_workflow_versions']['id'], 'current_step_id' => $workflow['approval_workflow_steps']['id']]],
            // Steps in order; nothing after the end.
            ['approval_actions', $this->action($review, ['step_id' => $review['second_step']['id']])],
            ['approval_actions', $this->action($review, ['actor_user_id' => $review['people']['submitter']])],
            ['approval_actions', $this->action($this->a, ['actor_user_id' => $this->admin->id])],
            ['assistance_approved_items', $this->approvedItem($review)],
            ['assistance_allocations', [...$this->a['assistance_allocations'], 'client_reference' => Str::uuid(), 'assistance_request_id' => $review['assistance_requests']['id']]],
            ['assistance_distributions', [...$this->a['assistance_distributions'], 'client_reference' => Str::uuid(), 'assistance_request_id' => $review['assistance_requests']['id']]],
            ['assistance_allocation_releases', [...$this->a['assistance_allocation_releases'], 'assistance_request_id' => $review['assistance_requests']['id']]],
            ['assistance_request_closures', [...$this->a['assistance_request_closures'], 'assistance_request_id' => $review['assistance_requests']['id']]],
            // Whoever gave the final approval does not record the delivery.
            ['assistance_distributions', [...$this->a['assistance_distributions'], 'client_reference' => Str::uuid(), 'recorded_by_user_id' => $this->a['people']['second']]],
            // Nothing is added to what is published, submitted or delivered.
            ['approval_workflow_steps', [...$draft['approval_workflow_steps'], 'step_order' => 3]],
            ['assistance_request_items', [...$review['assistance_request_items'], 'line_number' => 2]],
        ]);

        // An earlier closing does not count for a new one.
        $close = fn (bool $recorded) => $this->inTenantA(function () use ($recorded) {
            if ($recorded) {
                DB::table('assistance_request_closures')->insert([...$this->a['assistance_request_closures'], 'id' => Str::uuid()]);
            }

            return DB::table('assistance_requests')->where('id', $this->a['assistance_requests']['id'])->update(['status' => 'closed']);
        });
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, $close(false));

        // A delivery that already exists gets no more items, nor does a reversed one.
        $extra = $this->inTenantA(function () {
            $id = (string) Str::uuid();
            DB::table('assistance_allocations')->insert([...$this->a['assistance_allocations'], 'id' => $id, 'client_reference' => Str::uuid(), 'quantity' => 1]);

            return $id;
        })();
        $this->refuse(self::INSUFFICIENT_PRIVILEGE, [['assistance_distribution_items', [...$this->a['assistance_distribution_items'], 'allocation_id' => $extra, 'quantity' => 1]]]);
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, $this->inTenantA(function () {
            $delivery = [...$this->a['assistance_distributions'], 'id' => (string) Str::uuid(), 'client_reference' => Str::uuid()];
            DB::table('assistance_distributions')->insert($delivery);
            DB::table('assistance_distributions')->where('id', $delivery['id'])->update($this->reversal());
            DB::table('assistance_distribution_items')->insert([...$this->a['assistance_distribution_items'], 'id' => Str::uuid(), 'distribution_id' => $delivery['id'], 'quantity' => 1]);
        }));
    }

    /** The application checks this too; here PostgreSQL has to refuse on its own. */
    public function test_nothing_is_allocated_or_delivered_once_a_request_has_ended(): void
    {
        $request = $this->a['assistance_requests']['id'];
        $write = fn (string $table, string $status) => $this->inTenantA(function () use ($table, $status, $request) {
            if ($status === 'closed') {
                DB::table('assistance_request_closures')->insert([...$this->a['assistance_request_closures'], 'id' => (string) Str::uuid()]);
            }
            $this->assertSame(1, DB::table('assistance_requests')->where('id', $request)->update(['status' => $status]));
            $changes = $table === 'assistance_allocations' ? ['quantity' => 1] : [];

            return DB::table($table)->insert([...$this->a[$table], 'id' => (string) Str::uuid(), 'client_reference' => Str::uuid(), ...$changes]);
        });

        foreach (['assistance_allocations', 'assistance_distributions'] as $table) {
            foreach (['completed', 'closed'] as $status) {
                try {
                    $write($table, $status)();
                } catch (QueryException $e) {
                    $this->assertStringContainsString("\"{$table}_need_approval\"", $e->getMessage());

                    continue;
                }

                $this->fail("{$table}: accepted for a request that is {$status}.");
            }

            // The same row is right as long as the request is approved.
            $this->assertTrue($write($table, 'approved')());
        }
    }

    public function test_history_cannot_be_rewritten(): void
    {
        $privileges = fn (string $operation) => DB::table('information_schema.role_column_grants')->where('grantee', DB::getConfig('username'))->where('privilege_type', $operation)
            ->whereIn('table_name', self::TABLES)->orderBy('table_name')->orderBy('column_name')->get()->groupBy('table_name')->map(fn ($c) => $c->pluck('column_name')->implode(' '))->all();
        $this->assertSame([
            'approval_requests' => 'current_step_id finished_at status updated_at',
            'approval_workflow_versions' => 'published_at published_by_user_id updated_at',
            'approval_workflows' => 'is_active name updated_at',
            'assistance_allocations' => 'updated_at',
            'assistance_distributions' => 'returned_on reversal_kind reversal_reason reversed_at reversed_by_user_id updated_at',
            'assistance_request_revisions' => 'eligibility_decision_id notes reason submitted_at submitted_by_user_id updated_at',
            'assistance_requests' => 'priority request_number status updated_at',
        ], $privileges('UPDATE'));
        $this->assertEqualsCanonicalizing(['approval_workflow_steps', 'assistance_request_items'], DB::table('information_schema.role_table_grants')
            ->where('grantee', DB::getConfig('username'))->where('privilege_type', 'DELETE')->whereIn('table_name', self::TABLES)->pluck('table_name')->all());

        // Totals cannot be supplied, nor can the branch or the time of a delivery.
        foreach ([['assistance_approved_items', 'allocated_quantity', 0], ['assistance_allocations', 'delivered_quantity', 0], ['assistance_allocations', 'released_quantity', 0],
            ['assistance_allocations', 'branch_id', $this->branches['A2']], ['assistance_distributions', 'branch_id', $this->branches['A2']], ['assistance_distributions', 'created_at', '2020-01-01']] as [$table, $column, $value]) {
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, $this->insert($table, [...$this->a[$table], $column => $value]));
        }

        $rejected = $this->another('review');
        $withdrawn = $this->another('draft');
        $this->inTenantA(function () use ($rejected, $withdrawn) {
            $set = fn (string $table, array $rows, array $values) => DB::table($table)->where('id', $rows[$table]['id'])->update($values);
            $this->assertSame(1, $set('assistance_requests', $rejected, ['status' => 'rejected']));
            $this->assertSame(1, $set('assistance_requests', $withdrawn, ['status' => 'withdrawn']));
            $this->assertSame(0, $set('assistance_requests', $rejected, ['status' => 'approved']));
            $this->assertSame(0, $set('assistance_requests', $withdrawn, ['status' => 'draft']));
            $this->assertSame(0, $set('approval_workflow_versions', $this->a, ['published_at' => null, 'published_by_user_id' => null]));
            $this->assertSame(0, $set('assistance_request_revisions', $this->a, ['reason' => 'changed']));
            $this->assertSame(0, $set('approval_requests', $this->a, ['status' => 'rejected']));
            $this->assertSame(1, $set('assistance_distributions', $this->a, $this->reversal()));
            $this->assertSame(0, $set('assistance_distributions', $this->a, ['reversed_at' => null, 'reversed_by_user_id' => null, 'reversal_reason' => null]));
            $this->assertSame(0, DB::table('approval_workflow_steps')->where('id', $this->a['approval_workflow_steps']['id'])->delete());
            $this->assertSame(0, DB::table('assistance_request_items')->where('id', $this->a['assistance_request_items']['id'])->delete());
        })();
    }

    public function test_totals_are_kept_and_limited(): void
    {
        // 10 requested, 8 approved, 6 allocated, 4 delivered; another 1 was allocated and released.
        $this->assertSame(['6.00', '4.00', '0.00'], $this->totals());
        $allocation = fn (float $quantity) => $this->insert('assistance_allocations', [...$this->a['assistance_allocations'], 'client_reference' => Str::uuid(), 'quantity' => $quantity]);
        $deliver = fn (float $quantity) => $this->inTenantA(function () use ($quantity) {
            $delivery = [...$this->a['assistance_distributions'], 'id' => (string) Str::uuid(), 'client_reference' => Str::uuid()];
            DB::table('assistance_distributions')->insert($delivery);
            DB::table('assistance_distribution_items')->insert([...$this->a['assistance_distribution_items'], 'id' => Str::uuid(), 'distribution_id' => $delivery['id'], 'quantity' => $quantity]);

            return $delivery['id'];
        });
        $release = fn (float $quantity) => $this->inTenantA(fn () => DB::table('assistance_allocation_releases')->insert([...$this->a['assistance_allocation_releases'], 'id' => Str::uuid(),
            'allocation_id' => $this->a['assistance_allocations']['id'], 'quantity' => $quantity]));

        $this->assertSqlState(self::CHECK, $allocation(2.01));
        $this->assertSqlState(self::CHECK, $deliver(2.01));
        $this->assertSqlState(self::CHECK, $deliver(-1));
        $this->assertSqlState(self::CHECK, $release(2.01));

        $second = $deliver(0.5)();
        $release(1.5)();
        $this->assertSame(['4.50', '4.50', '1.50'], $this->totals());
        $this->assertSqlState(self::CHECK, $deliver(0.01));
        $this->assertSqlState(self::CHECK, $release(0.01));
        $this->assertSqlState(self::CHECK, $allocation(3.51));

        $this->inTenantA(fn () => DB::table('assistance_distributions')->where('id', $second)->update($this->reversal()))();
        $this->assertSame(['4.50', '4.00', '1.50'], $this->totals());
        $allocation(3.5)();
        $this->assertSame('8.00', $this->totals()[0]);
    }

    public function test_a_delivery_is_of_one_kind(): void
    {
        // The same delivery as in setUp, but recorded as goods.
        $this->assertSqlState(self::CHECK, $this->inTenantA(function () {
            $delivery = [...$this->a['assistance_distributions'], 'id' => (string) Str::uuid(), 'client_reference' => Str::uuid(), 'kind' => 'in_kind', 'delivery_method' => 'collection'];
            DB::table('assistance_distributions')->insert($delivery);
            DB::table('assistance_distribution_items')->insert([...$this->a['assistance_distribution_items'], 'id' => Str::uuid(), 'distribution_id' => $delivery['id'], 'quantity' => 1]);
        }));
    }

    public function test_the_currency_is_fixed_once_money_was_requested(): void
    {
        $change = fn ($tenant) => $this->owner()->table('tenants')->where('id', $tenant->id)->update(['currency_code' => 'USD']);
        $this->assertSqlState(self::CHECK, fn () => $change($this->tenantA));
        $draft = $this->another('draft');
        $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, $this->insert('assistance_request_items', [...$draft['assistance_request_items'], 'line_number' => 2, 'unit' => 'USD']));
        // Anything else about the organization, and one without requests, can change.
        $this->assertSame(1, $this->owner()->table('tenants')->where('id', $this->tenantA->id)->update(['name' => 'Renamed']));
        $this->assertSame(1, $change($this->createTenant('charity-new')));
    }

    public function test_a_submitter_cannot_decide_whatever_the_role(): void
    {
        // The policies are for the runtime role; the owner role meets the check constraint behind them.
        $review = $this->another('review');
        $decide = fn (string $person) => $this->owner()->transaction(function ($owner) use ($review, $person) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);

            return $owner->table('approval_actions')->insert($this->action($review, ['actor_user_id' => $review['people'][$person]]));
        });
        $this->assertSqlState(self::CHECK, fn () => $decide('submitter'));
        $this->assertTrue($decide('first'));
    }

    public function test_the_functions_that_write_totals_are_safe(): void
    {
        $functions = DB::select("select proname, prosecdef, array_to_string(proconfig, ',') as settings, has_function_privilege(current_user, oid, 'execute') as callable
            from pg_proc where proname in ('count_allocated_assistance', 'count_delivered_assistance', 'count_released_assistance', 'count_reversed_assistance', 'set_assistance_branch') order by proname");

        $this->assertSame([['count_allocated_assistance', true, false], ['count_delivered_assistance', true, false], ['count_released_assistance', true, false], ['count_reversed_assistance', true, false], ['set_assistance_branch', false, true]],
            array_map(fn ($f) => [$f->proname, $f->prosecdef, $f->callable], $functions));
        $this->assertSame(['search_path=public, pg_temp'], array_values(array_unique(array_column($functions, 'settings'))));
    }

    public function test_the_branch_is_the_subjects_present_one(): void
    {
        $draft = $this->another('draft');
        $free = $this->family('Free', 'A2')->id;

        $this->inTenantA(function () use ($draft, $free) {
            $branch = fn (string $table, string $id) => DB::table($table)->where('id', $id)->value('branch_id');
            DB::table('assistance_requests')->insert([...$draft['assistance_requests'], 'id' => $id = (string) Str::uuid(), 'family_id' => $free, 'branch_id' => $this->branches['A1']]);
            $this->assertSame($this->branches['A2'], $branch('assistance_requests', $id));

            DB::table('families')->whereIn('id', [$this->a['family'], $draft['family']])->update(['branch_id' => $this->branches['A2']]);
            DB::table('assistance_requests')->whereIn('id', [$this->a['assistance_requests']['id'], $draft['assistance_requests']['id']])->update(['priority' => 'urgent']);
            // A draft follows; what was submitted or done stays where it was.
            $this->assertSame($this->branches['A2'], $branch('assistance_requests', $draft['assistance_requests']['id']));
            $this->assertSame($this->branches['A1'], $branch('assistance_requests', $this->a['assistance_requests']['id']));

            foreach (['assistance_allocations' => ['quantity' => 1], 'assistance_distributions' => []] as $table => $values) {
                $this->assertSame($this->branches['A1'], $branch($table, $this->a[$table]['id']));
                DB::table($table)->insert([...$this->a[$table], ...$values, 'id' => $id = (string) Str::uuid(), 'client_reference' => Str::uuid()]);
                $this->assertSame($this->branches['A2'], $branch($table, $id));
            }
        })();
    }

    private function action(array $rows, array $values = []): array
    {
        return [
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantA->id, 'approval_request_id' => $rows['approval_requests']['id'], 'workflow_version_id' => $rows['approval_workflow_versions']['id'],
            'step_id' => $rows['approval_workflow_steps']['id'], 'submitted_by_user_id' => $rows['people']['submitter'], 'actor_user_id' => $rows['people']['first'],
            'action' => 'approve', 'comment' => null, 'created_at' => now(), ...$values,
        ];
    }

    private function approvedItem(array $rows, array $values = []): array
    {
        return [
            'tenant_id' => $this->tenantA->id, 'assistance_request_id' => $rows['assistance_requests']['id'], 'revision_id' => $rows['assistance_request_revisions']['id'],
            'approval_request_id' => $rows['approval_requests']['id'], 'request_item_id' => $rows['assistance_request_items']['id'], 'requested_quantity' => 10, 'approved_quantity' => 8, ...$values,
        ];
    }

    private function reversal(): array
    {
        return ['reversed_at' => now(), 'reversed_by_user_id' => $this->admin->id, 'reversal_reason' => 'r'];
    }

    /** @return list<string> Allocated, delivered and released. */
    private function totals(): array
    {
        return $this->inTenantA(fn () => [
            DB::table('assistance_approved_items')->where('id', $this->a['assistance_approved_items']['id'])->value('allocated_quantity'),
            ...array_values((array) DB::table('assistance_allocations')->where('id', $this->a['assistance_allocations']['id'])->first(['delivered_quantity', 'released_quantity'])),
        ])();
    }

    /** @param list<array{string, array}> $rows */
    private function refuse(string $state, array $rows): void
    {
        foreach ($rows as $i => [$table, $row]) {
            try {
                $this->insert($table, $row)();
            } catch (QueryException $e) {
                $this->assertSame($state, $e->getCode(), "Row {$i}: {$e->getMessage()}");

                continue;
            }

            $this->fail("Row {$i}, for {$table}, was not refused.");
        }
    }

    private function inTenantA(\Closure $callback): \Closure
    {
        return fn () => $this->withDatabaseTenant($this->tenantA, function () use ($callback) {
            $this->presentSignIn($this->admin);

            return $callback();
        });
    }

    private function insert(string $table, array $row): \Closure
    {
        return $this->inTenantA(fn () => DB::table($table)->insert([...$row, 'id' => (string) Str::uuid()]));
    }
}
