<?php

namespace App\Http\Controllers\SocialAssessment;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

trait ListsSubjectRecords
{
    /**
     * Records the user can reach, filtered by subject and by the given columns.
     *
     * @param  array<string, list<mixed>>  $filters  Rules by column
     */
    private function page(Request $request, Builder $query, array $filters): LengthAwarePaginator
    {
        $filters = ['family_id' => ['uuid'], 'beneficiary_id' => ['uuid'], ...$filters];
        $given = $request->validate([
            ...array_map(fn (array $rules) => ['nullable', ...$rules], $filters),
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        foreach (array_keys($filters) as $column) {
            $query->when($given[$column] ?? null, fn (Builder $q, string $value) => $q->where($column, $value));
        }

        return $query->reachableBy($request->user())->orderByDesc('created_at')->orderBy('id')->paginate($given['per_page'] ?? 25)->withQueryString();
    }
}
