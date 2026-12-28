<?php

use App\Http\Controllers\Assistance\ApprovalWorkflowController;
use App\Http\Controllers\Assistance\AssistanceRequestController;
use App\Http\Controllers\Assistance\DeliveryController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\Beneficiaries\BeneficiaryContactController;
use App\Http\Controllers\Beneficiaries\BeneficiaryController;
use App\Http\Controllers\Beneficiaries\FamilyController;
use App\Http\Controllers\Beneficiaries\FamilyMembershipController;
use App\Http\Controllers\Finance\DocumentKeepingController;
use App\Http\Controllers\Finance\FinancialAccountController;
use App\Http\Controllers\Finance\FinancialCategoryController;
use App\Http\Controllers\Finance\FinancialClosingController;
use App\Http\Controllers\Finance\FinancialDocumentController;
use App\Http\Controllers\Finance\FinancialEvidenceController;
use App\Http\Controllers\Finance\FinancialReportController;
use App\Http\Controllers\Finance\FinancialSetupController;
use App\Http\Controllers\Finance\FinancialTransactionController;
use App\Http\Controllers\SocialAssessment\ClassificationAssignmentController;
use App\Http\Controllers\SocialAssessment\DefinitionController;
use App\Http\Controllers\SocialAssessment\EligibilityController;
use App\Http\Controllers\SocialAssessment\SocialAssessmentController;
use Illuminate\Support\Facades\Route;

