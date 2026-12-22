<?php

namespace Database\Seeders;

use App\Domain\Identity\Services\IdentityProvisioner;
use Illuminate\Database\Seeder;

/** Reference data for every environment, production included. Safe to run again. */
class PermissionSeeder extends Seeder
{
    public function run(IdentityProvisioner $provisioner): void
    {
        $provisioner->syncPermissions();
    }
}
