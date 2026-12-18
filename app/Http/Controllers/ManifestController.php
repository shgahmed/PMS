<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/** The "install this app" file. Built here so the links follow APP_URL (also when the app lives in a sub-folder). */
class ManifestController
{
    public function __invoke(): JsonResponse
    {
        $icon = fn (string $file, string $size, string $purpose = 'any maskable') => [
            'src' => asset("icons/$file"), 'sizes' => $size, 'type' => 'image/png', 'purpose' => $purpose,
        ];

        $manifest = [
            'id' => url('/'),
            'name' => 'PMS - Elegant Properties',
            'short_name' => 'PMS',
            'description' => 'Elegant Properties — project & property management: rent, expenses, daily checklist, staff and more.',
            'lang' => app()->getLocale(),
            'start_url' => url('/dashboard'),
            'scope' => url('/'),
            'display' => 'standalone',
            'orientation' => 'portrait-primary',
            'background_color' => '#14060c',
            'theme_color' => '#9b1c2e',
            'icons' => [$icon('icon-192.png', '192x192'), $icon('icon-512.png', '512x512')],
            'shortcuts' => [
                ['name' => 'My attendance', 'url' => url('/my-attendance'), 'icons' => [$icon('icon-192.png', '192x192', 'any')]],
                ['name' => 'Daily checklist', 'url' => url('/rental/checklist'), 'icons' => [$icon('icon-192.png', '192x192', 'any')]],
                ['name' => 'Alerts', 'url' => url('/alerts'), 'icons' => [$icon('icon-192.png', '192x192', 'any')]],
            ],
        ];

        return response()->json($manifest, 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
