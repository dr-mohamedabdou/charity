<?php

namespace Tests\Feature\SocialAssessment;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/** Row-level security and constraints, using plain queries as the runtime role. */
class SocialAssessmentIsolationTest extends SocialAssessmentTestCase
{
    private const CHECK_VIOLATION = '23514';

    private const TABLES = [
        'assessment_criteria', 'assessment_criterion_versions', 'social_assessments', 'assessment_values',
        'beneficiary_classifications', 'beneficiary_classification_assignments', 'assistance_types', 'eligibility_history',
    ];

    /** One row of each table for tenants A and B, by tenant and table. */
    private array $rows = [];

    protected function setUp(): void
    {
        parent::setUp();

        $subjects = [
            'A' => [$this->tenantA, $this->family->id, $this->admin->id],
            'B' => [$this->tenantB, $this->family('F1', 'B1', $this->tenantB)->id, $this->createUser($this->tenantB, 'user@b.test')->id],
        ];

        foreach ($subjects as $key => [$tenant, $familyId, $userId]) {
            $id = array_combine(self::TABLES, array_map(fn () => (string) Str::uuid(), self::TABLES));
            $common = ['tenant_id' => $tenant->id];
            $about = [...$common, 'family_id' => $familyId, 'beneficiary_id' => null];

            $this->rows[$key] = [
                'assessment_criteria' => [...$common, 'code' => 'c'],
                'assessment_criterion_versions' => [...$common, 'assessment_criterion_id' => $id['assessment_criteria'], 'version' => 1, 'name' => 'n', 'data_type' => 'text', 'created_at' => now()],
                'social_assessments' => [...$about, 'researcher_user_id' => $userId, 'assessment_date' => '2026-01-01'],
                'assessment_values' => [...$common, 'social_assessment_id' => $id['social_assessments'], 'assessment_criterion_id' => $id['assessment_criteria'], 'criterion_version_id' => $id['assessment_criterion_versions'], 'data_type' => 'text'],
                'beneficiary_classifications' => [...$common, 'code' => 'k', 'category' => 'x', 'name' => 'n'],
                'beneficiary_classification_assignments' => [...$about, 'classification_id' => $id['beneficiary_classifications'], 'category' => 'x', 'classification_name' => 'n', 'reason' => 'r', 'effective_from' => '2026-01-01', 'assigned_by_user_id' => $userId],
                'assistance_types' => [...$common, 'code' => 't', 'name' => 'n'],
                'eligibility_history' => [...$about, 'assistance_type_id' => $id['assistance_types'], 'assistance_type_name' => 'n', 'decision_number' => 1, 'status' => 'eligible', 'effective_from' => '2026-01-01', 'decided_on' => '2026-01-01', 'rationale' => 'r', 'decided_by_user_id' => $userId, 'created_at' => now()],
            ];

            $this->prepare($tenant, function () use ($key, $id) {
                foreach (self::TABLES as $table) {
                    $this->rows[$key][$table]['id'] = $id[$table];
                    DB::table($table)->insert($this->rows[$key][$table]);
                }
            });
        }
    }

    public function test_rows_are_visible_only_to_their_tenant(): void
    {
        foreach (['A' => $this->tenantA, 'B' => $this->tenantB] as $tenant) {
            $this->withDatabaseTenant($tenant, function () use ($tenant) {
                foreach (self::TABLES as $table) {
                    $this->assertSame([$tenant->id], DB::table($table)->pluck('tenant_id')->all(), $table);
                }
            });
        }
    }

