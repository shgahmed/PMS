<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ManifestController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome');
})->name('home');

Route::get('manifest.webmanifest', ManifestController::class)->name('pwa.manifest');

Route::get('dashboard', DashboardController::class)->middleware(['auth', 'verified'])->name('dashboard');
Route::get('dashboard/details', [DashboardController::class, 'details'])->middleware(['auth', 'verified'])->name('dashboard.details');

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
