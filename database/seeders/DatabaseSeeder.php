<?php

namespace Database\Seeders;

use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantSetting;
use App\Domain\Tenancy\TenantDatabaseContext;
use Illuminate\Database\Seeder;
use RuntimeException;

/** Fictional tenants for local development. */
class DatabaseSeeder extends Seeder
{
    public function run(TenantDatabaseContext $database): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Sample tenants may only be seeded in local or testing environments.');
        }

        $this->call(PermissionSeeder::class);

        foreach (['demo-a' => 'Demo Charity A', 'demo-b' => 'Demo Charity B'] as $slug => $name) {
            $tenant = Tenant::on('pgsql_owner')->firstOrCreate(['slug' => $slug], ['name' => $name]);

            $database->run($tenant->id, function () {
                Branch::query()->firstOrCreate(['code' => 'MAIN'], ['name' => 'Main Branch']);
                TenantSetting::store('receipts.prefix', 'RC');
            });

            $this->call(DevelopmentIdentitySeeder::class, parameters: ['tenant' => $tenant]);
        }
    }
}
