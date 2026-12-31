<?php

use Illuminate\Support\Facades\Route;
use Modules\Rental\Http\Controllers\AssetController;
use Modules\Rental\Http\Controllers\BillController;
use Modules\Rental\Http\Controllers\ImportController;
use Modules\Rental\Http\Controllers\BuildingController;
use Modules\Rental\Http\Controllers\ChecklistController;
use Modules\Rental\Http\Controllers\ComplaintController;
use Modules\Rental\Http\Controllers\DueController;
use Modules\Rental\Http\Controllers\AnalyticsController;
use Modules\Rental\Http\Controllers\FinanceReportController;
use Modules\Rental\Http\Controllers\MessageController;
use Modules\Rental\Http\Controllers\NoticeController;
use Modules\Rental\Http\Controllers\MeterController;
use Modules\Rental\Http\Controllers\MeterReadingController;
use Modules\Rental\Http\Controllers\OtherIncomeController;
use Modules\Rental\Http\Controllers\UtilityRateController;
use Modules\Rental\Http\Controllers\PaymentController;
use Modules\Rental\Http\Controllers\TaskTemplateController;
use Modules\Rental\Http\Controllers\LeaseController;
use Modules\Rental\Http\Controllers\TenantController;
use Modules\Rental\Http\Controllers\TenantDocumentController;
use Modules\Rental\Http\Controllers\UnitController;

