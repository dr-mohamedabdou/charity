<?php

namespace Tests\Feature\SocialAssessment;

use Illuminate\Support\Facades\DB;
use Tests\Feature\RunsConcurrently;

class SocialAssessmentConcurrencyTest extends SocialAssessmentTestCase
{
    use RunsConcurrently;

    public function test_an_answer_cannot_slip_in_while_the_assessment_is_completed(): void
    {
        $this->criterion('story');
        $assessment = $this->startAssessment();

        $completing = $this->connect();
        pg_query_params($completing, "update social_assessments set status = 'completed', completed_at = now(), completed_by_user_id = $1", [$this->admin->id]);

        $this->assertRefusedOnceCommitted($completing, 'answer', $assessment->id, 'story');
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertNull(DB::table('assessment_values')->value('value_text')));
    }

    public function test_the_same_classification_cannot_be_assigned_twice_at_once(): void
    {
        $classification = $this->classification('high');

        $first = $this->connect();
        pg_query_params($first, "insert into beneficiary_classification_assignments
            (tenant_id, family_id, classification_id, category, classification_name, reason, effective_from, assigned_by_user_id)
            values ($1, $2, $3, 'Priority', 'n', 'r', '2026-01-01', $4)", [$this->tenantA->id, $this->family->id, $classification->id, $this->admin->id]);

        $this->assertRefusedOnceCommitted($first, 'classify', $this->family->id, $classification->id);
    }

    public function test_an_eligibility_decision_takes_account_of_one_made_at_the_same_time(): void
    {
        $type = $this->supportType('food');
        $this->decide($type, 'eligible', ['effective_from' => '2026-01-01']);

        $first = $this->connect();
        pg_query_params($first, "insert into eligibility_history
            (tenant_id, family_id, assistance_type_id, assistance_type_name, decision_number, status, effective_from, decided_on, rationale, decided_by_user_id, created_at)
            values ($1, $2, $3, 'n', 2, 'ineligible', '2026-02-01', '2026-02-01', 'r', $4, now())", [$this->tenantA->id, $this->family->id, $type->id, $this->admin->id]);

        // Allowed after the first decision, but no longer after the second.
        $this->assertRefusedOnceCommitted($first, 'suspend', $this->family->id, $type->id);
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame(2, DB::table('eligibility_history')->count()));
    }

    private function assertRefusedOnceCommitted($connection, string $operation, string $first, string $second): void
    {
        $process = $this->startProcess($operation, $first, $second);
        $this->waitUntilBlocked(1);
        pg_query($connection, 'commit');
        pg_close($connection);

        $this->assertSame('refused', $this->outcome($process));
    }
}
