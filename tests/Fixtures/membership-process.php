<?php

// Run by MembershipConcurrencyTest as a separate process, to be a real second request.
// Arguments: assign or head, then tenant, actor, family and beneficiary IDs. Prints "done" or "refused".

use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Beneficiaries\Services\FamilyMembershipService;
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

[, $operation, $tenantId, $actorId, $familyId, $beneficiaryId] = $argv;

try {
    $app->make(TenantDatabaseContext::class)->run($tenantId, function () use ($app, $operation, $actorId, $familyId, $beneficiaryId) {
        $service = $app->make(FamilyMembershipService::class);
        $arguments = [User::findOrFail($actorId), Family::findOrFail($familyId), Beneficiary::findOrFail($beneficiaryId)];

        $operation === 'head' ? $service->changeHead(...$arguments) : $service->assign(...$arguments);
    });
    echo 'done';
} catch (ValidationException) {
    echo 'refused';
}
