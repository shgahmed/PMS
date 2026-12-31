<?php

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Controllers\AdvanceController;
use Modules\Core\Http\Controllers\AlertController;
use Modules\Core\Http\Controllers\ApprovalController;
use Modules\Core\Http\Controllers\AuditController;
use Modules\Core\Http\Controllers\BankReconciliationController;
use Modules\Core\Http\Controllers\CashBookController;
use Modules\Core\Http\Controllers\ChequeController;
use Modules\Core\Http\Controllers\PurchaseOrderController;
use Modules\Core\Http\Controllers\RecurringExpenseController;
use Modules\Core\Http\Controllers\AttendanceController;
use Modules\Core\Http\Controllers\ExpenseCategoryController;
use Modules\Core\Http\Controllers\ExpenseController;
use Modules\Core\Http\Controllers\ItemController;
use Modules\Core\Http\Controllers\JournalEntryController;
use Modules\Core\Http\Controllers\BudgetController;
use Modules\Core\Http\Controllers\InvestorController;
use Modules\Core\Http\Controllers\DocumentsController;
use Modules\Core\Http\Controllers\PropertyController;
use Modules\Core\Http\Controllers\VaultController;
use Modules\Core\Http\Controllers\InvestorPortalController;
use Modules\Core\Http\Controllers\LedgerAccountController;
use Modules\Core\Http\Controllers\ReportCenterController;
use Modules\Core\Http\Controllers\OpeningBalanceController;
use Modules\Core\Http\Controllers\LedgerController;
use Modules\Core\Http\Controllers\LedgerPeriodController;
use Modules\Core\Http\Controllers\LedgerStatementController;
use Modules\Core\Http\Controllers\LocaleController;
use Modules\Core\Http\Controllers\MasterDataController;
use Modules\Core\Http\Controllers\OrganizationController;
use Modules\Core\Http\Controllers\MyAttendanceController;
use Modules\Core\Http\Controllers\PayrollController;
use Modules\Core\Http\Controllers\PettyCashController;
use Modules\Core\Http\Controllers\RoleController;
use Modules\Core\Http\Controllers\StaffController;
use Modules\Core\Http\Controllers\StaffImportController;
use Modules\Core\Http\Controllers\StockController;
use Modules\Core\Http\Controllers\StockCountController;
use Modules\Core\Http\Controllers\StockDocController;
use Modules\Core\Http\Controllers\StoreController;
use Modules\Core\Http\Controllers\UserController;
use Modules\Core\Http\Controllers\VendorBillController;
use Modules\Core\Http\Controllers\VendorContractController;
use Modules\Core\Http\Controllers\VendorLedgerController;
use Modules\Core\Http\Controllers\VendorController;

