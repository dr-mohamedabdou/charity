<?php

namespace App\Domain\Identity\Console;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\IdentityProvisioner;
use App\Domain\Identity\Services\UserService;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Validator;

class CreateAdministrator extends Command
{
    protected $signature = 'identity:create-administrator
        {tenant : The slug of an active tenant}
        {name : The administrator\'s name}
        {email : The administrator\'s email address}';

    protected $description = 'Create an administrator with organization-wide access for a tenant (needs the owner database connection)';

    public function handle(IdentityProvisioner $provisioner): int
    {
        $tenant = Tenant::on('pgsql_owner')->firstWhere('slug', $this->argument('tenant'));

        if ($tenant === null || ! $tenant->isActive()) {
            $this->error('There is no active tenant with that slug.');

            return self::FAILURE;
        }

        // Asked for, never an argument, so that it stays out of shell history.
        $password = $this->secret('Password');
        $email = User::normalizeEmail($this->argument('email'));

        $validator = Validator::make(
            ['name' => $this->argument('name'), 'email' => $email, 'password' => $password],
            [
                'name' => ['required', 'max:255'],
                'email' => ['required', 'email', 'max:255'],
                'password' => ['required', 'string', UserService::passwordRule()],
            ],
        );

        if ($validator->fails()) {
            array_map($this->error(...), $validator->errors()->all());

            return self::FAILURE;
        }

        if ($password !== $this->secret('Repeat the password')) {
            $this->error('The passwords do not match.');

            return self::FAILURE;
        }

        try {
            $provisioner->createAdministrator($tenant, $this->argument('name'), $email, $password);
        } catch (UniqueConstraintViolationException) {
            $this->error('That email address is already used in this tenant.');

            return self::FAILURE;
        }

        $this->info('Administrator created.');

        return self::SUCCESS;
    }
}
