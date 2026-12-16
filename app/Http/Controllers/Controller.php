<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;

abstract class Controller
{
    /** Paginate a query using ?per_page= (1-200, default 15). */
    protected function paginate(Builder $query, Request $request): LengthAwarePaginator
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 200);

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * Apply a case-insensitive ?search= term across columns.
     * Use "relation.column" to search a related model's column.
     *
     * @param  array<string>  $columns
     */
    protected function applySearch(Builder $query, Request $request, array $columns): Builder
    {
        $term = trim((string) $request->query('search', ''));
        if ($term === '') {
            return $query;
        }

        return $query->where(function (Builder $where) use ($columns, $term) {
            foreach ($columns as $column) {
                if (str_contains($column, '.')) {
                    [$relation, $field] = explode('.', $column, 2);
                    $where->orWhereHas($relation, fn (Builder $r) => $r->whereLike($field, "%{$term}%"));
                } else {
                    $where->orWhereLike($column, "%{$term}%");
                }
            }
        });
    }

    /** Abort with 403 unless the current user may view the student. */
    protected function authorizeStudent(Request $request, int $studentId): void
    {
        abort_unless($request->user()->canAccessStudent($studentId), 403, 'You cannot access this student.');
    }
}
