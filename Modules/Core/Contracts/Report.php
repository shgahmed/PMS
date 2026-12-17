<?php

namespace Modules\Core\Contracts;

use App\Models\User;

/**
 * One report of the report center. A module registers its own reports (Core must not know the Rental ones).
 *
 * Filters a report may ask for: 'building', 'period' (from / to), 'asof' (one day), or a choice:
 * ['key' => 'group', 'options' => ['category', 'building'], 'default' => 'category'].
 * The words come from lang/<locale>/reports.php: reports.<key>.title, reports.<key>.desc, reports.col.<column>.
 */
interface Report
{
    public function key(): string;

    /** financial | operational */
    public function group(): string;

    /** The permission needed to open it. */
    public function permission(): string;

    /** @return list<string|array{key: string, options: list<string>, default: string}> */
    public function filters(): array;

    /**
     * @param  array{building: ?string, from: \Illuminate\Support\Carbon, to: \Illuminate\Support\Carbon, asof: \Illuminate\Support\Carbon, choice: array<string, string>}  $filters   choice = the value of every choice filter, by its key
     * @return array{columns: list<array{key: string, label: string, type: string}>, rows: list<array<string, mixed>>, totals?: array<string, mixed>, note?: string}
     */
    public function build(User $user, array $filters): array;
}