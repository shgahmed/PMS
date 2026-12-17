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
        return Inertia::render('Dashboard', [
            // only when the Rental module is switched on
            'rental' => config('cpms.modules.rental') ? $rental->forUser($request->user()) : null,
        ]);
    }
}
