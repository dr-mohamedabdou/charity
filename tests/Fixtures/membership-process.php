<?php

// Run by MembershipConcurrencyTest as a separate process, to be a real second request.
// Arguments: assign, head or move, then tenant, actor, family, and beneficiary (for move: branch) IDs. Prints "done" or "refused".

use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Beneficiaries\Services\FamilyMembershipService;
use App\Domain\Beneficiaries\Services\FamilyService;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\TenantDatabaseContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! str_ends_with((string) config('database.connections.pgsql.database'), '_test')) {
    exit('Refusing to run outside a test database.');
}

[, $operation, $tenantId, $actorId, $familyId, $targetId] = $argv;

try {
    $app->make(TenantDatabaseContext::class)->run($tenantId, function () use ($app, $operation, $actorId, $familyId, $targetId) {
        $service = $app->make(FamilyMembershipService::class);
        $actor = User::findOrFail($actorId);
        $family = Family::findOrFail($familyId);

        match ($operation) {
            'assign' => $service->assign($actor, $family, Beneficiary::findOrFail($targetId)),
            'head' => $service->changeHead($actor, $family, Beneficiary::findOrFail($targetId)),
            'move' => $app->make(FamilyService::class)->moveToBranch($actor, $family, ['branch_id' => $targetId]),
        };
    });
    echo 'done';
} catch (ValidationException) {
    echo 'refused';
}
