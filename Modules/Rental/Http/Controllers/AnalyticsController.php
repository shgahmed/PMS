<?php

namespace Modules\Rental\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Building;
use Modules\Rental\Services\AnalyticsService;

/** Trends, KPIs, forecast, vacancy loss and the building comparison (the "advanced dashboard"). */
class AnalyticsController
{
    public function index(Request $request, AnalyticsService $service): Response
    {
        $request->validate(['building_id' => ['nullable', 'integer']]);
        $buildingId = $request->filled('building_id') ? $request->integer('building_id') : null;

        return Inertia::render('Rental/Analytics/Index', [
            'data' => $service->build($request->user(), $buildingId),
            'filters' => ['building_id' => $buildingId ? (string) $buildingId : ''],
            'buildings' => Building::query()->visibleTo($request->user())->orderBy('name')->get(['core_buildings.id', 'name']),
        ]);
    }
}
