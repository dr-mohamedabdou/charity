<?php

namespace App\Domain\Tenancy;

use App\Domain\Tenancy\Exceptions\TenantContextViolation;
use App\Domain\Tenancy\Exceptions\TenantInactive;
use App\Domain\Tenancy\Exceptions\TenantNotResolved;
use App\Domain\Tenancy\Models\Tenant;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * Runs work for one tenant inside a single transaction that carries the
 * PostgreSQL setting read by the row-level security policies.
 */
class TenantDatabaseContext
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $context,
    ) {}

    /**
     * @template TResult
     *
     * @param  Closure(Tenant): TResult  $callback
     * @param  (Closure(TResult): bool)|null  $shouldRollBack  Discards the writes although the callback returned normally.
     * @param  bool  $isSnapshot  Every query sees the same moment, and nothing can be written.
     * @return TResult
     */
    public function run(string $tenantId, Closure $callback, ?Closure $shouldRollBack = null, bool $isSnapshot = false): mixed
    {
        $connection = $this->database->connection();

        if ($this->context->hasTenant() || $connection->transactionLevel() > 0) {
            if ($isSnapshot) {
                throw new TenantContextViolation('A snapshot cannot begin inside another context or transaction.');
            }

            return $this->runNested($connection, $tenantId, $callback);
        }

        $connection->beginTransaction();

        try {
            // PostgreSQL accepts this only before the first query.
            if ($isSnapshot) {
                $connection->statement('set transaction isolation level repeatable read, read only');
            }

            // The third argument makes the setting local to this transaction.
            $connection->select("select set_config('app.current_tenant_id', ?, true)", [$tenantId]);

            $tenant = Tenant::on($connection->getName())->find($tenantId) ?? throw new TenantNotResolved;

            if (! $tenant->isActive()) {
                throw new TenantInactive;
            }

            $this->context->set($tenant);

            $result = $callback($tenant);

            // commit() on an unbalanced transaction would leave this one, and its tenant, open.
            if ($connection->transactionLevel() !== 1) {
                throw new TenantContextViolation('The tenant transaction was closed early or a nested one was left open.');
            }

            // Cleared first, because after-commit callbacks run outside the transaction.
            $this->context->clear();

            if ($shouldRollBack !== null && $shouldRollBack($result)) {
                $connection->rollBack();
            } else {
                $connection->commit();
            }

            return $result;
        } catch (Throwable $e) {
            $connection->rollBack(0);

            throw $e;
        } finally {
            $this->context->clear();
        }
    }

    private function runNested(ConnectionInterface $connection, string $tenantId, Closure $callback): mixed
    {
        // Switching tenant here, or adopting a transaction opened elsewhere, would
        // let one tenant's setting apply to another's queries.
        if ($this->context->id() !== $tenantId || $connection->transactionLevel() === 0) {
            throw new TenantContextViolation('Cannot start a tenant context inside another context or transaction.');
        }

        return $connection->transaction(fn () => $callback($this->context->current()));
    }
}