    public function test_everything_is_closed_without_a_tenant(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }

        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => DB::table('assistance_types')->insert(['tenant_id' => $this->tenantA->id, 'code' => 'z', 'name' => 'z']));
    }

    public function test_another_tenants_rows_cannot_be_written(): void
    {
        foreach (self::TABLES as $table) {
            // For records about a subject, that subject is not even found.
            $about = array_key_exists('family_id', $this->rows['B'][$table]);
            $this->assertSqlState($about ? self::FOREIGN_KEY_VIOLATION : self::INSUFFICIENT_PRIVILEGE, $this->insertInA($table, $this->rows['B'][$table]));
        }

        $this->withDatabaseTenant($this->tenantA, function () {
            $b = $this->tenantB->id;
            $this->assertSame(0, DB::table('social_assessments')->where('tenant_id', $b)->update(['notes' => 'x']));
            $this->assertSame(0, DB::table('beneficiary_classifications')->where('tenant_id', $b)->update(['name' => 'x']));
        });
    }

    #[DataProvider('references')]
    public function test_references_to_another_tenant_are_rejected(string $table, string $column, string $parent): void
    {
        $parentId = $parent === 'users' ? $this->rows['B']['social_assessments']['researcher_user_id'] : $this->rows['B'][$parent]['id'] ?? $this->rows['B']['social_assessments']['family_id'];
        $new = match ($table) {
            'assessment_criterion_versions' => ['version' => 2],
            'eligibility_history' => ['decision_number' => 2],
            // Ended, so that the rule on current classifications is not what stops it.
            'beneficiary_classification_assignments' => ['effective_to' => '2026-01-02', 'ended_by_user_id' => $this->admin->id],
            default => [],
        };

        $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, $this->insertInA($table, [...$this->rows['A'][$table], ...$new, $column => $parentId]));
    }

    public static function references(): array
    {
        $references = [
            ['assessment_criterion_versions', 'assessment_criterion_id', 'assessment_criteria'],
            ['social_assessments', 'family_id', 'families'],
            ['social_assessments', 'researcher_user_id', 'users'],
            ['social_assessments', 'corrects_assessment_id', 'social_assessments'],
            ['assessment_values', 'assessment_criterion_id', 'assessment_criteria'],
            ['beneficiary_classification_assignments', 'family_id', 'families'],
            ['beneficiary_classification_assignments', 'classification_id', 'beneficiary_classifications'],
            ['beneficiary_classification_assignments', 'assigned_by_user_id', 'users'],
            ['eligibility_history', 'family_id', 'families'],
            ['eligibility_history', 'assistance_type_id', 'assistance_types'],
            ['eligibility_history', 'social_assessment_id', 'social_assessments'],
            ['eligibility_history', 'decided_by_user_id', 'users'],
        ];

        return array_combine(array_map(fn ($r) => "{$r[0]}.{$r[1]}", $references), $references);
    }

    public function test_every_record_has_exactly_one_subject(): void
    {
        foreach (['social_assessments', 'beneficiary_classification_assignments', 'eligibility_history'] as $table) {
            foreach ([['beneficiary_id' => $this->person->id], ['family_id' => null]] as $subject) {
                $this->assertSqlState(self::CHECK_VIOLATION, $this->insertInA($table, [...$this->rows['A'][$table], ...$subject]));
            }

            // Fixed once saved.
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, $this->inTenantA(fn () => DB::table($table)->update(['family_id' => null, 'beneficiary_id' => $this->person->id])));
        }

        $this->insertInA('social_assessments', [...$this->rows['A']['social_assessments'], 'family_id' => null, 'beneficiary_id' => $this->person->id])();
    }

    public function test_the_branch_is_the_subjects_whatever_is_supplied(): void
    {
        foreach (['social_assessments', 'beneficiary_classification_assignments', 'eligibility_history'] as $table) {
            $elsewhere = $this->family("X-{$table}", 'A2')->id;

            $this->inTenantA(function () use ($table, $elsewhere) {
                $this->assertSame([$this->branches['A1']], DB::table($table)->pluck('branch_id')->all());
                DB::table($table)->insert([...$this->rows['A'][$table], 'id' => Str::uuid(), 'family_id' => $elsewhere, 'branch_id' => $this->branches['A1']]);
                $this->assertSame($this->branches['A2'], DB::table($table)->where('family_id', $elsewhere)->value('branch_id'));
            })();
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, $this->inTenantA(fn () => DB::table($table)->update(['branch_id' => $this->branches['A2']])));
        }
    }

    public function test_nothing_can_be_deleted_and_history_cannot_be_rewritten(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, $this->inTenantA(fn () => DB::table($table)->delete()));
        }

        foreach ([
            'assessment_criterion_versions' => 'name', 'eligibility_history' => 'status', 'assessment_criteria' => 'code',
            'beneficiary_classifications' => 'category', 'beneficiary_classification_assignments' => 'reason',
            'assistance_types' => 'code', 'assessment_values' => 'criterion_version_id',
        ] as $table => $column) {
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, $this->inTenantA(fn () => DB::table($table)->update([$column => DB::raw($column)])));
        }
    }

    public function test_a_closed_assessment_and_its_answers_are_frozen(): void
    {
        $this->inTenantA(function () {
            $this->assertSame(1, DB::table('assessment_values')->update(['value_text' => 'before']));
            $this->assertSame(1, DB::table('social_assessments')->update(['status' => 'completed', 'completed_at' => now(), 'completed_by_user_id' => $this->admin->id]));

            $this->assertSame(0, DB::table('social_assessments')->update(['notes' => 'changed']));
            $this->assertSame(0, DB::table('social_assessments')->update(['status' => 'draft', 'completed_at' => null, 'completed_by_user_id' => null]));
            $this->assertSame(0, DB::table('assessment_values')->update(['value_text' => 'after']));
            $this->assertSame('before', DB::table('assessment_values')->value('value_text'));
        })();

        // No late answers, and no assessment that was never a draft.
        $criterion = $this->criterion('late');
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, $this->insertInA('assessment_values', [
            ...$this->rows['A']['assessment_values'], 'assessment_criterion_id' => $criterion->id, 'criterion_version_id' => $criterion->currentVersion->id,
        ]));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, $this->insertInA('social_assessments', [
            ...$this->rows['A']['social_assessments'], 'status' => 'completed', 'completed_at' => now(), 'completed_by_user_id' => $this->admin->id,
        ]));
    }

    public function test_an_ended_classification_is_frozen(): void
    {
        $this->inTenantA(function () {
            $table = DB::table('beneficiary_classification_assignments');
            $this->assertSame(1, $table->clone()->update(['effective_to' => '2026-02-01', 'ended_by_user_id' => $this->admin->id]));
            $this->assertSame(0, $table->clone()->update(['effective_to' => null, 'ended_by_user_id' => null]));
            $this->assertSame('2026-02-01', $table->clone()->value('effective_to'));
        })();
    }

    public function test_postgresql_allows_one_current_classification_per_category(): void
    {
        $row = $this->rows['A']['beneficiary_classification_assignments'];
        $this->assertSqlState(self::UNIQUE_VIOLATION, $this->insertInA('beneficiary_classification_assignments', $row));

        $person = [...$row, 'family_id' => null, 'beneficiary_id' => $this->person->id];
        $this->insertInA('beneficiary_classification_assignments', $person)();
        $this->assertSqlState(self::UNIQUE_VIOLATION, $this->insertInA('beneficiary_classification_assignments', $person));
        $this->insertInA('beneficiary_classification_assignments', [...$row, 'effective_to' => '2026-01-02', 'ended_by_user_id' => $this->admin->id])();

        // The category cannot be misstated to get round this.
        $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, $this->insertInA('beneficiary_classification_assignments', [...$row, 'category' => 'other']));
    }

    public function test_postgresql_refuses_two_decisions_with_the_same_number_and_two_corrections(): void
    {
        $this->assertSqlState(self::UNIQUE_VIOLATION, $this->insertInA('eligibility_history', $this->rows['A']['eligibility_history']));

        $correction = [...$this->rows['A']['social_assessments'], 'corrects_assessment_id' => $this->rows['A']['social_assessments']['id']];
        $this->insertInA('social_assessments', $correction)();
        $this->assertSqlState(self::UNIQUE_VIOLATION, $this->insertInA('social_assessments', $correction));
    }

    public function test_codes_versions_and_answers_are_unique(): void
    {
        foreach (['assessment_criteria', 'beneficiary_classifications', 'assistance_types', 'assessment_criterion_versions', 'assessment_values'] as $table) {
            $this->assertSqlState(self::UNIQUE_VIOLATION, $this->insertInA($table, $this->rows['A'][$table]));
        }
    }

    public function test_decisions_about_a_beneficiary_are_numbered_once(): void
    {
        $decision = [...$this->rows['A']['eligibility_history'], 'family_id' => null, 'beneficiary_id' => $this->person->id];

        $this->insertInA('eligibility_history', $decision)();
        $this->assertSqlState(self::UNIQUE_VIOLATION, $this->insertInA('eligibility_history', $decision));
    }

    public function test_records_cannot_be_closed_in_the_name_of_another_tenants_user(): void
    {
        $foreign = $this->rows['B']['social_assessments']['researcher_user_id'];

        $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, $this->inTenantA(fn () => DB::table('social_assessments')
            ->update(['status' => 'completed', 'completed_at' => now(), 'completed_by_user_id' => $foreign])));
        $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, $this->inTenantA(fn () => DB::table('beneficiary_classification_assignments')
            ->update(['effective_to' => '2026-02-01', 'ended_by_user_id' => $foreign])));
    }

    public function test_an_assessment_cannot_correct_itself(): void
    {
        $id = (string) Str::uuid();

        $this->assertSqlState(self::CHECK_VIOLATION, $this->inTenantA(fn () => DB::table('social_assessments')
            ->insert([...$this->rows['A']['social_assessments'], 'id' => $id, 'corrects_assessment_id' => $id])));
    }

    public function test_the_branch_function_looks_at_temporary_tables_last(): void
    {
        $this->assertSame('{"search_path=public, pg_temp"}', DB::scalar("select proconfig from pg_proc where proname = 'set_subject_branch'"));
    }

    public function test_linked_assessments_must_concern_the_same_subject(): void
    {
        $assessment = $this->rows['A']['social_assessments']['id'];
        $person = ['family_id' => null, 'beneficiary_id' => $this->person->id];

        foreach ([['eligibility_history', 'social_assessment_id'], ['social_assessments', 'corrects_assessment_id']] as [$table, $column]) {
            foreach ([$person, ['family_id' => $this->family("Y-{$table}")->id]] as $subject) {
                $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, $this->insertInA($table, [...$this->rows['A'][$table], ...$subject, $column => $assessment]));
            }
        }
    }

    public function test_answers_must_match_the_type_of_the_criterion(): void
    {
        foreach (['value_number' => 1, 'value_boolean' => true, 'value_option' => 'x'] as $column => $value) {
            $this->assertSqlState(self::CHECK_VIOLATION, $this->inTenantA(fn () => DB::table('assessment_values')->update([$column => $value])));
        }

        $other = $this->criterion('other');
        $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, $this->insertInA('assessment_values', [
            ...$this->rows['A']['assessment_values'], 'assessment_criterion_id' => $other->id, 'criterion_version_id' => $other->currentVersion->id, 'data_type' => 'number',
        ]));
    }

    public function test_invalid_values_are_rejected(): void
    {
        $user = $this->admin->id;
        $version = [...$this->rows['A']['assessment_criterion_versions'], 'version' => 9];

        foreach ([
            ['social_assessments', ['status' => 'approved']], ['social_assessments', ['status' => 'completed']], ['social_assessments', ['completed_at' => now()]],
            ['social_assessments', ['total_score' => 50]], ['beneficiary_classification_assignments', ['effective_to' => '2025-12-31', 'ended_by_user_id' => $user]],
            ['beneficiary_classification_assignments', ['effective_to' => '2026-02-01']], ['assessment_values', ['points' => 101]], ['assistance_types', ['applies_to' => 'x']], ['assessment_criteria', ['applies_to' => 'x']],
        ] as [$table, $change]) {
            $this->assertSqlState(self::CHECK_VIOLATION, $this->inTenantA(fn () => DB::table($table)->update($change)));
        }

        foreach ([
            ['data_type' => 'date'], ['options' => '[]'], ['data_type' => 'select'], ['weight' => 1, 'is_required' => true],
            ['data_type' => 'boolean', 'weight' => 1, 'points_if_yes' => 1, 'points_if_no' => 0], ['data_type' => 'boolean', 'weight' => 1, 'is_required' => true],
            ['data_type' => 'boolean', 'points_if_yes' => 1],
        ] as $change) {
            $this->assertSqlState(self::CHECK_VIOLATION, $this->insertInA('assessment_criterion_versions', [...$version, ...$change]));
        }

        foreach ([['version' => 0], ['version' => -1]] as $change) {
            $this->assertSqlState(self::CHECK_VIOLATION, $this->insertInA('assessment_criterion_versions', [...$version, ...$change]));
        }

        foreach ([['decision_number' => 0], ['status' => 'pending'], ['expires_at' => '2025-12-31']] as $change) {
            $this->assertSqlState(self::CHECK_VIOLATION, $this->insertInA('eligibility_history', [...$this->rows['A']['eligibility_history'], 'decision_number' => 2, ...$change]));
        }
    }

    private function inTenantA(callable $callback): \Closure
    {
        return fn () => $this->withDatabaseTenant($this->tenantA, function () use ($callback) {
            $this->presentSignIn($this->admin);

            return $callback();
        });
    }

    /** With a new ID, unless the row says otherwise. */
    private function insertInA(string $table, array $row): \Closure
    {
        return $this->inTenantA(fn () => DB::table($table)->insert([...$row, 'id' => (string) Str::uuid()]));
    }
}