Route::middleware('web')->group(function () {
    // Language switch (works for guests too).
    Route::post('locale', [LocaleController::class, 'update'])->name('locale.update');

    Route::middleware(['auth', 'verified'])->group(function () {
        Route::post('attachments/{owner}/{id}', [\Modules\Core\Http\Controllers\AttachedDocumentController::class, 'store'])
            ->whereIn('owner', ['property', 'building', 'unit', 'tenant'])->whereNumber('id')->name('attachments.store');
        Route::get('attachments/{owner}/{id}/download', [\Modules\Core\Http\Controllers\AttachedDocumentController::class, 'download'])
            ->whereIn('owner', ['property', 'building', 'unit'])->whereNumber('id')->name('attachments.download');
        Route::get('attachments/{owner}/{id}/{document}', [\Modules\Core\Http\Controllers\AttachedDocumentController::class, 'file'])
            ->whereIn('owner', ['property', 'building', 'unit', 'tenant'])->whereNumber(['id', 'document'])->name('attachments.file');

        // My alerts
        Route::get('alerts', [AlertController::class, 'index'])->name('core.alerts.index');
        Route::get('alerts/{id}/open', [AlertController::class, 'open'])->name('core.alerts.open');
        Route::post('alerts/read-all', [AlertController::class, 'readAll'])->name('core.alerts.read-all');

        // A staff member marks their own attendance from the phone
        Route::middleware('can:core.attendance.self')->group(function () {
            Route::get('my-attendance', [MyAttendanceController::class, 'show'])->name('core.my-attendance');
            Route::post('my-attendance/check-in', [MyAttendanceController::class, 'checkIn'])->name('core.my-attendance.in');
            Route::post('my-attendance/check-out', [MyAttendanceController::class, 'checkOut'])->name('core.my-attendance.out');
        });

        // Selfie of a check-in: the manager of that building or the person themselves (checked in the controller)
        Route::get('staff/attendance/{attendance}/photo/{kind}', [AttendanceController::class, 'photo'])->name('core.staff.attendance.photo')->whereNumber('attendance')->whereIn('kind', ['in', 'out']);

        Route::get('audit', [AuditController::class, 'index'])->middleware('can:core.audit.view')->name('core.audit.index');

        // ---- Administration (real screens) -------------------------------
        Route::prefix('admin')->name('admin.')->group(function () {
            Route::get('users', [UserController::class, 'index'])->middleware('can:core.users.manage')->name('users.index');
            Route::post('users', [UserController::class, 'store'])->middleware('can:core.users.manage')->name('users.store');
            Route::put('users/{user}/buildings', [UserController::class, 'updateBuildings'])->middleware('can:core.users.manage')->name('users.buildings');
            Route::put('users/{user}', [UserController::class, 'update'])->middleware('can:core.users.manage')->name('users.update');
            Route::put('users/{user}/details', [UserController::class, 'updateDetails'])->middleware('can:core.users.manage')->name('users.details');
            Route::put('users/{user}/password', [UserController::class, 'updatePassword'])->middleware('can:core.users.manage')->name('users.password');
            Route::put('users/{user}/category', [UserController::class, 'updateCategory'])->middleware('can:core.users.manage')->name('users.category');
            Route::delete('users/{user}', [UserController::class, 'destroy'])->middleware('can:core.users.manage')->name('users.destroy');
            Route::get('users/{user}/permissions', [UserController::class, 'permissions'])->middleware('can:core.users.manage')->name('users.permissions');
            Route::put('users/{user}/permissions', [UserController::class, 'updatePermissions'])->middleware('can:core.users.manage')->name('users.permissions.update');
            // Any logged-in staff may load avatars (menu bar + lists).
            Route::get('users/{user}/avatar', [UserController::class, 'avatar'])->name('users.avatar')->whereNumber('user');

            // Role-wise permissions
            Route::middleware('can:core.roles.manage')->prefix('roles')->name('roles.')->group(function () {
                Route::get('/', [RoleController::class, 'index'])->name('index');
                Route::post('/', [RoleController::class, 'store'])->name('store');
                Route::put('{role}', [RoleController::class, 'update'])->name('update');
                Route::post('{role}/reset', [RoleController::class, 'reset'])->name('reset');
                Route::delete('{role}', [RoleController::class, 'destroy'])->name('destroy');
            });

            // Organization profile + Approval Matrix (searchable operations, e-signatures).
            Route::prefix('organization')->name('organization.')->group(function () {
                Route::middleware('can:core.settings.manage')->group(function () {
                    Route::get('/', [OrganizationController::class, 'index'])->name('index');
                    Route::put('/', [OrganizationController::class, 'update'])->name('update');
                });
                Route::get('signatures/{user}', [OrganizationController::class, 'signature'])->name('signature')->whereNumber('user');
            });

            // Master data: dropdown lists used across forms (property / document category, income source, …).
            Route::middleware('can:core.settings.manage')->prefix('master-data')->name('master-data.')->group(function () {
                Route::get('/', [MasterDataController::class, 'index'])->name('index');
                Route::post('/', [MasterDataController::class, 'store'])->name('store');
                Route::put('{item}', [MasterDataController::class, 'update'])->name('update')->whereNumber('item');
                Route::delete('{item}', [MasterDataController::class, 'destroy'])->name('destroy')->whereNumber('item');
                Route::post('expenses', [MasterDataController::class, 'storeExpense'])->name('expenses.store');
                Route::put('expenses/{category}', [MasterDataController::class, 'updateExpense'])->name('expenses.update')->whereNumber('category');
                Route::post('charges', [MasterDataController::class, 'storeCharge'])->name('charges.store');
                Route::put('charges/{chargeType}', [MasterDataController::class, 'updateCharge'])->name('charges.update')->whereNumber('chargeType');
            });
        });

        // ---- Expenses, vendors, petty cash --------------------------------
        Route::prefix('expenses')->name('core.expenses.')->group(function () {
            Route::middleware('can:core.expenses.create')->group(function () {
                Route::get('create', [ExpenseController::class, 'create'])->name('create');
                Route::post('/', [ExpenseController::class, 'store'])->name('store');
                Route::get('{expense}/edit', [ExpenseController::class, 'edit'])->name('edit');
                Route::put('{expense}', [ExpenseController::class, 'update'])->name('update');
            });

            Route::middleware('can:core.expenses.approve')->group(function () {
                Route::get('categories', [ExpenseCategoryController::class, 'index'])->name('categories.index');
                Route::post('categories', [ExpenseCategoryController::class, 'store'])->name('categories.store');
                Route::put('categories/{category}', [ExpenseCategoryController::class, 'update'])->name('categories.update');
                Route::post('{expense}/approve', [ExpenseController::class, 'approve'])->name('approve');
                Route::post('{expense}/reject', [ExpenseController::class, 'reject'])->name('reject');
            });

            Route::middleware('can:core.expenses.view')->group(function () {
                Route::get('/', [ExpenseController::class, 'index'])->name('index');
                Route::get('{expense}', [ExpenseController::class, 'show'])->name('show');
                Route::get('{expense}/receipt', [ExpenseController::class, 'receipt'])->name('receipt');
                // creators may cancel their own pending expense; the controller checks who is allowed
                Route::post('{expense}/cancel', [ExpenseController::class, 'cancel'])->name('cancel');
            });
        });

        // Report center (each report checks its own permission)
        Route::prefix('reports')->name('core.reports.')->group(function () {
            Route::get('/', [ReportCenterController::class, 'index'])->name('index');
            Route::get('{key}', [ReportCenterController::class, 'show'])->name('show')->where('key', '[a-z_]+');
            Route::get('{key}/export/{format}', [ReportCenterController::class, 'export'])->name('export')->where('key', '[a-z_]+')->whereIn('format', ['xlsx', 'csv']);
        });

        // Budget: planned cost per building / category / month, against what was spent
        Route::prefix('budget')->name('core.budget.')->middleware('can:core.budget.view')->group(function () {
            Route::get('/', [BudgetController::class, 'index'])->name('index');
            Route::middleware('can:core.budget.manage')->group(function () {
                Route::get('edit', [BudgetController::class, 'edit'])->name('edit');
                Route::put('edit', [BudgetController::class, 'save'])->name('save');
                Route::post('copy', [BudgetController::class, 'copy'])->name('copy');
            });
        });

        // Part-owners: their statements (the investor sees his own, the owner / GM manage them all)
        Route::get('my-investments', [InvestorPortalController::class, 'index'])->middleware('can:core.investors.portal')->name('core.myinvestments');
        Route::prefix('investors')->name('core.investors.')->middleware('can:core.investors.manage')->group(function () {
            Route::get('/', [InvestorController::class, 'index'])->name('index');
            Route::get('create', [InvestorController::class, 'create'])->name('create');
            Route::post('/', [InvestorController::class, 'store'])->name('store');
            Route::get('{investor}/edit', [InvestorController::class, 'edit'])->name('edit')->whereNumber('investor');
            Route::put('{investor}', [InvestorController::class, 'update'])->name('update')->whereNumber('investor');
            Route::delete('{investor}', [InvestorController::class, 'destroy'])->name('destroy')->whereNumber('investor');
            Route::get('{investor}/statement', [InvestorController::class, 'statement'])->name('statement')->whereNumber('investor');
            Route::post('{investor}/mail', [InvestorController::class, 'mail'])->name('mail')->whereNumber('investor');
        });

        Route::prefix('properties/import/{type}')->name('core.import.')->whereIn('type', ['land', 'vehicle', 'machine'])->group(function () {
            Route::get('/', [\Modules\Rental\Http\Controllers\ImportController::class, 'show'])->name('show');
            Route::get('template', [\Modules\Rental\Http\Controllers\ImportController::class, 'template'])->name('template');
            Route::get('export', [\Modules\Rental\Http\Controllers\ImportController::class, 'export'])->name('export');
            Route::post('preview', [\Modules\Rental\Http\Controllers\ImportController::class, 'preview'])->name('preview');
            Route::post('commit', [\Modules\Rental\Http\Controllers\ImportController::class, 'commit'])->name('commit');
        });

        // Portfolio: buildings, land, vehicles, other
        Route::prefix('properties')->name('core.properties.')->middleware('can:core.properties.view')->group(function () {
            Route::get('/', [PropertyController::class, 'index'])->name('index');
            Route::get('create', [PropertyController::class, 'create'])->name('create');
            Route::post('/', [PropertyController::class, 'store'])->name('store');
            Route::middleware('can:core.properties.manage')->group(function () {
                Route::get('{property}/edit', [PropertyController::class, 'edit'])->name('edit')->whereNumber('property');
                Route::put('{property}', [PropertyController::class, 'update'])->name('update')->whereNumber('property');
                Route::delete('{property}', [PropertyController::class, 'destroy'])->name('destroy')->whereNumber('property');
            });
            Route::get('{property}/documents/download', [PropertyController::class, 'downloadDocuments'])->name('documents.download')->whereNumber('property');
            Route::get('{property}/documents/{document}', [PropertyController::class, 'documentFile'])->name('documents.file')->whereNumber(['property', 'document']);
            Route::get('{property}', [PropertyController::class, 'show'])->name('show')->whereNumber('property');
        });

        // Documents hub + vault: deeds, AMC, government papers, agreements ... with expiry, fees and versions
        Route::get('documents', [DocumentsController::class, 'index'])->name('core.documents.index');

        Route::prefix('vault')->name('core.vault.')->middleware('can:core.vault.view')->group(function () {
            Route::get('/', [VaultController::class, 'index'])->name('index');
            Route::middleware('can:core.vault.manage')->group(function () {
                Route::get('create', [VaultController::class, 'create'])->name('create');
                Route::post('/', [VaultController::class, 'store'])->name('store');
                Route::get('{document}/edit', [VaultController::class, 'edit'])->name('edit')->whereNumber('document');
                Route::put('{document}', [VaultController::class, 'update'])->name('update')->whereNumber('document');
                Route::post('{document}/versions', [VaultController::class, 'version'])->name('version')->whereNumber('document');
                Route::delete('{document}', [VaultController::class, 'destroy'])->name('destroy')->whereNumber('document');
            });
            Route::get('{document}', [VaultController::class, 'show'])->name('show')->whereNumber('document');
            Route::get('{document}/versions/{version}', [VaultController::class, 'file'])->name('file')->whereNumber(['document', 'version']);
        });

        // Standing orders: expenses that come back every month / quarter / year
        Route::prefix('recurring-expenses')->name('core.recurring.')->middleware('can:core.expenses.approve')->group(function () {
            Route::get('/', [RecurringExpenseController::class, 'index'])->name('index');
            Route::get('create', [RecurringExpenseController::class, 'create'])->name('create');
            Route::post('/', [RecurringExpenseController::class, 'store'])->name('store');
            Route::get('{recurring}/edit', [RecurringExpenseController::class, 'edit'])->name('edit');
            Route::put('{recurring}', [RecurringExpenseController::class, 'update'])->name('update');
            Route::post('{recurring}/toggle', [RecurringExpenseController::class, 'toggle'])->name('toggle');
            Route::post('{recurring}/run', [RecurringExpenseController::class, 'run'])->name('run');
            Route::delete('{recurring}', [RecurringExpenseController::class, 'destroy'])->name('destroy');
        });

        Route::prefix('vendors')->name('core.vendors.')->middleware('can:core.vendors.manage')->group(function () {
            Route::get('/', [VendorController::class, 'index'])->name('index');
            Route::get('create', [VendorController::class, 'create'])->name('create');
            Route::post('/', [VendorController::class, 'store'])->name('store');
            Route::get('{vendor}/edit', [VendorController::class, 'edit'])->name('edit');
            Route::get('{vendor}/ledger', [VendorLedgerController::class, 'show'])->name('ledger')->whereNumber('vendor');
            Route::put('{vendor}', [VendorController::class, 'update'])->name('update');
            Route::delete('{vendor}', [VendorController::class, 'destroy'])->name('destroy');
        });

        // What we owe vendors
        Route::prefix('payables')->name('core.payables.')->middleware('can:core.vendors.manage')->group(function () {
            Route::get('/', [VendorBillController::class, 'index'])->name('index');
            Route::get('create', [VendorBillController::class, 'create'])->name('create');
            Route::post('/', [VendorBillController::class, 'store'])->name('store');
            Route::get('{bill}', [VendorBillController::class, 'show'])->name('show')->whereNumber('bill');
            Route::get('{bill}/edit', [VendorBillController::class, 'edit'])->name('edit')->whereNumber('bill');
            Route::put('{bill}', [VendorBillController::class, 'update'])->name('update')->whereNumber('bill');
            Route::post('{bill}/cancel', [VendorBillController::class, 'cancel'])->name('cancel')->whereNumber('bill');
        });

        Route::prefix('contracts')->name('core.contracts.')->middleware('can:core.vendors.manage')->group(function () {
            Route::get('/', [VendorContractController::class, 'index'])->name('index');
            Route::get('create', [VendorContractController::class, 'create'])->name('create');
            Route::post('/', [VendorContractController::class, 'store'])->name('store');
            Route::get('{contract}/edit', [VendorContractController::class, 'edit'])->name('edit')->whereNumber('contract');
            Route::put('{contract}', [VendorContractController::class, 'update'])->name('update')->whereNumber('contract');
            Route::delete('{contract}', [VendorContractController::class, 'destroy'])->name('destroy')->whereNumber('contract');
            Route::post('{contract}/terminate', [VendorContractController::class, 'terminate'])->name('terminate')->whereNumber('contract');
            Route::post('{contract}/reactivate', [VendorContractController::class, 'reactivate'])->name('reactivate')->whereNumber('contract');
            Route::get('{contract}/file', [VendorContractController::class, 'file'])->name('file')->whereNumber('contract');
        });

        // ---- Purchasing and approvals --------------------------------------
        Route::prefix('purchasing')->name('core.purchasing.')->group(function () {
            Route::middleware('can:core.purchasing.manage')->group(function () {
                Route::get('create', [PurchaseOrderController::class, 'create'])->name('create');
                Route::post('/', [PurchaseOrderController::class, 'store'])->name('store');
                Route::get('{po}/edit', [PurchaseOrderController::class, 'edit'])->name('edit')->whereNumber('po');
                Route::put('{po}', [PurchaseOrderController::class, 'update'])->name('update')->whereNumber('po');
                Route::post('{po}/submit', [PurchaseOrderController::class, 'submit'])->name('submit')->whereNumber('po');
                Route::post('{po}/cancel', [PurchaseOrderController::class, 'cancel'])->name('cancel')->whereNumber('po');
                Route::delete('{po}', [PurchaseOrderController::class, 'destroy'])->name('destroy')->whereNumber('po');
            });
            // receive / close check inventory.receive (or manage) inside the controller
            Route::post('{po}/receive', [PurchaseOrderController::class, 'receive'])->name('receive')->whereNumber('po');
            Route::post('{po}/close', [PurchaseOrderController::class, 'close'])->name('close')->whereNumber('po');
            // index / show check "inventory OR purchasing OR approvals" inside the controller
            Route::get('/', [PurchaseOrderController::class, 'index'])->name('index');
            Route::get('{po}', [PurchaseOrderController::class, 'show'])->name('show')->whereNumber('po');
        });

        Route::prefix('approvals')->name('core.approvals.')->group(function () {
            Route::get('/', [ApprovalController::class, 'index'])->name('index');
            Route::post('{approval}/decide', [ApprovalController::class, 'decide'])->name('decide')->whereNumber('approval');
            Route::post('{approval}/unapprove', [ApprovalController::class, 'unapprove'])->name('unapprove')->whereNumber('approval');
        });

        Route::prefix('petty-cash')->name('core.pettycash.')->group(function () {
            Route::middleware('can:core.pettycash.manage')->group(function () {
                Route::post('/', [PettyCashController::class, 'store'])->name('store');
                Route::post('{account}/replenish', [PettyCashController::class, 'replenish'])->name('replenish');
                Route::post('{account}/return', [PettyCashController::class, 'returnCash'])->name('return');
                Route::post('{account}/toggle', [PettyCashController::class, 'toggle'])->name('toggle');
            });
            Route::middleware('can:core.expenses.view')->group(function () {
                Route::get('/', [PettyCashController::class, 'index'])->name('index');
                Route::get('{account}', [PettyCashController::class, 'show'])->name('show');
            });
        });

        // ---- Inventory ------------------------------------------------------
        // Stock / master data need manage; receive / issue / count are separate permissions
        // (inventory.manage still grants those specialised actions).
        Route::prefix('inventory')->name('core.inventory.')->group(function () {
            // Landing: manage sees stock; others are redirected to their first allowed screen.
            Route::get('/', [StockController::class, 'index'])->name('index');

            Route::middleware('can:core.inventory.manage')->group(function () {
                Route::get('items', [ItemController::class, 'index'])->name('items.index');
                Route::post('items', [ItemController::class, 'store'])->name('items.store');
                Route::get('items/{item}/card', [StockController::class, 'card'])->name('items.card');
                Route::put('items/{item}', [ItemController::class, 'update'])->name('items.update');
                Route::delete('items/{item}', [ItemController::class, 'destroy'])->name('items.destroy');

                Route::get('stores', [StoreController::class, 'index'])->name('stores.index');
                Route::post('stores', [StoreController::class, 'store'])->name('stores.store');
                Route::put('stores/{store}', [StoreController::class, 'update'])->name('stores.update');

                Route::get('documents', [StockDocController::class, 'index'])->name('documents.index');
            });

            Route::get('receive', [StockDocController::class, 'receiveIndex'])->name('receive.index');
            Route::get('issue', [StockDocController::class, 'issueIndex'])->name('issue.index');
            Route::get('documents/new/{type}', [StockDocController::class, 'create'])->name('documents.create');
            Route::post('documents/new/{type}', [StockDocController::class, 'store'])->name('documents.store');
            Route::get('documents/{doc}', [StockDocController::class, 'show'])->name('documents.show');
            Route::get('count', [StockCountController::class, 'create'])->name('count.create');
            Route::post('count', [StockCountController::class, 'store'])->name('count.store');
        });

        // ---- Staff, attendance, salary ----------------------------------------
        Route::prefix('staff')->name('core.staff.')->middleware('can:core.staff.manage')->group(function () {
            Route::get('/', [StaffController::class, 'index'])->name('index');
            Route::get('create', [StaffController::class, 'create'])->name('create');
            Route::get('list/pdf', [StaffController::class, 'listPdf'])->name('list.pdf');
            Route::get('export', [StaffController::class, 'export'])->name('export');
            Route::prefix('import')->name('import.')->group(function () {
                Route::get('/', [StaffImportController::class, 'show'])->name('show');
                Route::get('template', [StaffImportController::class, 'template'])->name('template');
                Route::post('preview', [StaffImportController::class, 'preview'])->name('preview');
                Route::post('commit', [StaffImportController::class, 'commit'])->name('commit');
            });
            Route::post('/', [StaffController::class, 'store'])->name('store');

            Route::get('attendance', [AttendanceController::class, 'sheet'])->name('attendance');
            Route::post('attendance', [AttendanceController::class, 'save'])->name('attendance.save');
            Route::get('attendance/summary', [AttendanceController::class, 'summary'])->name('attendance.summary');

            Route::middleware('can:core.payroll.manage')->group(function () {
                Route::get('payroll', [PayrollController::class, 'index'])->name('payroll.index');
                Route::post('payroll', [PayrollController::class, 'store'])->name('payroll.store');
                Route::put('payroll/lines/{line}', [PayrollController::class, 'updateLine'])->name('payroll.lines.update');
                Route::post('payroll/lines/{line}/pay', [PayrollController::class, 'pay'])->name('payroll.lines.pay');
                Route::get('payroll/{payroll}', [PayrollController::class, 'show'])->name('payroll.show');
                Route::post('payroll/{payroll}/recalculate', [PayrollController::class, 'recalculate'])->name('payroll.recalculate');
                Route::post('payroll/{payroll}/bonus', [PayrollController::class, 'bonus'])->name('payroll.bonus');
                Route::post('payroll/{payroll}/finalize', [PayrollController::class, 'finalize'])->name('payroll.finalize');
                Route::post('payroll/{payroll}/reopen', [PayrollController::class, 'reopen'])->name('payroll.reopen');
                Route::delete('payroll/{payroll}', [PayrollController::class, 'destroy'])->name('payroll.destroy');

                Route::get('advances', [AdvanceController::class, 'index'])->name('advances.index');
                Route::post('advances', [AdvanceController::class, 'store'])->name('advances.store');
                Route::post('advances/{advance}/cancel', [AdvanceController::class, 'cancel'])->name('advances.cancel');
            });

            Route::get('{staff}/edit', [StaffController::class, 'edit'])->name('edit');
            Route::put('{staff}', [StaffController::class, 'update'])->name('update');
            Route::delete('{staff}', [StaffController::class, 'destroy'])->name('destroy');
        });

        // ---- Accounting: the books ----------------------------------------------
        Route::prefix('accounting')->name('core.ledger.')->middleware('can:core.ledger.view')->group(function () {
            Route::get('/', [LedgerController::class, 'trial'])->name('trial');
            Route::get('accounts/{account}', [LedgerController::class, 'account'])->name('account');
            Route::get('journal', [LedgerController::class, 'journal'])->name('journal');
            Route::get('profit-loss', [LedgerStatementController::class, 'profitLoss'])->name('profit');
            Route::get('balance-sheet', [LedgerStatementController::class, 'balanceSheet'])->name('balance');

            Route::get('cash-book', [CashBookController::class, 'index'])->name('cash');
            Route::get('cheques', [ChequeController::class, 'index'])->name('cheques');

            Route::middleware('can:core.ledger.manage')->group(function () {
                Route::post('cheques', [ChequeController::class, 'store'])->name('cheques.store');
                Route::put('cheques/{cheque}', [ChequeController::class, 'update'])->name('cheques.update');
                Route::post('cheques/{cheque}/deposit', [ChequeController::class, 'deposit'])->name('cheques.deposit');
                Route::post('cheques/{cheque}/clear', [ChequeController::class, 'clear'])->name('cheques.clear');
                Route::post('cheques/{cheque}/bounce', [ChequeController::class, 'bounce'])->name('cheques.bounce');
                Route::post('cheques/{cheque}/cancel', [ChequeController::class, 'cancel'])->name('cheques.cancel');

                Route::get('opening', [OpeningBalanceController::class, 'index'])->name('opening');
                Route::post('opening', [OpeningBalanceController::class, 'store'])->name('opening.store');

                Route::get('transfer', [CashBookController::class, 'transferForm'])->name('transfer');
                Route::post('transfer', [CashBookController::class, 'transfer'])->name('transfer.store');

                Route::get('banks', [BankReconciliationController::class, 'index'])->name('banks');
                Route::post('banks', [BankReconciliationController::class, 'store'])->name('banks.store');
                Route::put('banks/{bank}', [BankReconciliationController::class, 'update'])->name('banks.update');
                Route::get('banks/{bank}/history', [BankReconciliationController::class, 'history'])->name('banks.history');
                Route::post('banks/{bank}/reconcile', [BankReconciliationController::class, 'start'])->name('banks.start');
                Route::get('reconciliations/{rec}', [BankReconciliationController::class, 'show'])->name('banks.reconcile');
                Route::post('reconciliations/{rec}/save', [BankReconciliationController::class, 'save'])->name('banks.save');
                Route::post('reconciliations/{rec}/finalize', [BankReconciliationController::class, 'finalize'])->name('banks.finalize');
                Route::delete('reconciliations/{rec}', [BankReconciliationController::class, 'discard'])->name('banks.discard');

                Route::get('journal/new', [JournalEntryController::class, 'create'])->name('create');
                Route::post('journal', [JournalEntryController::class, 'store'])->name('store');
                Route::post('journal/{entry}/reverse', [JournalEntryController::class, 'reverse'])->name('reverse');

                Route::get('chart', [LedgerAccountController::class, 'index'])->name('chart');
                Route::post('chart', [LedgerAccountController::class, 'store'])->name('chart.store');
                Route::put('chart/{account}', [LedgerAccountController::class, 'update'])->name('chart.update');
                Route::delete('chart/{account}', [LedgerAccountController::class, 'destroy'])->name('chart.destroy');
            });

            Route::get('journal/{entry}', [LedgerController::class, 'show'])->name('show');

            Route::get('periods', [LedgerPeriodController::class, 'index'])->name('periods');
            Route::post('periods/close', [LedgerPeriodController::class, 'close'])->middleware('can:core.ledger.close')->name('periods.close');
            Route::post('periods/reopen', [LedgerPeriodController::class, 'reopen'])->middleware('can:core.ledger.reopen')->name('periods.reopen');
        });

    });
});
