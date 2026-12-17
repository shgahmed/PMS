<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Core\Services\LedgerReportService;

/** The two statements the owner reads: profit and loss, and the balance sheet. */
class LedgerStatementController
{
    use ScopesBuildings;

    public function __construct(private readonly LedgerReportService $report) {}

    private function date(mixed $value, Carbon $default): Carbon
    {
        try {
            return $value ? Carbon::parse((string) $value)->startOfDay() : $default;
        } catch (\Throwable) {
            return $default;
        }
    }

    private function building(Request $request): ?string
    {
        $b = (string) $request->input('building_id', '');

        return $b === '' ? null : $b;
    }

    private function options(Request $request): array
    {
        return [
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'seesAll' => Building::seesAll($request->user()),
        ];
    }

    public function profitLoss(Request $request): Response
    {
        $from = $this->date($request->input('from'), today()->startOfMonth());
        $to = $this->date($request->input('to'), today());
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        $building = $this->building($request);

        return Inertia::render('Core/Ledger/ProfitLoss', [
            'statement' => $this->report->profitLoss($request->user(), $from, $to, $building),
            // the side-by-side view is the answer to "which building earns", so it is for the whole picture, not for one building
            'byBuilding' => $building === null ? $this->report->profitByBuilding($request->user(), $from, $to) : null,
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'building_id' => $building ?? ''],
        ] + $this->options($request));
    }

    public function balanceSheet(Request $request): Response
    {
        $on = $this->date($request->input('on'), today());
        $building = $this->building($request);

        return Inertia::render('Core/Ledger/BalanceSheet', [
            'sheet' => $this->report->balanceSheet($request->user(), $on, $building),
            'filters' => ['on' => $on->toDateString(), 'building_id' => $building ?? ''],
        ] + $this->options($request));
    }
}