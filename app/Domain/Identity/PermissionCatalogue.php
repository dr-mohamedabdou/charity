<?php

namespace App\Domain\Identity;

/**
 * Every permission the platform knows. To add one, add it here and run
 * `php artisan db:seed --class=PermissionSeeder` as described in docs/iam-architecture.md.
 */
final class PermissionCatalogue
{
    /** @var array<string, string> Name by code. The part before the dot is the module. */
    public const PERMISSIONS = [
        'users.view' => 'View users',
        'users.create' => 'Create users',
        'users.update' => 'Update users',
        'users.deactivate' => 'Deactivate and reactivate users',
        'roles.view' => 'View roles',
        'roles.manage' => 'Create, change and delete roles',
        'roles.assign' => 'Assign roles to users',
        'branches.view' => 'View branches',
        'branches.manage' => 'Create and change branches',
        'branches.assign' => 'Give users access to branches',

        'families.view' => 'View families',
        'families.create' => 'Create families',
        'families.update' => 'Update families',
        'families.archive' => 'Archive and restore families',
        'families.manage_members' => 'Manage family members and heads',
        'beneficiaries.view' => 'View beneficiaries',
        'beneficiaries.create' => 'Create beneficiaries',
        'beneficiaries.update' => 'Update beneficiaries',
        'beneficiaries.archive' => 'Archive and restore beneficiaries',
        'beneficiaries.view_sensitive' => 'View and change national IDs, income and health notes',
        'beneficiary_contacts.view' => 'View beneficiary contacts',
        'beneficiary_contacts.manage' => 'Manage beneficiary contacts',

        'social_assessments.view' => 'View social assessments, without their content',
        'social_assessments.create' => 'Start social assessments',
        'social_assessments.update' => 'Update and cancel draft assessments',
        'social_assessments.complete' => 'Complete social assessments',
        'social_assessments.view_sensitive' => 'View and change the content of social assessments',
        'assessment_criteria.manage' => 'Manage assessment criteria',
        'classifications.view' => 'View the classifications of families and beneficiaries',
        'classifications.manage' => 'Manage classification definitions',
        'classifications.assign' => 'Assign and end classifications',
        'eligibility.view' => 'View eligibility history',
        'eligibility.record' => 'Record eligibility decisions',
        'assistance_types.manage' => 'Manage types of support',

        'approval_workflows.manage' => 'Manage approval workflows',
        'assistance_requests.view' => 'View assistance requests, without reasons and comments',
        'assistance_requests.view_sensitive' => 'View the reasons, notes and comments of assistance requests',
        'assistance_requests.create' => 'Start and edit assistance requests',
        'assistance_requests.submit' => 'Submit and withdraw assistance requests',
        'assistance_requests.approve' => 'Decide on assistance requests, at the steps of one\'s roles',
        'assistance_allocations.manage' => 'Allocate approved assistance, and release or close what is not needed',
        'assistance_distributions.view' => 'View deliveries and their recipients',
        'assistance_distributions.record' => 'Record deliveries',
        'assistance_distributions.reverse' => 'Reverse deliveries that were recorded wrongly',

        'financial_accounts.view' => 'View one\'s cashboxes and bank accounts, without balances',
        'financial_accounts.view_balances' => 'View the balances of one\'s accounts',
        'financial_accounts.manage' => 'Manage accounts, who may use them, and opening balances',
        'financial_accounts.oversee' => 'Reach every account in one\'s branches without being assigned to it',
        'financial_categories.manage' => 'Manage categories of income and expenses',
        'financial_transactions.view' => 'View the transactions of one\'s accounts',
        'financial_transactions.view_sensitive' => 'View names of payers and payees, and reasons for reversals',
        'financial_transactions.record_income' => 'Record income in one\'s accounts',
        'financial_transactions.record_expense' => 'Record expenses from one\'s accounts',
        'financial_transactions.post' => 'Post or cancel transactions that others recorded',
        'financial_transactions.reverse' => 'Record reversals of posted transactions',
        'financial_transfers.record' => 'Record transfers between one\'s accounts',
        'financial_periods.close' => 'Close the books through a date, and open them again',

        'financial_reports.view' => 'View totals of income, expenses and assistance payments for one\'s branches',

        'financial_documents.view' => 'View the documents of one\'s transactions, except sensitive ones',
        'financial_documents.upload' => 'Add documents to one\'s transactions',
        'financial_documents.view_sensitive' => 'View sensitive documents and the names of files',
        'financial_documents.manage_rules' => 'Manage which transactions need documents, how long they are kept, and see whether scanning works',
        'financial_documents.accept' => 'Accept, reject or withdraw documents that others uploaded, as evidence for what others recorded',

        // Being built in Milestone 6D; nothing checks this yet.
        'financial_documents.delete' => 'Request or confirm the permanent deletion of a file',

        // Reserved for later milestones; nothing checks this yet.
        'reports.view' => 'View reports',
    ];
}
