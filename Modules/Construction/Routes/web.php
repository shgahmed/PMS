<?php

use Illuminate\Support\Facades\Route;
use Modules\Construction\Http\Controllers\BoqController;
use Modules\Construction\Http\Controllers\BudgetController;
use Modules\Construction\Http\Controllers\MaterialController;
use Modules\Construction\Http\Controllers\WorkOrderController;
use Modules\Construction\Http\Controllers\LabourController;
use Modules\Construction\Http\Controllers\SiteReportController;
use Modules\Construction\Http\Controllers\QualityController;
use Modules\Construction\Http\Controllers\ControlController;
use Modules\Construction\Http\Controllers\DashboardController;
use Modules\Construction\Http\Controllers\HandoverController;
use Modules\Construction\Http\Controllers\ProjectController;
use Modules\Construction\Http\Controllers\ScheduleController;

Route::middleware(['web', 'auth', 'verified'])->prefix('construction')->name('construction.')->group(function () {
    Route::middleware('can:construction.projects.view')->group(function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('projects', [ProjectController::class, 'index'])->name('projects.index');
        Route::get('schedule', [ScheduleController::class, 'index'])->name('schedule.index');
        Route::get('projects/{project}/schedule', [ScheduleController::class, 'show'])->whereNumber('project')->name('projects.schedule');
    });

    Route::middleware('can:construction.reports.view')->group(function () {
        Route::get('reports', [DashboardController::class, 'reportsIndex'])->name('reports.index');
        Route::get('projects/{project}/reports', [DashboardController::class, 'reports'])->whereNumber('project')->name('projects.reports');
    });

    Route::middleware('can:construction.projects.manage')->group(function () {
        Route::get('projects/create', [ProjectController::class, 'create'])->name('projects.create');
        Route::post('projects', [ProjectController::class, 'store'])->name('projects.store');
        Route::get('projects/{project}/edit', [ProjectController::class, 'edit'])->whereNumber('project')->name('projects.edit');
        Route::put('projects/{project}', [ProjectController::class, 'update'])->whereNumber('project')->name('projects.update');
        Route::post('projects/{project}/status', [ProjectController::class, 'status'])->whereNumber('project')->name('projects.status');

        Route::post('projects/{project}/stakeholders', [ProjectController::class, 'storeStakeholder'])->name('projects.stakeholders.store');
        Route::delete('projects/{project}/stakeholders/{stakeholder}', [ProjectController::class, 'destroyStakeholder'])->name('projects.stakeholders.destroy');
        Route::post('projects/{project}/approvals', [ProjectController::class, 'storeApproval'])->name('projects.approvals.store');
        Route::put('projects/{project}/approvals/{approval}', [ProjectController::class, 'updateApproval'])->name('projects.approvals.update');
        Route::delete('projects/{project}/approvals/{approval}', [ProjectController::class, 'destroyApproval'])->name('projects.approvals.destroy');

        Route::post('projects/{project}/phases', [ScheduleController::class, 'storePhase'])->name('projects.phases.store');
        Route::put('projects/{project}/phases/{phase}', [ScheduleController::class, 'updatePhase'])->name('projects.phases.update');
        Route::delete('projects/{project}/phases/{phase}', [ScheduleController::class, 'destroyPhase'])->name('projects.phases.destroy');
        Route::post('projects/{project}/phases/{phase}/tasks', [ScheduleController::class, 'storeTask'])->name('projects.tasks.store');
        Route::put('projects/{project}/tasks/{task}', [ScheduleController::class, 'updateTask'])->name('projects.tasks.update');
        Route::delete('projects/{project}/tasks/{task}', [ScheduleController::class, 'destroyTask'])->name('projects.tasks.destroy');
    });

    // BOQ: whoever may manage it
    Route::middleware('can:construction.boq.manage')->group(function () {
        Route::get('boq', [BoqController::class, 'index'])->name('boq.index');
        Route::get('projects/{project}/boq', [BoqController::class, 'show'])->whereNumber('project')->name('projects.boq');
        Route::get('projects/{project}/boq/export', [BoqController::class, 'export'])->whereNumber('project')->name('projects.boq.export');
        Route::get('projects/{project}/boq/template', [BoqController::class, 'template'])->whereNumber('project')->name('projects.boq.template');
        Route::get('projects/{project}/boq/import', [BoqController::class, 'importShow'])->whereNumber('project')->name('projects.boq.import');
        Route::post('projects/{project}/boq/import', [BoqController::class, 'importPreview'])->whereNumber('project')->name('projects.boq.import.preview');
        Route::post('projects/{project}/boq/import/commit', [BoqController::class, 'importCommit'])->whereNumber('project')->name('projects.boq.import.commit');
        Route::post('projects/{project}/boq/revise', [BoqController::class, 'revise'])->whereNumber('project')->name('projects.boq.revise');
        Route::post('projects/{project}/boq/items', [BoqController::class, 'storeItem'])->whereNumber('project')->name('projects.boq.items.store');
        Route::put('projects/{project}/boq/items/{item}', [BoqController::class, 'updateItem'])->whereNumber('project')->name('projects.boq.items.update');
        Route::delete('projects/{project}/boq/items/{item}', [BoqController::class, 'destroyItem'])->whereNumber('project')->name('projects.boq.items.destroy');

        // building the budget draft and asking for transfers
        Route::post('projects/{project}/budget/build', [BudgetController::class, 'build'])->whereNumber('project')->name('projects.budget.build');
        Route::post('projects/{project}/budget/manual', [BudgetController::class, 'manual'])->whereNumber('project')->name('projects.budget.manual');
        Route::post('projects/{project}/budget/transfers', [BudgetController::class, 'transfer'])->whereNumber('project')->name('projects.budget.transfer');
        Route::post('projects/{project}/budget/submit', [BudgetController::class, 'submit'])->whereNumber('project')->name('projects.budget.submit');
    });

    Route::middleware('can:construction.budget.view')->group(function () {
        Route::get('budget', [BudgetController::class, 'index'])->name('budget.index');
        Route::get('projects/{project}/budget', [BudgetController::class, 'show'])->whereNumber('project')->name('projects.budget');
    });

    Route::middleware('can:construction.budget.approve')->group(function () {
        Route::post('projects/{project}/budget/approve', [BudgetController::class, 'approve'])->whereNumber('project')->name('projects.budget.approve');
        Route::post('projects/{project}/budget/reopen', [BudgetController::class, 'reopen'])->whereNumber('project')->name('projects.budget.reopen');
        Route::post('projects/{project}/budget/transfers/{transfer}', [BudgetController::class, 'decide'])->whereNumber('project')->name('projects.budget.decide');
    });

    // Site material: look
    Route::middleware('can:construction.materials.view')->group(function () {
        Route::get('materials', [MaterialController::class, 'index'])->name('materials.index');
        Route::get('projects/{project}/materials', [MaterialController::class, 'hub'])->whereNumber('project')->name('projects.materials');
        Route::get('projects/{project}/materials/requisitions/{requisition}', [MaterialController::class, 'showRequisition'])->whereNumber(['project', 'requisition'])->name('projects.materials.requisitions.show');
        Route::get('projects/{project}/materials/receipts/{grn}/photo', [MaterialController::class, 'photo'])->whereNumber(['project', 'grn'])->name('projects.materials.grn.photo');
    });

    // Site material: ask, receive, issue
    Route::middleware('can:construction.materials.manage')->group(function () {
        Route::get('projects/{project}/materials/requisitions/create', [MaterialController::class, 'createRequisition'])->whereNumber('project')->name('projects.materials.requisitions.create');
        Route::post('projects/{project}/materials/requisitions', [MaterialController::class, 'storeRequisition'])->whereNumber('project')->name('projects.materials.requisitions.store');
        Route::get('projects/{project}/materials/requisitions/{requisition}/edit', [MaterialController::class, 'editRequisition'])->whereNumber(['project', 'requisition'])->name('projects.materials.requisitions.edit');
        Route::put('projects/{project}/materials/requisitions/{requisition}', [MaterialController::class, 'updateRequisition'])->whereNumber(['project', 'requisition'])->name('projects.materials.requisitions.update');
        Route::post('projects/{project}/materials/requisitions/{requisition}/submit', [MaterialController::class, 'submitRequisition'])->whereNumber(['project', 'requisition'])->name('projects.materials.requisitions.submit');
        Route::post('projects/{project}/materials/requisitions/{requisition}/cancel', [MaterialController::class, 'cancelRequisition'])->whereNumber(['project', 'requisition'])->name('projects.materials.requisitions.cancel');

        Route::get('projects/{project}/materials/receive/{po}', [MaterialController::class, 'receiveForm'])->whereNumber(['project', 'po'])->name('projects.materials.receive');
        Route::post('projects/{project}/materials/receive/{po}', [MaterialController::class, 'receive'])->whereNumber(['project', 'po'])->name('projects.materials.receive.store');
        Route::get('projects/{project}/materials/issue', [MaterialController::class, 'issueForm'])->whereNumber('project')->name('projects.materials.issue');
        Route::post('projects/{project}/materials/issue', [MaterialController::class, 'issue'])->whereNumber('project')->name('projects.materials.issue.store');
    });

    // The project manager decides on a requisition
    Route::middleware('can:construction.projects.manage')->group(function () {
        Route::post('projects/{project}/materials/requisitions/{requisition}/decide', [MaterialController::class, 'decideRequisition'])->whereNumber(['project', 'requisition'])->name('projects.materials.requisitions.decide');
        Route::post('projects/{project}/materials/requisitions/{requisition}/close', [MaterialController::class, 'closeRequisition'])->whereNumber(['project', 'requisition'])->name('projects.materials.requisitions.close');
    });

    // Purchasing: quotations and purchase orders
    Route::middleware('can:core.purchasing.manage')->group(function () {
        Route::post('projects/{project}/materials/requisitions/{requisition}/quotations', [MaterialController::class, 'storeQuotation'])->whereNumber(['project', 'requisition'])->name('projects.materials.quotations.store');
        Route::post('projects/{project}/materials/requisitions/{requisition}/quotations/{quotation}/select', [MaterialController::class, 'selectQuotation'])->whereNumber(['project', 'requisition', 'quotation'])->name('projects.materials.quotations.select');
        Route::delete('projects/{project}/materials/requisitions/{requisition}/quotations/{quotation}', [MaterialController::class, 'destroyQuotation'])->whereNumber(['project', 'requisition', 'quotation'])->name('projects.materials.quotations.destroy');
        Route::post('projects/{project}/materials/requisitions/{requisition}/quotations/{quotation}/order', [MaterialController::class, 'createOrder'])->whereNumber(['project', 'requisition', 'quotation'])->name('projects.materials.quotations.order');
    });
    // Contractors: look
    Route::middleware('can:construction.workorders.view')->group(function () {
        Route::get('workorders', [WorkOrderController::class, 'index'])->name('workorders.index');
        Route::get('contractors', [WorkOrderController::class, 'ledgers'])->name('contractors.index');
        Route::get('projects/{project}/contractors', [WorkOrderController::class, 'ledger'])->whereNumber('project')->name('projects.contractors');
        Route::get('projects/{project}/workorders/{workOrder}', [WorkOrderController::class, 'show'])->whereNumber(['project', 'workOrder'])->name('projects.workorders.show');
        Route::get('projects/{project}/workorders/{workOrder}/measurements/{measurement}/photo', [WorkOrderController::class, 'photo'])->whereNumber(['project', 'workOrder', 'measurement'])->name('projects.workorders.measurements.photo');
        Route::get('projects/{project}/workorders/{workOrder}/bills/{bill}', [WorkOrderController::class, 'showBill'])->whereNumber(['project', 'workOrder', 'bill'])->name('projects.workorders.bills.show');
    });

    // Contractors: make and change work orders and bills
    Route::middleware('can:construction.workorders.manage')->group(function () {
        Route::get('projects/{project}/workorders/create', [WorkOrderController::class, 'create'])->whereNumber('project')->name('projects.workorders.create');
        Route::post('projects/{project}/workorders', [WorkOrderController::class, 'store'])->whereNumber('project')->name('projects.workorders.store');
        Route::get('projects/{project}/workorders/{workOrder}/edit', [WorkOrderController::class, 'edit'])->whereNumber(['project', 'workOrder'])->name('projects.workorders.edit');
        Route::put('projects/{project}/workorders/{workOrder}', [WorkOrderController::class, 'update'])->whereNumber(['project', 'workOrder'])->name('projects.workorders.update');
        Route::post('projects/{project}/workorders/{workOrder}/submit', [WorkOrderController::class, 'submit'])->whereNumber(['project', 'workOrder'])->name('projects.workorders.submit');
        Route::post('projects/{project}/workorders/{workOrder}/cancel', [WorkOrderController::class, 'cancel'])->whereNumber(['project', 'workOrder'])->name('projects.workorders.cancel');
        Route::post('projects/{project}/workorders/{workOrder}/complete', [WorkOrderController::class, 'complete'])->whereNumber(['project', 'workOrder'])->name('projects.workorders.complete');
        Route::post('projects/{project}/workorders/{workOrder}/retention', [WorkOrderController::class, 'releaseRetention'])->whereNumber(['project', 'workOrder'])->name('projects.workorders.retention');
        Route::post('projects/{project}/workorders/{workOrder}/bills', [WorkOrderController::class, 'createBill'])->whereNumber(['project', 'workOrder'])->name('projects.workorders.bills.store');
        Route::put('projects/{project}/workorders/{workOrder}/bills/{bill}', [WorkOrderController::class, 'updateBill'])->whereNumber(['project', 'workOrder', 'bill'])->name('projects.workorders.bills.update');
        Route::post('projects/{project}/workorders/{workOrder}/bills/{bill}/submit', [WorkOrderController::class, 'submitBill'])->whereNumber(['project', 'workOrder', 'bill'])->name('projects.workorders.bills.submit');
        Route::post('projects/{project}/workorders/{workOrder}/bills/{bill}/cancel', [WorkOrderController::class, 'cancelBill'])->whereNumber(['project', 'workOrder', 'bill'])->name('projects.workorders.bills.cancel');
    });

    Route::post('projects/{project}/workorders/{workOrder}/decide', [WorkOrderController::class, 'decide'])->whereNumber(['project', 'workOrder'])->middleware('can:construction.projects.manage')->name('projects.workorders.decide');
    Route::post('projects/{project}/workorders/{workOrder}/bills/{bill}/decide', [WorkOrderController::class, 'decideBill'])->whereNumber(['project', 'workOrder', 'bill'])->middleware('can:construction.rabills.approve')->name('projects.workorders.bills.decide');

    // The measurement book
    Route::post('projects/{project}/workorders/{workOrder}/measurements', [WorkOrderController::class, 'storeMeasurement'])->whereNumber(['project', 'workOrder'])->middleware('can:construction.measurements.record')->name('projects.workorders.measurements.store');
    Route::delete('projects/{project}/workorders/{workOrder}/measurements/{measurement}', [WorkOrderController::class, 'destroyMeasurement'])->whereNumber(['project', 'workOrder', 'measurement'])->middleware('can:construction.measurements.record')->name('projects.workorders.measurements.destroy');
    Route::post('projects/{project}/workorders/{workOrder}/measurements/{measurement}/certify', [WorkOrderController::class, 'certifyMeasurement'])->whereNumber(['project', 'workOrder', 'measurement'])->middleware('can:construction.measurements.certify')->name('projects.workorders.measurements.certify');

    // Labour
    Route::middleware('can:construction.labour.view')->group(function () {
        Route::get('labour', [LabourController::class, 'index'])->name('labour.index');
        Route::get('projects/{project}/labour', [LabourController::class, 'hub'])->whereNumber('project')->name('projects.labour');
        Route::get('projects/{project}/labour/payments/{payment}', [LabourController::class, 'showPayment'])->whereNumber(['project', 'payment'])->name('projects.labour.payments.show');
        Route::get('projects/{project}/labour/payments/{payment}/file/{kind}', [LabourController::class, 'file'])->whereNumber(['project', 'payment'])->whereIn('kind', ['signature', 'photo'])->name('projects.labour.payments.file');
    });
    Route::middleware('can:construction.labour.manage')->group(function () {
        Route::post('projects/{project}/labour/workers', [LabourController::class, 'storeWorker'])->whereNumber('project')->name('projects.labour.workers.store');
        Route::put('projects/{project}/labour/workers/{labour}', [LabourController::class, 'updateWorker'])->whereNumber(['project', 'labour'])->name('projects.labour.workers.update');
        Route::post('projects/{project}/labour/attendance', [LabourController::class, 'mark'])->whereNumber('project')->name('projects.labour.attendance');
        Route::get('projects/{project}/labour/pay', [LabourController::class, 'previewPayment'])->whereNumber('project')->name('projects.labour.pay');
        Route::post('projects/{project}/labour/payments', [LabourController::class, 'storePayment'])->whereNumber('project')->name('projects.labour.payments.store');
        Route::post('projects/{project}/labour/payments/{payment}/pay', [LabourController::class, 'pay'])->whereNumber(['project', 'payment'])->name('projects.labour.payments.pay');
        Route::post('projects/{project}/labour/payments/{payment}/cancel', [LabourController::class, 'cancelPayment'])->whereNumber(['project', 'payment'])->name('projects.labour.payments.cancel');
    });

    // Daily site reports
    Route::middleware('can:construction.sitereport.fill')->group(function () {
        Route::get('site-reports', [SiteReportController::class, 'index'])->name('site_reports.index');
        Route::get('projects/{project}/site-reports', [SiteReportController::class, 'project'])->whereNumber('project')->name('projects.site-reports');
        Route::get('projects/{project}/site-reports/create', [SiteReportController::class, 'create'])->whereNumber('project')->name('projects.site-reports.create');
        Route::post('projects/{project}/site-reports', [SiteReportController::class, 'store'])->whereNumber('project')->name('projects.site-reports.store');
        Route::get('projects/{project}/site-reports/{report}', [SiteReportController::class, 'show'])->whereNumber(['project', 'report'])->name('projects.site-reports.show');
        Route::put('projects/{project}/site-reports/{report}', [SiteReportController::class, 'update'])->whereNumber(['project', 'report'])->name('projects.site-reports.update');
        Route::post('projects/{project}/site-reports/{report}/submit', [SiteReportController::class, 'submit'])->whereNumber(['project', 'report'])->name('projects.site-reports.submit');
        Route::post('projects/{project}/site-reports/{report}/photos', [SiteReportController::class, 'storePhoto'])->whereNumber(['project', 'report'])->name('projects.site-reports.photos.store');
        Route::delete('projects/{project}/site-reports/{report}/photos/{photo}', [SiteReportController::class, 'destroyPhoto'])->whereNumber(['project', 'report', 'photo'])->name('projects.site-reports.photos.destroy');
        Route::get('projects/{project}/site-reports/{report}/photos/{photo}', [SiteReportController::class, 'photo'])->whereNumber(['project', 'report', 'photo'])->name('projects.site-reports.photos.show');
    });
    Route::post('projects/{project}/site-reports/{report}/review', [SiteReportController::class, 'review'])->whereNumber(['project', 'report'])->middleware('can:construction.sitereport.review')->name('projects.site-reports.review');

    Route::get('projects/{project}', [ProjectController::class, 'show'])->whereNumber('project')->middleware('can:construction.projects.view')->name('projects.show');

    // Quality, safety, snags
    Route::middleware('can:construction.quality.manage')->group(function () {
        Route::get('quality', [QualityController::class, 'index'])->name('quality.index');
        Route::get('projects/{project}/quality', [QualityController::class, 'hub'])->whereNumber('project')->name('projects.quality');
        Route::get('projects/{project}/quality/file/{kind}/{id}', [QualityController::class, 'file'])->whereNumber(['project', 'id'])->whereIn('kind', ['inspection', 'test', 'snag-before', 'snag-after'])->name('projects.quality.file');

        Route::post('projects/{project}/quality/inspections', [QualityController::class, 'storeInspection'])->whereNumber('project')->name('projects.quality.inspections.store');
        Route::put('projects/{project}/quality/inspections/{inspection}', [QualityController::class, 'updateInspection'])->whereNumber(['project', 'inspection'])->name('projects.quality.inspections.update');
        Route::post('projects/{project}/quality/inspections/{inspection}/cancel', [QualityController::class, 'cancelInspection'])->whereNumber(['project', 'inspection'])->name('projects.quality.inspections.cancel');
        Route::post('projects/{project}/quality/inspections/{inspection}/complete', [QualityController::class, 'completeInspection'])->whereNumber(['project', 'inspection'])->name('projects.quality.inspections.complete');
        Route::post('projects/{project}/quality/inspections/{inspection}/approve', [QualityController::class, 'approveInspection'])->whereNumber(['project', 'inspection'])->name('projects.quality.inspections.approve');

        Route::post('projects/{project}/quality/tests', [QualityController::class, 'storeTest'])->whereNumber('project')->name('projects.quality.tests.store');
        Route::post('projects/{project}/quality/tests/{test}/result', [QualityController::class, 'recordTest'])->whereNumber(['project', 'test'])->name('projects.quality.tests.result');

        Route::post('projects/{project}/quality/ncr', [QualityController::class, 'storeNcr'])->whereNumber('project')->name('projects.quality.ncr.store');
        Route::put('projects/{project}/quality/ncr/{ncr}', [QualityController::class, 'updateNcr'])->whereNumber(['project', 'ncr'])->name('projects.quality.ncr.update');

        Route::post('projects/{project}/quality/incidents', [QualityController::class, 'storeIncident'])->whereNumber('project')->name('projects.quality.incidents.store');

        Route::post('projects/{project}/quality/snags', [QualityController::class, 'storeSnag'])->whereNumber('project')->name('projects.quality.snags.store');
        Route::post('projects/{project}/quality/snags/{snag}', [QualityController::class, 'updateSnag'])->whereNumber(['project', 'snag'])->name('projects.quality.snags.update');
    });

    // Control: equipment, VO, RFI, meetings, risks, funding, cashflow, reports
    Route::middleware('can:construction.planning.manage')->group(function () {
        Route::get('control', [ControlController::class, 'index'])->name('control.index');
        Route::get('projects/{project}/control', [ControlController::class, 'hub'])->whereNumber('project')->name('projects.control');

        Route::post('projects/{project}/control/equipment', [ControlController::class, 'storeEquipment'])->whereNumber('project')->name('projects.control.equipment.store');
        Route::post('projects/{project}/control/equipment/settle', [ControlController::class, 'settleRent'])->whereNumber('project')->name('projects.control.equipment.settle');
        Route::put('projects/{project}/control/equipment/{equipment}', [ControlController::class, 'updateEquipment'])->whereNumber(['project', 'equipment'])->name('projects.control.equipment.update');
        Route::post('projects/{project}/control/equipment/{equipment}/usage', [ControlController::class, 'storeUsage'])->whereNumber(['project', 'equipment'])->name('projects.control.equipment.usage');

        Route::post('projects/{project}/control/vo', [ControlController::class, 'storeVo'])->whereNumber('project')->name('projects.control.vo.store');
        Route::post('projects/{project}/control/vo/{vo}/decide', [ControlController::class, 'decideVo'])->whereNumber(['project', 'vo'])->name('projects.control.vo.decide');

        Route::post('projects/{project}/control/rfi', [ControlController::class, 'storeRfi'])->whereNumber('project')->name('projects.control.rfi.store');
        Route::post('projects/{project}/control/rfi/{rfi}/answer', [ControlController::class, 'answerRfi'])->whereNumber(['project', 'rfi'])->name('projects.control.rfi.answer');

        Route::post('projects/{project}/control/meetings', [ControlController::class, 'storeMeeting'])->whereNumber('project')->name('projects.control.meetings.store');

        Route::post('projects/{project}/control/risks', [ControlController::class, 'storeRisk'])->whereNumber('project')->name('projects.control.risks.store');
        Route::put('projects/{project}/control/risks/{risk}', [ControlController::class, 'updateRisk'])->whereNumber(['project', 'risk'])->name('projects.control.risks.update');

        Route::post('projects/{project}/control/funding', [ControlController::class, 'storeFunding'])->whereNumber('project')->name('projects.control.funding.store');
        Route::post('projects/{project}/control/cashflow', [ControlController::class, 'storeCashflow'])->whereNumber('project')->name('projects.control.cashflow.store');
    });

    // Handover to Rental
    Route::middleware('can:construction.handover.perform')->group(function () {
        Route::get('handover', [HandoverController::class, 'index'])->name('handover.index');
        Route::get('projects/{project}/handover', [HandoverController::class, 'show'])->whereNumber('project')->name('projects.handover');
        Route::post('projects/{project}/handover', [HandoverController::class, 'store'])->whereNumber('project')->name('projects.handover.store');
    });
});
