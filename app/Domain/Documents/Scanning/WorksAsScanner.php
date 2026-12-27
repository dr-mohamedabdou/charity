<?php

namespace App\Domain\Documents\Scanning;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** Work on the documents of all organizations, one after the other, with the scanner's database role. */
trait WorksAsScanner
{
    /** @return list<string> */
    private function tenants(): array
    {
        return array_column($this->database()->select('select id from list_tenants_for_scanning() as id'), 'id');
    }

    private function within(string $tenant, Closure $callback): mixed
    {
        return $this->database()->transaction(function (Connection $database) use ($tenant, $callback) {
            // Compiling these short queries takes longer than running them.
            $database->select("select set_config('app.current_tenant_id', ?, true), set_config('jit', 'off', true)", [$tenant]);

            return $callback($database);
        });
    }

    private function database(): Connection
    {
        return DB::connection('pgsql_scanner');
    }
}