// Every tenant-facing route needs 'tenant'. Protected ones also need 'auth' and
// 'auth.session', which ends sessions opened before a password change.
Route::middleware('tenant')->group(function () {
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:login')->name('login');

    Route::middleware(['auth', 'auth.session'])->group(function () {
        Route::get('/me', [SessionController::class, 'show']);
        Route::post('/logout', [SessionController::class, 'destroy']);

        // Reads are authorized here. Every change is authorized by its service.
        Route::controller(FamilyController::class)->prefix('/families')->group(function () {
            Route::get('/', 'index')->middleware('can:families.view');
            Route::post('/', 'store');
            Route::get('/{family}', 'show')->middleware('can:families.view,family');
            Route::patch('/{family}', 'update');
            Route::post('/{family}/move', 'move');
            Route::post('/{family}/archive', 'archive');
            Route::post('/{family}/restore', 'restore');
        });

        Route::controller(BeneficiaryController::class)->prefix('/beneficiaries')->group(function () {
            Route::get('/', 'index')->middleware('can:beneficiaries.view');
            Route::post('/', 'store');
            Route::post('/lookup', 'lookup')->middleware(['can:beneficiaries.view', 'can:beneficiaries.view_sensitive']);
            Route::get('/{beneficiary}', 'show')->middleware('can:beneficiaries.view,beneficiary');
            Route::patch('/{beneficiary}', 'update');
            Route::post('/{beneficiary}/archive', 'archive');
            Route::post('/{beneficiary}/restore', 'restore');
        });

        Route::controller(FamilyMembershipController::class)->scopeBindings()->group(function () {
            Route::middleware(['can:families.view,family', 'can:beneficiaries.view'])->group(function () {
                Route::get('/families/{family}/members', 'members');
                Route::get('/families/{family}/membership-history', 'familyHistory');
            });
            Route::get('/beneficiaries/{beneficiary}/membership-history', 'beneficiaryHistory')
                ->middleware(['can:beneficiaries.view,beneficiary', 'can:families.view']);

            Route::post('/families/{family}/members', 'assign');
            Route::patch('/families/{family}/members/{membership}', 'update');
            Route::put('/families/{family}/head', 'changeHead');
            Route::post('/beneficiaries/{beneficiary}/end-membership', 'end');
            Route::post('/beneficiaries/{beneficiary}/transfer', 'transfer');
        });

        Route::controller(BeneficiaryContactController::class)->prefix('/beneficiaries/{beneficiary}/contacts')->scopeBindings()->group(function () {
            Route::get('/', 'index')->middleware('can:beneficiary_contacts.view,beneficiary');
            Route::post('/', 'store');
            Route::patch('/{contact}', 'update');
            Route::delete('/{contact}', 'destroy');
        });

        Route::controller(SocialAssessmentController::class)->prefix('/social-assessments')->group(function () {
            Route::get('/', 'index')->middleware('can:social_assessments.view');
            Route::post('/', 'store');
            Route::get('/{assessment}', 'show')->middleware('can:social_assessments.view,assessment');
            Route::patch('/{assessment}', 'update');
            Route::post('/{assessment}/complete', 'complete');
            Route::post('/{assessment}/cancel', 'cancel');
        });

        // Definitions belong to the whole organization; the controller authorizes reading them.
        Route::controller(DefinitionController::class)->group(function () {
            Route::get('/assessment-criteria', 'criteria');
            Route::post('/assessment-criteria', 'storeCriterion');
            Route::patch('/assessment-criteria/{criterion}', 'updateCriterion');
            Route::get('/assessment-criteria/{criterion}/versions', 'criterionVersions');
            Route::get('/classifications', 'classifications');
            Route::post('/classifications', 'storeClassification');
            Route::patch('/classifications/{classification}', 'updateClassification');
            Route::get('/assistance-types', 'assistanceTypes');
            Route::post('/assistance-types', 'storeAssistanceType');
            Route::patch('/assistance-types/{type}', 'updateAssistanceType');
        });

        Route::controller(ClassificationAssignmentController::class)->prefix('/classification-assignments')->group(function () {
            Route::get('/', 'index')->middleware('can:classifications.view');
            Route::post('/', 'store');
            Route::post('/{assignment}/end', 'end');
        });

        Route::controller(EligibilityController::class)->prefix('/eligibility-decisions')->group(function () {
            Route::get('/', 'index')->middleware('can:eligibility.view');
            Route::post('/', 'store');
        });

        // Services check the permission and branch for every change.
        Route::controller(ApprovalWorkflowController::class)->middleware('can:approval_workflows.manage')->group(function () {
            Route::get('/approval-roles', 'roles');
            Route::get('/approval-workflows', 'index');
            Route::post('/approval-workflows', 'store');
            Route::patch('/approval-workflows/{workflow}', 'update');
            Route::put('/approval-workflows/{workflow}/draft', 'saveDraft');
            Route::post('/approval-workflows/{workflow}/publish', 'publish');
        });

        Route::controller(AssistanceRequestController::class)->prefix('/assistance-requests')->group(function () {
            Route::get('/', 'index')->middleware('can:assistance_requests.view');
            Route::post('/', 'store');
            Route::get('/pending-approval', 'pending');
            Route::get('/{assistanceRequest}', 'show')->middleware('can:assistance_requests.view,assistanceRequest');
            Route::patch('/{assistanceRequest}', 'update');

            foreach (['submit', 'withdraw', 'approve', 'reject', 'return', 'close'] as $action) {
                Route::post("/{assistanceRequest}/{$action}", $action);
            }
        });

        Route::controller(DeliveryController::class)->group(function () {
            Route::get('/assistance-requests/{assistanceRequest}/allocations', 'allocations')->middleware('can:assistance_requests.view,assistanceRequest');
            Route::post('/assistance-requests/{assistanceRequest}/allocations', 'allocate');
            Route::post('/assistance-allocations/{allocation}/release', 'release');
            Route::get('/assistance-requests/{assistanceRequest}/distributions', 'distributions')->middleware('can:assistance_distributions.view,assistanceRequest');
            Route::post('/assistance-requests/{assistanceRequest}/distributions', 'deliver');
            Route::post('/assistance-distributions/{distribution}/reverse', 'reverse');
        });

        // Access to an account needs an assignment as well; see FinancialAccount.
        Route::controller(FinancialAccountController::class)->group(function () {
            Route::get('/financial-accounts', 'index')->middleware('can:financial_accounts.view');
            Route::post('/financial-accounts', 'store');
            Route::get('/financial-accounts/{account}', 'show')->middleware('can:financial_accounts.view,account');
            Route::patch('/financial-accounts/{account}', 'update');
            Route::post('/financial-accounts/{account}/deactivate', 'deactivate');
            Route::post('/financial-accounts/{account}/reactivate', 'reactivate');
            Route::get('/financial-accounts/{account}/events', 'events')->middleware('can:financial_accounts.manage,account');
            Route::get('/financial-accounts/{account}/assignments', 'assignments')->middleware('can:financial_accounts.manage,account');
            Route::post('/financial-accounts/{account}/assignments', 'assign');
            Route::post('/financial-accounts/{account}/opening-balance', 'openingBalance');
            Route::post('/financial-account-assignments/{assignment}/end', 'endAssignment');
        });

        Route::controller(FinancialCategoryController::class)->prefix('/financial-categories')->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::patch('/{category}', 'update');
        });

        Route::controller(FinancialTransactionController::class)->prefix('/financial-transactions')->group(function () {
            Route::get('/', 'index')->middleware('can:financial_transactions.view');
            Route::get('/{transaction}', 'show')->middleware('can:financial_transactions.view');
            Route::post('/', 'store');
            Route::patch('/{transaction}', 'update');
            Route::post('/{transaction}/post', 'post');
            Route::post('/{transaction}/reverse', 'reverse');
            Route::post('/{transaction}/cancel', 'cancel');
        });
        Route::controller(FinancialDocumentController::class)->group(function () {
            Route::post('/financial-transactions/{transaction}/documents', 'store')->middleware('throttle:documents');
            Route::get('/financial-transactions/{transaction}/documents', 'index')->middleware(['can:financial_transactions.view', 'can:financial_documents.view']);
            // Authorized by the service, because refusals are recorded.
            Route::get('/financial-documents/{document}/download', 'download')->whereUuid('document')->middleware('throttle:document-downloads');
            Route::get('/financial-documents/{document}/history', 'history')->whereUuid('document')->middleware(['can:financial_transactions.view', 'can:financial_documents.view']);
            Route::post('/financial-documents/{document}/sensitivity', 'sensitivity')->whereUuid('document');
            Route::get('/financial-documents/scanning', 'scanning')->middleware('can:financial_documents.manage_rules');
        });
        Route::controller(FinancialEvidenceController::class)->group(function () {
            // Decisions and rules are authorized by their services.
            Route::post('/financial-documents/{document}/accept', 'accept')->whereUuid('document');
            Route::post('/financial-documents/{document}/reject', 'reject')->whereUuid('document');
            Route::post('/financial-documents/{document}/withdraw', 'withdraw')->whereUuid('document');
            Route::get('/financial-documents/missing', 'missing')->middleware(['can:financial_transactions.view', 'can:financial_documents.view']);
            Route::get('/financial-transactions/{transaction}/evidence', 'show')->middleware('can:financial_transactions.view');
            Route::get('/financial-document-rules', 'rules');
            Route::post('/financial-document-rules', 'addRule');
        });
        // Authorized by the service.
        Route::controller(DocumentKeepingController::class)->group(function () {
            Route::post('/financial-documents/{document}/remove', 'remove')->whereUuid('document');
            Route::post('/financial-documents/{document}/restore', 'restore')->whereUuid('document');
            Route::post('/financial-documents/{document}/deletion', 'requestDeletion')->whereUuid('document');
            Route::post('/financial-documents/{document}/deletion/confirm', 'confirmDeletion')->whereUuid('document');
            Route::post('/financial-documents/{document}/deletion/decline', 'declineDeletion')->whereUuid('document');
            Route::get('/financial-documents/deletion-requests', 'deletionRequests');
            Route::get('/financial-documents/past-period', 'pastPeriod');
            Route::get('/financial-transactions/{transaction}/document-hold', 'holds');
            Route::post('/financial-transactions/{transaction}/document-hold', 'hold');
            Route::get('/financial-document-periods', 'periods');
            Route::post('/financial-document-periods', 'setPeriod');
        });
        Route::controller(FinancialSetupController::class)->prefix('/financial-setup')->group(function () {
            Route::get('/', 'show');
            Route::post('/', 'store');
        });
        Route::controller(FinancialClosingController::class)->prefix('/financial-closings')->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'close');
            Route::post('/reopen', 'reopen');
        });
        Route::post('/financial-transfers', [FinancialTransactionController::class, 'storeTransfer']);
    });
});

// Read-only, and from one moment: a report asks several questions whose answers must fit together.
Route::middleware(['tenant:snapshot', 'auth', 'auth.session'])->controller(FinancialReportController::class)->group(function () {
    Route::get('/financial-accounts/{account}/statement', 'statement');
    Route::get('/financial-reports/balances', 'balances');
    Route::get('/financial-reports/income', 'income');
    Route::get('/financial-reports/expenses', 'expenses');
    Route::get('/financial-reports/assistance-payments', 'assistancePayments');
    Route::get('/financial-reports/summary', 'summary');
});
