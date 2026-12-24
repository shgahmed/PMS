<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Rental\Services\DashboardDetailService;
use Modules\Rental\Services\DashboardService;

class DashboardController extends Controller
{
    public function __invoke(Request $request, DashboardService $rental): Response
    {
        // the page itself stays open (it is where everyone lands after login); its figures need core.dashboard.view
        $showFigures = config('cpms.modules.rental') && $request->user()->can('core.dashboard.view');

        return Inertia::render('Dashboard', [
            'rental' => $showFigures ? $rental->forUser($request->user()) : null,
        ]);
    }

    /** Rows behind one dashboard card. Loaded only when the card is clicked. */
    public function details(Request $request, DashboardDetailService $details): JsonResponse
    {
        abort_unless(config('cpms.modules.rental') && $request->user()->can('core.dashboard.view'), 403);

        $input = $request->validate([
            'metric' => ['required', Rule::in(['buildings', 'units', 'occupancy', 'billed', 'collected', 'net', 'overdue', 'due', 'trend', 'building', 'maintenance', 'notices', 'complaints'])],
            'filter' => ['nullable', 'string', 'max:30'],
            'month' => ['nullable', 'date_format:Y-m'],
            'building_id' => ['nullable', 'integer'],
        ]);

        return response()->json($details->forUser($request->user(), $input));
    }
}
