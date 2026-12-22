<?php

namespace App\Http\Controllers\Beneficiaries;

use App\Domain\Identity\Services\AccessControl;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** Filtering and paging shared by the family and beneficiary lists. */
trait ListsRecords
{
    /** @param  array<string, list<mixed>>  $extraRules */
    private function filters(Request $request, array $extraRules = []): array
    {
        return $request->validate([
            'code' => ['nullable', 'string', 'max:50'],
            'name' => ['nullable', 'string', 'max:255'],
            'branch_id' => ['nullable', 'uuid'],
            'status' => ['nullable', 'in:active,inactive,archived'],
            'city' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
            ...$extraRules,
        ]);
    }

    private function page(Request $request, Builder $query, array $filters, string $code, string $name): LengthAwarePaginator
    {
        foreach (['branch_id' => 'branch_id', 'status' => 'status', 'city' => 'city', 'district' => 'district', $code => 'code'] as $column => $filter) {
            $query->when($filters[$filter] ?? null, fn (Builder $q, string $value) => $q->where($column, $value));
        }

        $query->when($filters['name'] ?? null, fn (Builder $q, string $value) => $q->where($name, 'ilike', '%'.addcslashes($value, '\\%_').'%'));

        return app(AccessControl::class)->limitToBranches($query, $request->user())
            ->orderBy($code)
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();
    }
}
