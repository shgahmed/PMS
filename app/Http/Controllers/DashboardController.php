<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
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
}
