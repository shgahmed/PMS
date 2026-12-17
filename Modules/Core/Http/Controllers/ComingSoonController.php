<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Generic placeholder for menu items whose real screens are built in a later phase.
 * Route defaults supply: module, page, phase.
 */
class ComingSoonController
{
    public function __invoke(Request $request): Response
    {
        return Inertia::render('ComingSoon', [
            'module' => $request->route('module'),
            'page' => $request->route('page'),
            'phase' => (int) $request->route('phase'),
        ]);
    }
}