Route::middleware(['web', 'auth', 'verified'])->prefix('rental')->name('rental.')->group(function () {
    // ---- Rental screens --------------------------------------------------
    // "manage" routes are registered first so /create is not captured by /{id}.
    Route::get('buildings/create', [BuildingController::class, 'create'])->name('buildings.create');
    Route::post('buildings', [BuildingController::class, 'store'])->name('buildings.store');
    Route::resource('buildings', BuildingController::class)
        ->only(['edit', 'update', 'destroy'])
        ->middleware('can:rental.buildings.manage');
    Route::post('buildings/{building}/floors', [BuildingController::class, 'storeFloor'])
        ->middleware('can:rental.buildings.manage')->name('buildings.floors.store');
    Route::delete('buildings/{building}/floors/{floor}', [BuildingController::class, 'destroyFloor'])
        ->middleware('can:rental.buildings.manage')->name('buildings.floors.destroy');
    Route::resource('buildings', BuildingController::class)
        ->only(['index', 'show'])
        ->middleware('can:rental.buildings.view');

    // Import units / tenants from a CSV file (permission of the type is checked in the controller)
    Route::prefix('import/{type}')->name('import.')->whereIn('type', ['units', 'tenants', 'buildings'])->group(function () {
        Route::get('/', [ImportController::class, 'show'])->name('show');
        Route::get('template', [ImportController::class, 'template'])->name('template');
        Route::get('export', [ImportController::class, 'export'])->name('export');
        Route::post('preview', [ImportController::class, 'preview'])->name('preview');
        Route::post('commit', [ImportController::class, 'commit'])->name('commit');
    });

    Route::resource('units', UnitController::class)
        ->only(['create', 'store', 'edit', 'update', 'destroy'])
        ->middleware('can:rental.units.manage');
    Route::resource('units', UnitController::class)
        ->only(['index', 'show']);

    Route::resource('tenants', TenantController::class)
        ->only(['create', 'store', 'edit', 'update', 'destroy'])
        ->middleware('can:rental.tenants.manage');
    Route::resource('tenants', TenantController::class)
        ->only(['index', 'show'])
        ->middleware('can:rental.tenants.view');

    // A tenant's papers (NID copy, photo, agreement ...)
    Route::middleware('can:rental.tenants.view')->group(function () {
        Route::get('tenants/{tenant}/documents', [TenantDocumentController::class, 'index'])->name('tenants.documents.index');
        Route::get('tenants/{tenant}/documents/download', [TenantDocumentController::class, 'download'])->name('tenants.documents.download');
        Route::get('tenants/{tenant}/documents/{document}/file', [TenantDocumentController::class, 'file'])->name('tenants.documents.file');
    });
    Route::middleware('can:rental.tenants.manage')->group(function () {
        Route::post('tenants/{tenant}/documents', [TenantDocumentController::class, 'store'])->name('tenants.documents.store');
        Route::post('tenants/{tenant}/documents/{document}/verify', [TenantDocumentController::class, 'verify'])->name('tenants.documents.verify');
        Route::post('tenants/{tenant}/documents/{document}/reject', [TenantDocumentController::class, 'reject'])->name('tenants.documents.reject');
        Route::delete('tenants/{tenant}/documents/{document}', [TenantDocumentController::class, 'destroy'])->name('tenants.documents.destroy');
    });

    // Leases (Sprint 1.3)
    Route::get('leases/renewals', [LeaseController::class, 'renewals'])->middleware('can:rental.leases.view')->name('leases.renewals');
    Route::middleware('can:rental.leases.manage')->group(function () {
        Route::post('leases/{lease}/notice', [LeaseController::class, 'notice'])->name('leases.notice');
        Route::delete('leases/{lease}/notice', [LeaseController::class, 'cancelNotice'])->name('leases.notice.cancel');
        Route::post('leases/{lease}/rent', [LeaseController::class, 'changeRent'])->name('leases.rent');
        Route::put('leases/{lease}/terms', [LeaseController::class, 'updateTerms'])->name('leases.terms');
        Route::get('leases/{lease}/move-out', [LeaseController::class, 'moveOut'])->name('leases.move-out');
        Route::post('leases/{lease}/settle', [LeaseController::class, 'settle'])->name('leases.settle');
        Route::resource('leases', LeaseController::class)->only(['create', 'store', 'update', 'destroy']);
        Route::post('leases/{lease}/activate', [LeaseController::class, 'activate'])->name('leases.activate');
        Route::post('leases/{lease}/terminate', [LeaseController::class, 'terminate'])->name('leases.terminate');
        Route::post('leases/{lease}/deposits', [LeaseController::class, 'storeDeposit'])->name('leases.deposits.store');
    });
    Route::resource('leases', LeaseController::class)->only(['index', 'show'])->middleware('can:rental.leases.view');

    Route::middleware('can:rental.leases.manage')->group(function () {
        Route::post('leases/{lease}/charges', [LeaseController::class, 'storeCharge'])->name('leases.charges.store');
        Route::delete('leases/{lease}/charges/{charge}', [LeaseController::class, 'destroyCharge'])->name('leases.charges.destroy');
    });

    // Billing (Sprint 1.2b)
    Route::middleware('can:rental.bills.generate')->group(function () {
        Route::get('bills/generate', [BillController::class, 'create'])->name('bills.create');
        Route::post('bills/generate', [BillController::class, 'store'])->name('bills.store');
        Route::post('bills/generate-monthly', [BillController::class, 'generateMonthly'])->name('bills.generate-monthly');
        Route::post('bills/issue-all', [BillController::class, 'issueAll'])->name('bills.issue-all');
        Route::post('bills/convert', [BillController::class, 'convert'])->name('bills.convert');
        Route::put('bills/{bill}', [BillController::class, 'update'])->name('bills.update');
        Route::post('bills/{bill}/issue', [BillController::class, 'issue'])->name('bills.issue');
        Route::post('bills/{bill}/cancel', [BillController::class, 'cancel'])->name('bills.cancel');
        Route::post('bills/{bill}/pay-request', [BillController::class, 'requestPay'])->name('bills.pay-request');
        Route::delete('bills/{bill}', [BillController::class, 'destroy'])->name('bills.destroy');
    });
    Route::middleware('can:rental.bills.view')->group(function () {
        Route::get('bills', [BillController::class, 'index'])->name('bills.index');
    });
    Route::middleware('can:rental.invoices.view')->group(function () {
        Route::get('invoices', [BillController::class, 'invoices'])->name('invoices.index');
        Route::get('invoices/pdf', [BillController::class, 'invoicesPdf'])->name('invoices.pdf');
    });
    Route::get('bills/{bill}/pdf', [BillController::class, 'pdf'])->name('bills.pdf');
    Route::get('bills/{bill}', [BillController::class, 'show'])->name('bills.show');
    Route::middleware('can:rental.bills.pay')->group(function () {
        Route::post('bills/{bill}/pay', [\Modules\Rental\Http\Controllers\CustomerPayController::class, 'pay'])->name('bills.pay');
        Route::get('bills/{bill}/pay/return', [\Modules\Rental\Http\Controllers\CustomerPayController::class, 'payReturn'])->name('bills.pay.return');
    });

    // Payments & dues (Sprint 1.3)
    Route::middleware('can:rental.payments.receive')->group(function () {
        Route::get('payments/create', [PaymentController::class, 'create'])->name('payments.create');
        Route::post('payments', [PaymentController::class, 'store'])->name('payments.store');
    });
    // A customer pays their own bills (the controller checks it is a customer login).
    Route::middleware('can:rental.payments.make_payment')->group(function () {
        Route::get('payments/make', [\Modules\Rental\Http\Controllers\CustomerPayController::class, 'create'])->name('payments.make');
        Route::post('payments/make', [\Modules\Rental\Http\Controllers\CustomerPayController::class, 'store'])->middleware('throttle:10,1')->name('payments.make.store');
    });
    Route::middleware('can:rental.payments.receive')->group(function () {
        Route::post('payments/{payment}/approve', [PaymentController::class, 'approve'])->name('payments.approve');
        Route::post('payments/{payment}/reject', [PaymentController::class, 'reject'])->name('payments.reject');
    });
    Route::post('payments/{payment}/reverse', [PaymentController::class, 'reverse'])
        ->middleware('can:rental.payments.reverse')->name('payments.reverse');
    Route::middleware('can:rental.payments.view')->group(function () {
        Route::get('payments', [PaymentController::class, 'index'])->name('payments.index');
        Route::get('payments/{payment}', [PaymentController::class, 'show'])->name('payments.show');
    });
    Route::middleware('can:rental.due.view')->group(function () {
        Route::get('due', [DueController::class, 'index'])->name('due.index');
        Route::get('tenants/{tenant}/ledger', [DueController::class, 'ledger'])->name('tenants.ledger');
    });

    // Other income & finance report (Sprint 1.4)
    Route::post('income', [OtherIncomeController::class, 'store'])->middleware('can:rental.income.manage')->name('income.store');
    Route::delete('income/{income}', [OtherIncomeController::class, 'destroy'])->middleware('can:rental.income.manage')->name('income.destroy');
    Route::get('income', [OtherIncomeController::class, 'index'])->middleware('can:rental.income.view')->name('income.index');
    Route::get('reports', [FinanceReportController::class, 'incomeExpense'])->middleware('can:rental.reports.view')->name('reports.index');
    Route::get('analytics', [AnalyticsController::class, 'index'])->middleware('can:rental.reports.view')->name('analytics.index');

    // Daily checklist (Sprint 1.5)
    Route::prefix('checklist')->name('checklist.')->group(function () {
        Route::middleware('can:rental.checklist.templates')->prefix('templates')->name('templates.')->group(function () {
            Route::get('/', [TaskTemplateController::class, 'index'])->name('index');
            Route::get('create', [TaskTemplateController::class, 'create'])->name('create');
            Route::post('/', [TaskTemplateController::class, 'store'])->name('store');
            Route::get('{template}/edit', [TaskTemplateController::class, 'edit'])->name('edit');
            Route::put('{template}', [TaskTemplateController::class, 'update'])->name('update');
            Route::delete('{template}', [TaskTemplateController::class, 'destroy'])->name('destroy');
        });
        Route::middleware('can:rental.checklist.review')->group(function () {
            Route::get('board', [ChecklistController::class, 'board'])->name('board');
            Route::post('tasks/{task}/verify', [ChecklistController::class, 'verify'])->name('verify');
            Route::post('tasks/{task}/send-back', [ChecklistController::class, 'sendBack'])->name('send-back');
        });
        Route::middleware('can:rental.checklist.fill')->group(function () {
            Route::post('tasks/{task}/complete', [ChecklistController::class, 'complete'])->name('complete');
            Route::post('tasks/{task}/skip', [ChecklistController::class, 'skip'])->name('skip');
            Route::post('save', [ChecklistController::class, 'save'])->name('save');
            Route::post('update', [ChecklistController::class, 'update'])->name('update');
        });
        Route::middleware('can:rental.checklist.view')->group(function () {
            Route::get('/', [ChecklistController::class, 'index'])->name('index');
            Route::get('tasks/{task}/photo', [ChecklistController::class, 'photo'])->name('photo');
        });
    });

    // Equipment register and planned maintenance (Sprint 2.5)
    Route::get('assets/export', [\Modules\Rental\Http\Controllers\AssetImportController::class, 'export'])->name('assets.export');
    Route::middleware('can:rental.assets.view')->group(function () {
        Route::get('assets/register', [AssetController::class, 'register'])->name('assets.register');
        Route::get('assets/register/pdf', [AssetController::class, 'registerPdf'])->name('assets.register.pdf');
    });
    Route::prefix('assets/import')->name('assets.import.')->group(function () {
        Route::get('/', [\Modules\Rental\Http\Controllers\AssetImportController::class, 'show'])->name('show');
        Route::get('template', [\Modules\Rental\Http\Controllers\AssetImportController::class, 'template'])->name('template');
        Route::post('preview', [\Modules\Rental\Http\Controllers\AssetImportController::class, 'preview'])->name('preview');
        Route::post('commit', [\Modules\Rental\Http\Controllers\AssetImportController::class, 'commit'])->name('commit');
    });
    Route::prefix('assets')->name('assets.')->group(function () {
        Route::middleware('can:rental.assets.manage')->group(function () {
            Route::get('create', [AssetController::class, 'create'])->name('create');
            Route::post('departments', [AssetController::class, 'storeDepartment'])->name('departments.store');
            Route::post('types', [AssetController::class, 'storeType'])->name('types.store');
            Route::post('vendors', [AssetController::class, 'storeVendor'])->name('vendors.store');
            Route::post('/', [AssetController::class, 'store'])->name('store');
            Route::get('{asset}/edit', [AssetController::class, 'edit'])->name('edit')->whereNumber('asset');
            Route::put('{asset}', [AssetController::class, 'update'])->name('update')->whereNumber('asset');
            Route::delete('{asset}', [AssetController::class, 'destroy'])->name('destroy')->whereNumber('asset');
            Route::post('{asset}/schedules', [AssetController::class, 'storeSchedule'])->name('schedules.store')->whereNumber('asset');
            Route::put('{asset}/schedules/{schedule}', [AssetController::class, 'updateSchedule'])->name('schedules.update')->whereNumber('asset');
            Route::delete('{asset}/schedules/{schedule}', [AssetController::class, 'destroySchedule'])->name('schedules.destroy')->whereNumber('asset');
        });
        Route::post('{asset}/perform', [AssetController::class, 'perform'])->middleware('can:rental.maintenance.log')->name('perform')->whereNumber('asset');
        Route::middleware('can:rental.assets.view')->group(function () {
            Route::get('/', [AssetController::class, 'index'])->name('index');
            Route::get('{asset}', [AssetController::class, 'show'])->name('show')->whereNumber('asset');
            Route::get('logs/{log}/photo', [AssetController::class, 'photo'])->name('logs.photo')->whereNumber('log');
        });
    });
    Route::get('maintenance', [AssetController::class, 'board'])->middleware('can:rental.assets.view')->name('maintenance.index');

    // Complaints / maintenance tickets (Sprint 2.1)
    Route::prefix('complaints')->name('complaints.')->group(function () {
        Route::middleware('can:rental.complaints.create')->group(function () {
            Route::get('create', [ComplaintController::class, 'create'])->name('create');
            Route::post('/', [ComplaintController::class, 'store'])->name('store');
        });
        Route::middleware('can:rental.complaints.view')->group(function () {
            Route::get('/', [ComplaintController::class, 'index'])->name('index');
            Route::get('{complaint}', [ComplaintController::class, 'show'])->name('show')->whereNumber('complaint');
            Route::get('{complaint}/photo/{kind}', [ComplaintController::class, 'photo'])->name('photo')->whereNumber('complaint')->whereIn('kind', ['before', 'after']);
            Route::post('{complaint}/start', [ComplaintController::class, 'start'])->name('start');
            Route::post('{complaint}/resolve', [ComplaintController::class, 'resolve'])->name('resolve');
            Route::post('{complaint}/comment', [ComplaintController::class, 'comment'])->name('comment');
            Route::post('{complaint}/close', [ComplaintController::class, 'close'])->name('close');
        });
        Route::middleware('can:rental.complaints.manage')->group(function () {
            Route::post('{complaint}/assign', [ComplaintController::class, 'assign'])->name('assign');
            Route::post('{complaint}/cancel', [ComplaintController::class, 'cancel'])->name('cancel');
        });
    });

    // Meters, readings, tariffs (Sprint 2.2)
    Route::prefix('meters')->name('meters.')->group(function () {
        Route::middleware('can:rental.meters.manage')->group(function () {
            Route::prefix('setup')->name('setup.')->group(function () {
                Route::get('/', [MeterController::class, 'index'])->name('index');
                Route::get('create', [MeterController::class, 'create'])->name('create');
                Route::post('/', [MeterController::class, 'store'])->name('store');
                Route::get('{meter}/edit', [MeterController::class, 'edit'])->name('edit')->whereNumber('meter');
                Route::put('{meter}', [MeterController::class, 'update'])->name('update')->whereNumber('meter');
                Route::delete('{meter}', [MeterController::class, 'destroy'])->name('destroy')->whereNumber('meter');
            });
            Route::get('rates', [UtilityRateController::class, 'index'])->name('rates.index');
            Route::post('rates', [UtilityRateController::class, 'store'])->name('rates.store');
            Route::put('rates/{rate}', [UtilityRateController::class, 'update'])->name('rates.update')->whereNumber('rate');
            Route::delete('rates/{rate}', [UtilityRateController::class, 'destroy'])->name('rates.destroy')->whereNumber('rate');
            Route::get('reconcile', [MeterReadingController::class, 'reconcile'])->name('reconcile');
        });
        Route::middleware('can:rental.meters.entry')->group(function () {
            Route::get('/', [MeterReadingController::class, 'index'])->name('index');
            Route::post('readings', [MeterReadingController::class, 'store'])->name('readings.store');
            Route::get('readings/{reading}/photo', [MeterReadingController::class, 'photo'])->name('readings.photo')->whereNumber('reading');
        });
    });

    // Text messages to tenants and the notice board (Release 1.3)
    Route::prefix('messages')->name('messages.')->group(function () {
        Route::middleware('can:rental.messages.send')->group(function () {
            Route::get('compose', [MessageController::class, 'compose'])->name('compose');
            Route::post('/', [MessageController::class, 'send'])->name('send');
            Route::post('{message}/retry', [MessageController::class, 'retry'])->name('retry')->whereNumber('message');
        });
        Route::get('/', [MessageController::class, 'index'])->middleware('can:rental.messages.view')->name('index');
    });
    Route::prefix('notices')->name('notices.')->group(function () {
        Route::middleware('can:rental.notices.manage')->group(function () {
            Route::get('create', [NoticeController::class, 'create'])->name('create');
            Route::post('/', [NoticeController::class, 'store'])->name('store');
            Route::get('{notice}/edit', [NoticeController::class, 'edit'])->name('edit')->whereNumber('notice');
            Route::put('{notice}', [NoticeController::class, 'update'])->name('update')->whereNumber('notice');
            Route::delete('{notice}', [NoticeController::class, 'destroy'])->name('destroy')->whereNumber('notice');
        });
        Route::get('/', [NoticeController::class, 'index'])->middleware('can:rental.notices.view')->name('index');
    });

    // Draft bill: pick up meter readings entered after the draft was created
    Route::post('bills/{bill}/utilities', [BillController::class, 'refreshUtilities'])
        ->middleware('can:rental.bills.generate')->name('bills.utilities');
});
