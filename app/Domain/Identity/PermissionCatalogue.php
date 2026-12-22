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

        // Reserved for later milestones; nothing checks these yet.
        'assistance.view' => 'View assistance requests',
        'assistance.approve' => 'Approve assistance requests',
        'finance.view' => 'View finance records',
        'finance.manage' => 'Manage finance records',
        'reports.view' => 'View reports',
    ];
}
