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

        // Reserved for later milestones; nothing checks these yet.
        'beneficiaries.view' => 'View beneficiaries',
        'beneficiaries.create' => 'Create beneficiaries',
        'assistance.view' => 'View assistance requests',
        'assistance.approve' => 'Approve assistance requests',
        'finance.view' => 'View finance records',
        'finance.manage' => 'Manage finance records',
        'reports.view' => 'View reports',
    ];
}
