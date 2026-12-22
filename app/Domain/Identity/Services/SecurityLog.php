<?php

namespace App\Domain\Identity\Services;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Records security-sensitive changes by ID only: never names, emails or passwords.
 * A stand-in for the audit_logs table of Milestone 7.
 */
class SecurityLog
{
    public function __construct(private readonly TenantContext $context) {}

    /** Written once the change is committed, so that rolled-back changes are not reported. */
    public function changed(string $event, array $details): void
    {
        $details = $this->withTenant($details);

        DB::afterCommit(fn () => Log::channel('security')->info($event, $details));
    }

    /** Written immediately, because a failed request is rolled back. */
    public function failed(string $event, array $details = []): void
    {
        Log::channel('security')->warning($event, $this->withTenant($details));
    }

    private function withTenant(array $details): array
    {
        return ['tenant_id' => $this->context->id(), ...$details];
    }
}
