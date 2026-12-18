<?php

use Illuminate\Support\Facades\Route;
use Modules\Rental\Http\Controllers\Portal\PortalAuthController;
use Modules\Rental\Http\Controllers\Portal\PortalController;
use Modules\Rental\Http\Controllers\Portal\PortalDocumentController;

// Tenant portal: a tenant logs in with their phone number and an SMS code (guard "tenant").
if (! config('cpms.portal.enabled', true)) {
    return;
}

Route::middleware(['web'])->prefix('portal')->name('portal.')->group(function () {
    Route::middleware('guest:tenant')->group(function () {
        Route::get('login', [PortalAuthController::class, 'create'])->name('login');
        Route::post('login/code', [PortalAuthController::class, 'sendCode'])->middleware('throttle:10,1')->name('code');
        Route::post('login/verify', [PortalAuthController::class, 'verify'])->middleware('throttle:10,1')->name('verify');
        Route::post('login/reset', [PortalAuthController::class, 'reset'])->name('reset');
    });

    Route::middleware('auth:tenant')->group(function () {
        Route::post('logout', [PortalAuthController::class, 'logout'])->name('logout');
        Route::get('/', [PortalController::class, 'home'])->name('home');
        Route::post('sms-preference', [PortalController::class, 'smsPreference'])->name('sms');
        Route::get('bills', [PortalController::class, 'bills'])->name('bills');
        Route::get('bills/{bill}', [PortalController::class, 'bill'])->name('bills.show')->whereNumber('bill');
        Route::get('bills/{bill}/pay', [PortalController::class, 'pay'])->name('bills.pay')->whereNumber('bill');
        Route::get('pay/return', [PortalController::class, 'payReturn'])->name('pay.return');
        Route::get('payments', [PortalController::class, 'payments'])->name('payments');
        Route::get('payments/{payment}', [PortalController::class, 'payment'])->name('payments.show')->whereNumber('payment');
        Route::get('complaints', [PortalController::class, 'complaints'])->name('complaints');
        Route::get('documents', [PortalDocumentController::class, 'index'])->name('documents');
        Route::post('documents', [PortalDocumentController::class, 'store'])->middleware('throttle:20,1')->name('documents.store');
        Route::get('documents/{document}/file', [PortalDocumentController::class, 'file'])->name('documents.file')->whereNumber('document');
        Route::delete('documents/{document}', [PortalDocumentController::class, 'destroy'])->name('documents.destroy')->whereNumber('document');
        Route::post('complaints', [PortalController::class, 'storeComplaint'])->name('complaints.store');
    });
});
