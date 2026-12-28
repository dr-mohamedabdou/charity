<?php

// Run by the concurrency tests as a separate process, to be a real second request.
// Arguments: the operation, then the tenant, the actor and the two IDs or codes the operation needs. Prints "done" or "refused".

use App\Domain\Approvals\ApprovalDecision;
use App\Domain\Assistance\Models\Allocation;
use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Assistance\Models\Distribution;
use App\Domain\Assistance\Services\AllocationService;
use App\Domain\Assistance\Services\ApprovalService;
use App\Domain\Assistance\Services\AssistanceRequestService;
use App\Domain\Assistance\Services\DistributionService;
use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Beneficiaries\Services\FamilyMembershipService;
use App\Domain\Beneficiaries\Services\FamilyService;
use App\Domain\Documents\Models\Document;
use App\Domain\Documents\Services\DocumentAccess;
use App\Domain\Documents\Services\DocumentDecisions;
use App\Domain\Documents\Services\DocumentKeeping;
use App\Domain\Documents\Services\EvidenceRequirements;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\AccountService;
use App\Domain\Finance\Services\ClosingService;
use App\Domain\Finance\Services\ReversalService;
use App\Domain\Finance\Services\SetupService;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\SignIns;
use App\Domain\SocialAssessment\Models\SocialAssessment;
use App\Domain\SocialAssessment\Services\ClassificationAssignmentService;
use App\Domain\SocialAssessment\Services\EligibilityService;
use App\Domain\SocialAssessment\Services\SocialAssessmentService;
use App\Domain\Tenancy\TenantDatabaseContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! str_ends_with((string) config('database.connections.pgsql.database'), '_test')) {
    exit('Refusing to run outside a test database.');
}

[, $operation, $tenantId, $actorId, $firstId, $secondId] = $argv;

try {
    $app->make(TenantDatabaseContext::class)->run($tenantId, function () use ($app, $operation, $actorId, $firstId, $secondId) {
        $actor = User::findOrFail($actorId);
        // As in a request, PostgreSQL knows who is signed in.
        $signIns = $app->make(SignIns::class);
        $signIns->present($signIns->open($actor->setRawAttributes([...$actor->getAttributes(), 'password' => $signIns->findPassword($actor->tenant_id, $actor->email)->password_hash], true)));
        $family = fn () => Family::findOrFail($firstId);
        $beneficiary = fn () => Beneficiary::findOrFail($secondId);
        $request = fn () => AssistanceRequest::findOrFail($firstId);
        $service = fn (string $class) => $app->make($class);

        match ($operation) {
            'assign' => $service(FamilyMembershipService::class)->assign($actor, $family(), $beneficiary()),
            'head' => $service(FamilyMembershipService::class)->changeHead($actor, $family(), $beneficiary()),
            'move' => $service(FamilyService::class)->moveToBranch($actor, $family(), ['branch_id' => $secondId]),
            'answer' => $service(SocialAssessmentService::class)->update($actor, SocialAssessment::findOrFail($firstId), ['values' => [$secondId => 'late']]),
            'classify' => $service(ClassificationAssignmentService::class)->assign($actor, ['family_id' => $firstId, 'classification_id' => $secondId, 'reason' => 'x']),
            'suspend' => $service(EligibilityService::class)->decide($actor, ['family_id' => $firstId, 'assistance_type_id' => $secondId, 'status' => 'suspended', 'rationale' => 'x']),
            'post-with-reversal' => $service(TransactionService::class)->post($actor, FinancialTransaction::findOrFail($firstId), ['version' => 1, 'with_reversal_id' => $secondId]),
            'post-transaction' => $service(TransactionService::class)->post($actor, FinancialTransaction::findOrFail($firstId), ['version' => $secondId]),
            'reverse-transaction' => $service(ReversalService::class)->reverse($actor, FinancialTransaction::findOrFail($firstId), ['kind' => 'correction', 'reason' => 'x', 'client_reference' => $secondId]),
            'record-income' => $service(TransactionService::class)->record($actor, json_decode($firstId, true)),
            'close-books' => $service(ClosingService::class)->close($actor, ['closed_through' => $firstId, 'pending_drafts' => $secondId]),
            'set-up' => $service(SetupService::class)->setUp($actor, json_decode($firstId, true)),
            'pay' => $service(DistributionService::class)->deliver($actor, $request(), json_decode($secondId, true)),
            'take-back' => $service(DistributionService::class)->reverse($actor, Distribution::findOrFail($firstId), json_decode($secondId, true)),
            'end-account' => $service(AccountService::class)->deactivate($actor, FinancialAccount::findOrFail($firstId), ['reason' => $secondId]),
            'draft' => $service(AssistanceRequestService::class)->create($actor, ['family_id' => $firstId, 'assistance_type_id' => $secondId]),
            'approve' => $service(ApprovalService::class)->decide($actor, $request(), ApprovalDecision::Approve, ['step_id' => $secondId]),
            'allocate' => $service(AllocationService::class)->allocate($actor, $request(), ['approved_item_id' => $secondId, 'quantity' => 600, 'client_reference' => (string) Str::uuid()]),
            'mark-ordinary' => $service(DocumentAccess::class)->markSensitive($actor, Document::findOrFail($firstId), ['is_sensitive' => false]),
            'accept-document' => $service(DocumentDecisions::class)->accept($actor, Document::findOrFail($firstId), ['version' => $secondId]),
            'reject-document' => $service(DocumentDecisions::class)->reject($actor, Document::findOrFail($firstId), ['reason' => $secondId]),
            'request-deletion' => $service(DocumentKeeping::class)->requestDeletion($actor, Document::findOrFail($firstId), ['ground' => 'must_not_be_here', 'reason' => $secondId]),
            'hold-documents' => $service(DocumentKeeping::class)->hold($actor, FinancialTransaction::findOrFail($firstId), ['is_on_hold' => true, 'reason' => $secondId]),
            'evidence-rule' => $service(EvidenceRequirements::class)->addRule($actor, json_decode($firstId, true)),
            'release' => $service(AllocationService::class)->release($actor, Allocation::findOrFail($secondId), ['reason' => 'x']),
            'close' => $service(AllocationService::class)->close($actor, $request(), ['reason' => 'x']),
            'reverse' => $service(DistributionService::class)->reverse($actor, Distribution::findOrFail($secondId), ['reason' => 'x']),
            'deliver' => $service(DistributionService::class)->deliver($actor, $request(), [
                'delivery_method' => 'cash', 'acknowledgement' => 'signature', 'recipient_name' => 'x', 'recipient_relationship' => 'x',
                'client_reference' => (string) Str::uuid(), 'items' => [['allocation_id' => $secondId, 'quantity' => 600]],
            ]),
        };
    });
    echo 'done';
} catch (ValidationException) {
    echo 'refused';
}
