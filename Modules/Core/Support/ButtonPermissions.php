<?php

namespace Modules\Core\Support;

use Illuminate\Http\Request;

/**
 * Action buttons that have their own user-wise permission.
 * Each entry ties the routes of one button to that permission and to the
 * permission that controlled the button before, so current access is kept.
 */
class ButtonPermissions
{
    /**
     * route name => [button permission, permissions that previously allowed the button]
     *
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function routes(): array
    {
        $m = [];
        $add = function (array $routes, string $permission, array $sources) use (&$m): void {
            foreach ($routes as $route) {
                $m[$route] = [$permission, $sources];
            }
        };

        // Properties, buildings, units, tenants
        $add(['core.properties.edit', 'core.properties.update'], 'core.properties.edit', ['core.properties.manage']);
        $add(['core.properties.destroy'], 'core.properties.delete', ['core.properties.manage']);
        $add(['core.properties.documents.file', 'core.properties.documents.download'], 'core.properties.document_download', ['core.properties.view']);

        $add(['rental.buildings.create', 'rental.buildings.store'], 'rental.buildings.add', ['rental.buildings.manage', 'core.properties.add_building']);
        $add(['rental.buildings.edit', 'rental.buildings.update'], 'rental.buildings.edit', ['rental.buildings.manage']);
        $add(['rental.buildings.destroy'], 'rental.buildings.delete', ['rental.buildings.manage']);
        $add(['rental.buildings.floors.store'], 'rental.buildings.add_floor', ['rental.buildings.manage']);
        $add(['rental.buildings.floors.destroy'], 'rental.buildings.delete_floor', ['rental.buildings.manage']);

        $add(['rental.units.create', 'rental.units.store'], 'rental.units.add', ['rental.units.manage']);
        $add(['rental.units.edit', 'rental.units.update'], 'rental.units.edit', ['rental.units.manage']);
        $add(['rental.units.destroy'], 'rental.units.delete', ['rental.units.manage']);

        $add(['rental.tenants.create', 'rental.tenants.store'], 'rental.tenants.add', ['rental.tenants.manage']);
        $add(['rental.tenants.edit', 'rental.tenants.update'], 'rental.tenants.edit', ['rental.tenants.manage']);
        $add(['rental.tenants.destroy'], 'rental.tenants.delete', ['rental.tenants.manage']);
        $add(['rental.tenants.documents.index'], 'rental.tenants.kyc_documents', ['rental.tenants.view']);
        $add(['rental.tenants.documents.file'], 'rental.tenants.kyc_download', ['rental.tenants.view']);
        $add(['rental.tenants.documents.store'], 'rental.tenants.kyc_upload', ['rental.tenants.manage']);
        $add(['rental.tenants.documents.verify', 'rental.tenants.documents.reject'], 'rental.tenants.kyc_review', ['rental.tenants.manage']);
        $add(['rental.tenants.documents.destroy'], 'rental.tenants.kyc_delete', ['rental.tenants.manage']);
        $add(['rental.tenants.ledger'], 'rental.tenants.due', ['rental.due.view']);

        // Leases
        $add(['rental.leases.create', 'rental.leases.store'], 'rental.leases.add', ['rental.leases.manage']);
        $add(['rental.leases.update'], 'rental.leases.edit', ['rental.leases.manage']);
        $add(['rental.leases.destroy'], 'rental.leases.delete', ['rental.leases.manage']);
        $add(['rental.leases.renewals'], 'rental.leases.renewals', ['rental.leases.view']);
        $add(['rental.leases.activate'], 'rental.leases.activate', ['rental.leases.manage']);
        $add(['rental.leases.terminate'], 'rental.leases.terminate', ['rental.leases.manage']);
        $add(['rental.leases.move-out', 'rental.leases.settle'], 'rental.leases.move_out', ['rental.leases.manage']);
        $add(['rental.leases.notice', 'rental.leases.notice.cancel'], 'rental.leases.notice', ['rental.leases.manage']);
        $add(['rental.leases.rent'], 'rental.leases.change_rent', ['rental.leases.manage']);
        $add(['rental.leases.terms'], 'rental.leases.correct_terms', ['rental.leases.manage']);
        $add(['rental.leases.charges.store'], 'rental.leases.add_charge', ['rental.leases.manage']);
        $add(['rental.leases.charges.destroy'], 'rental.leases.delete_charge', ['rental.leases.manage']);
        $add(['rental.leases.deposits.store'], 'rental.leases.add_deposit', ['rental.leases.manage']);

        // Bills, payments, income, notices, messages
        $add(['rental.bills.create', 'rental.bills.store'], 'rental.bills.generate_bills', ['rental.bills.generate']);
        $add(['rental.bills.generate-monthly'], 'rental.bills.generate_drafts', ['rental.bills.generate']);
        $add(['rental.bills.issue-all'], 'rental.bills.issue_all', ['rental.bills.generate']);
        $add(['rental.bills.issue'], 'rental.bills.issue', ['rental.bills.generate']);
        $add(['rental.bills.convert'], 'rental.bills.convert_to_invoices', ['rental.bills.generate']);
        $add(['rental.bills.update'], 'rental.bills.edit', ['rental.bills.generate']);
        $add(['rental.bills.utilities'], 'rental.bills.refresh_meters', ['rental.bills.generate']);
        $add(['rental.bills.destroy'], 'rental.bills.discard', ['rental.bills.generate']);
        $add(['rental.bills.cancel'], 'rental.bills.cancel', ['rental.bills.generate']);
        $add(['rental.bills.pay'], 'rental.bills.pay', ['rental.bills.pay']);
        $add(['rental.payments.make', 'rental.payments.make.store'], 'rental.payments.make_payment', ['rental.bills.pay']);
        $add(['rental.payments.approve'], 'rental.payments.approve_customer_payment', ['rental.payments.receive']);
        $add(['rental.payments.reject'], 'rental.payments.reject_customer_payment', ['rental.payments.receive']);
        $add(['rental.bills.pay-request'], 'rental.bills.generate_drafts', ['rental.bills.generate']);
        $add(['rental.income.store'], 'rental.income.add', ['rental.income.manage']);
        $add(['rental.income.destroy'], 'rental.income.delete', ['rental.income.manage']);
        $add(['rental.notices.create', 'rental.notices.store'], 'rental.notices.add', ['rental.notices.manage']);
        $add(['rental.notices.edit', 'rental.notices.update'], 'rental.notices.edit', ['rental.notices.manage']);
        $add(['rental.notices.destroy'], 'rental.notices.delete', ['rental.notices.manage']);
        $add(['rental.messages.compose', 'rental.messages.send'], 'rental.messages.compose', ['rental.messages.send']);
        $add(['rental.messages.retry'], 'rental.messages.retry', ['rental.messages.send']);

        // Assets, checklist, complaints, meters
        $add(['rental.assets.create', 'rental.assets.store'], 'rental.assets.add', ['rental.assets.manage']);
        $add(['rental.assets.departments.store'], 'rental.assets.add_department', ['rental.assets.manage', 'rental.assets.add']);
        $add(['rental.assets.types.store'], 'rental.assets.add_type', ['rental.assets.manage', 'rental.assets.add']);
        $add(['rental.assets.vendors.store'], 'rental.assets.add_vendor', ['rental.assets.manage', 'rental.assets.add']);
        $add(['rental.assets.edit', 'rental.assets.update'], 'rental.assets.edit', ['rental.assets.manage']);
        $add(['rental.assets.destroy'], 'rental.assets.delete', ['rental.assets.manage']);
        $add(['rental.assets.schedules.store'], 'rental.assets.add_schedule', ['rental.assets.manage']);
        $add(['rental.assets.schedules.update'], 'rental.assets.edit_schedule', ['rental.assets.manage']);
        $add(['rental.assets.schedules.destroy'], 'rental.assets.delete_schedule', ['rental.assets.manage']);
        $add(['rental.assets.perform'], 'rental.assets.mark_done', ['rental.maintenance.log']);
        $add(['rental.maintenance.index'], 'rental.assets.board', ['rental.assets.view']);

        $add(['rental.checklist.board'], 'rental.checklist.board', ['rental.checklist.review']);
        $add(['rental.checklist.templates.create', 'rental.checklist.templates.store'], 'rental.checklist.add_template', ['rental.checklist.templates']);
        $add(['rental.checklist.templates.edit', 'rental.checklist.templates.update'], 'rental.checklist.edit_template', ['rental.checklist.templates']);
        $add(['rental.checklist.templates.destroy'], 'rental.checklist.delete_template', ['rental.checklist.templates']);
        $add(['rental.checklist.complete'], 'rental.checklist.complete', ['rental.checklist.fill']);
        $add(['rental.checklist.skip'], 'rental.checklist.skip', ['rental.checklist.fill']);
        $add(['rental.checklist.verify'], 'rental.checklist.verify', ['rental.checklist.review']);
        $add(['rental.checklist.send-back'], 'rental.checklist.send_back', ['rental.checklist.review']);

        $add(['rental.complaints.start'], 'rental.complaints.start', ['rental.complaints.view']);
        $add(['rental.complaints.resolve'], 'rental.complaints.resolve', ['rental.complaints.view']);
        $add(['rental.complaints.comment'], 'rental.complaints.comment', ['rental.complaints.view']);
        $add(['rental.complaints.assign'], 'rental.complaints.assign', ['rental.complaints.manage']);
        $add(['rental.complaints.close'], 'rental.complaints.close', ['rental.complaints.manage']);
        $add(['rental.complaints.reopen'], 'rental.complaints.reopen', ['rental.complaints.manage']);
        $add(['rental.complaints.cancel'], 'rental.complaints.cancel', ['rental.complaints.manage']);

        $add(['rental.meters.setup.index'], 'rental.meters.setup', ['rental.meters.manage']);
        $add(['rental.meters.setup.create', 'rental.meters.setup.store'], 'rental.meters.add', ['rental.meters.manage']);
        $add(['rental.meters.setup.edit', 'rental.meters.setup.update'], 'rental.meters.edit', ['rental.meters.manage']);
        $add(['rental.meters.setup.destroy'], 'rental.meters.delete', ['rental.meters.manage']);
        $add(['rental.meters.rates.index'], 'rental.meters.rates', ['rental.meters.manage']);
        $add(['rental.meters.rates.store'], 'rental.meters.add_rate', ['rental.meters.manage']);
        $add(['rental.meters.rates.update'], 'rental.meters.edit_rate', ['rental.meters.manage']);
        $add(['rental.meters.rates.destroy'], 'rental.meters.delete_rate', ['rental.meters.manage']);
        $add(['rental.meters.reconcile'], 'rental.meters.reconcile', ['rental.meters.manage']);
        $add(['rental.meters.readings.store'], 'rental.meters.save_readings', ['rental.meters.entry']);

        // Document vault
        $add(['core.vault.create', 'core.vault.store'], 'core.vault.add', ['core.vault.manage']);
        $add(['core.vault.edit', 'core.vault.update'], 'core.vault.edit', ['core.vault.manage']);
        $add(['core.vault.destroy'], 'core.vault.delete', ['core.vault.manage']);
        $add(['core.vault.version'], 'core.vault.upload', ['core.vault.manage']);
        $add(['core.vault.file'], 'core.vault.download', ['core.vault.view']);

        // Vendors, contracts, payables, recurring, expenses
        $add(['core.vendors.create', 'core.vendors.store'], 'core.vendors.add', ['core.vendors.manage']);
        $add(['core.vendors.edit', 'core.vendors.update'], 'core.vendors.edit', ['core.vendors.manage']);
        $add(['core.vendors.destroy'], 'core.vendors.delete', ['core.vendors.manage']);
        $add(['core.vendors.ledger'], 'core.vendors.ledger', ['core.vendors.manage']);
        $add(['core.contracts.create', 'core.contracts.store'], 'core.contracts.add', ['core.vendors.manage']);
        $add(['core.contracts.edit', 'core.contracts.update'], 'core.contracts.edit', ['core.vendors.manage']);
        $add(['core.contracts.destroy'], 'core.contracts.delete', ['core.vendors.manage']);
        $add(['core.contracts.file'], 'core.contracts.download', ['core.vendors.manage']);
        $add(['core.contracts.terminate'], 'core.contracts.terminate', ['core.vendors.manage']);
        $add(['core.contracts.reactivate'], 'core.contracts.reactivate', ['core.vendors.manage']);
        $add(['core.payables.create', 'core.payables.store'], 'core.payables.add', ['core.vendors.manage']);
        $add(['core.payables.edit', 'core.payables.update'], 'core.payables.edit', ['core.vendors.manage']);
        $add(['core.payables.cancel'], 'core.payables.cancel', ['core.vendors.manage']);
        $add(['core.recurring.create', 'core.recurring.store'], 'core.recurring.add', ['core.expenses.approve']);
        $add(['core.recurring.edit', 'core.recurring.update'], 'core.recurring.edit', ['core.expenses.approve']);
        $add(['core.recurring.destroy'], 'core.recurring.delete', ['core.expenses.approve']);
        $add(['core.recurring.run'], 'core.recurring.run', ['core.expenses.approve']);
        $add(['core.recurring.toggle'], 'core.recurring.pause', ['core.expenses.approve']);
        $add(['core.expenses.edit', 'core.expenses.update'], 'core.expenses.edit', ['core.expenses.create']);
        $add(['core.expenses.reject'], 'core.expenses.reject', ['core.expenses.approve']);
        $add(['core.expenses.cancel'], 'core.expenses.cancel', ['core.expenses.create', 'core.expenses.approve']);
        $add(['core.expenses.categories.index'], 'core.expenses.categories', ['core.expenses.approve']);
        $add(['core.expenses.categories.store'], 'core.expenses.add_category', ['core.expenses.approve']);
        $add(['core.expenses.categories.update'], 'core.expenses.toggle_category', ['core.expenses.approve']);
        $add(['core.expenses.receipt'], 'core.expenses.receipt', ['core.expenses.view']);

        // Purchasing, approvals, petty cash
        $add(['core.purchasing.create', 'core.purchasing.store'], 'core.purchasing.add', ['core.purchasing.manage']);
        $add(['core.purchasing.edit', 'core.purchasing.update'], 'core.purchasing.edit', ['core.purchasing.manage']);
        $add(['core.purchasing.destroy'], 'core.purchasing.delete', ['core.purchasing.manage']);
        $add(['core.purchasing.submit'], 'core.purchasing.submit', ['core.purchasing.manage']);
        $add(['core.purchasing.cancel'], 'core.purchasing.cancel', ['core.purchasing.manage']);
        $add(['core.purchasing.receive'], 'core.purchasing.receive', ['core.inventory.receive', 'core.inventory.manage']);
        $add(['core.purchasing.close'], 'core.purchasing.close', ['core.inventory.receive', 'core.inventory.manage']);
        $add(['core.approvals.unapprove'], 'core.approvals.unapprove', self::APPROVAL_INBOX_SOURCES);
        $add(['core.pettycash.store'], 'core.pettycash.open', ['core.pettycash.manage']);
        $add(['core.pettycash.replenish'], 'core.pettycash.replenish', ['core.pettycash.manage']);
        $add(['core.pettycash.return'], 'core.pettycash.return', ['core.pettycash.manage']);
        $add(['core.pettycash.toggle'], 'core.pettycash.toggle', ['core.pettycash.manage']);

        // Inventory
        $add(['core.inventory.items.store'], 'core.inventory.add_item', ['core.inventory.manage']);
        $add(['core.inventory.items.update'], 'core.inventory.edit', ['core.inventory.manage']);
        $add(['core.inventory.items.destroy'], 'core.inventory.delete', ['core.inventory.manage']);
        $add(['core.inventory.stores.store'], 'core.inventory.add_store', ['core.inventory.manage']);
        $add(['core.inventory.stores.update'], 'core.inventory.edit_store', ['core.inventory.manage']);
        $add(['core.inventory.items.card'], 'core.inventory.card', ['core.inventory.manage']);
        $add(['core.ledger.cheques.update'], 'core.ledger.edit_cheque', ['core.ledger.manage']);
        $add(['admin.users.buildings'], 'core.users.building_access', ['core.users.manage']);

        // Staff and payroll
        $add(['core.staff.create', 'core.staff.store'], 'core.staff.add', ['core.staff.manage']);
        $add(['core.staff.export'], 'core.staff.export', ['core.staff.manage']);
        $add(['core.staff.import.show', 'core.staff.import.template', 'core.staff.import.preview', 'core.staff.import.commit'], 'core.staff.import', ['core.staff.manage']);
        $add(['core.staff.edit', 'core.staff.update'], 'core.staff.edit', ['core.staff.manage']);
        $add(['core.staff.destroy'], 'core.staff.delete', ['core.staff.manage']);
        $add(['core.staff.attendance.save'], 'core.staff.save_attendance', ['core.staff.manage']);
        $add(['core.staff.payroll.store'], 'core.payroll.create', ['core.payroll.manage']);
        $add(['core.staff.payroll.lines.update'], 'core.payroll.edit_line', ['core.payroll.manage']);
        $add(['core.staff.payroll.lines.pay'], 'core.payroll.pay', ['core.payroll.manage']);
        $add(['core.staff.payroll.destroy'], 'core.payroll.delete', ['core.payroll.manage']);
        $add(['core.staff.payroll.bonus'], 'core.payroll.bonus', ['core.payroll.manage']);
        $add(['core.staff.payroll.finalize'], 'core.payroll.finalize', ['core.payroll.manage']);
        $add(['core.staff.payroll.recalculate'], 'core.payroll.recalculate', ['core.payroll.manage']);
        $add(['core.staff.payroll.reopen'], 'core.payroll.reopen', ['core.payroll.manage']);
        $add(['core.staff.advances.store'], 'core.payroll.add_advance', ['core.payroll.manage']);
        $add(['core.staff.advances.cancel'], 'core.payroll.cancel_advance', ['core.payroll.manage']);

        // Accounting
        $add(['core.ledger.chart.store'], 'core.ledger.add_account', ['core.ledger.manage']);
        $add(['core.ledger.chart.update'], 'core.ledger.edit', ['core.ledger.manage']);
        $add(['core.ledger.chart.destroy'], 'core.ledger.delete', ['core.ledger.manage']);
        $add(['core.ledger.create', 'core.ledger.store'], 'core.ledger.new_entry', ['core.ledger.manage']);
        $add(['core.ledger.reverse'], 'core.ledger.reverse', ['core.ledger.manage']);
        $add(['core.ledger.transfer', 'core.ledger.transfer.store'], 'core.ledger.transfer', ['core.ledger.manage']);
        $add(['core.ledger.opening', 'core.ledger.opening.store'], 'core.ledger.opening', ['core.ledger.manage']);
        $add(['core.ledger.cheques.store'], 'core.ledger.add_cheque', ['core.ledger.manage']);
        $add(['core.ledger.cheques.deposit'], 'core.ledger.cheque_deposit', ['core.ledger.manage']);
        $add(['core.ledger.cheques.clear'], 'core.ledger.cheque_clear', ['core.ledger.manage']);
        $add(['core.ledger.cheques.bounce'], 'core.ledger.cheque_bounce', ['core.ledger.manage']);
        $add(['core.ledger.cheques.cancel'], 'core.ledger.cheque_cancel', ['core.ledger.manage']);
        $add(['core.ledger.banks.store', 'core.ledger.banks.update'], 'core.ledger.bank_account', ['core.ledger.manage']);
        $add(['core.ledger.banks.start'], 'core.ledger.start_reconciliation', ['core.ledger.manage']);
        $add(['core.ledger.banks.save'], 'core.ledger.save_reconciliation', ['core.ledger.manage']);
        $add(['core.ledger.banks.finalize'], 'core.ledger.finalize_reconciliation', ['core.ledger.manage']);
        $add(['core.ledger.banks.discard'], 'core.ledger.discard_reconciliation', ['core.ledger.manage']);
        $add(['core.ledger.banks.reconcile'], 'core.ledger.continue_reconciliation', ['core.ledger.manage']);
        $add(['core.ledger.banks.history'], 'core.ledger.reconciliation_history', ['core.ledger.manage']);
        $add(['core.budget.edit', 'core.budget.save'], 'core.budget.plan', ['core.budget.manage']);
        $add(['core.budget.copy'], 'core.budget.copy', ['core.budget.manage']);

        // Investors, reports
        $add(['core.investors.create', 'core.investors.store'], 'core.investors.add', ['core.investors.manage']);
        $add(['core.investors.edit', 'core.investors.update'], 'core.investors.edit', ['core.investors.manage']);
        $add(['core.investors.destroy'], 'core.investors.delete', ['core.investors.manage']);
        $add(['core.investors.statement'], 'core.investors.statement', ['core.investors.manage']);
        $add(['core.investors.mail'], 'core.investors.send_mail', ['core.investors.manage']);
        $add(['core.reports.export'], 'core.reports.export', ['core.reports.view']);
        // Administration
        $add(['admin.users.store'], 'core.users.add', ['core.users.manage']);
        $add(['admin.users.update', 'admin.users.details', 'admin.users.category'], 'core.users.edit', ['core.users.manage']);
        $add(['admin.users.permissions', 'admin.users.permissions.update'], 'core.users.permissions', ['core.users.manage']);
        $add(['admin.roles.store'], 'core.roles.add', ['core.roles.manage']);
        $add(['admin.roles.update'], 'core.roles.edit', ['core.roles.manage']);
        $add(['admin.roles.destroy'], 'core.roles.delete', ['core.roles.manage']);
        $add(['admin.roles.reset'], 'core.roles.reset', ['core.roles.manage']);
        $add(['admin.master-data.store', 'admin.master-data.charges.store', 'admin.master-data.expenses.store'], 'core.settings.add_master_data', ['core.settings.manage']);
        $add(['admin.master-data.update'], 'core.settings.edit_master_data', ['core.settings.manage']);
        $add(['admin.master-data.charges.update', 'admin.master-data.expenses.update'], 'core.settings.edit_master_data', ['core.settings.manage']);
        $add(['admin.master-data.destroy'], 'core.settings.delete_master_data', ['core.settings.manage']);
        $add(['admin.organization.update'], 'core.settings.save_organization', ['core.settings.manage']);

        // Construction projects
        $add(['construction.projects.create', 'construction.projects.store'], 'construction.projects.add', ['construction.projects.manage']);
        $add(['construction.projects.edit', 'construction.projects.update'], 'construction.projects.edit', ['construction.projects.manage']);
        $add(['construction.projects.status'], 'construction.projects.change_status', ['construction.projects.manage']);
        $add(['construction.projects.approvals.store'], 'construction.projects.add_approval', ['construction.projects.manage']);
        $add(['construction.projects.approvals.update'], 'construction.projects.edit_approval', ['construction.projects.manage']);
        $add(['construction.projects.approvals.destroy'], 'construction.projects.delete_approval', ['construction.projects.manage']);
        $add(['construction.projects.stakeholders.store'], 'construction.projects.add_party', ['construction.projects.manage']);
        $add(['construction.projects.stakeholders.destroy'], 'construction.projects.delete_party', ['construction.projects.manage']);
        $add(['construction.projects.phases.store'], 'construction.schedule.add_phase', ['construction.projects.manage']);
        $add(['construction.projects.phases.update'], 'construction.schedule.edit', ['construction.projects.manage']);
        $add(['construction.projects.phases.destroy'], 'construction.schedule.delete', ['construction.projects.manage']);
        $add(['construction.projects.tasks.store'], 'construction.schedule.add_task', ['construction.projects.manage']);
        $add(['construction.projects.tasks.update'], 'construction.schedule.edit', ['construction.projects.manage']);
        $add(['construction.projects.tasks.destroy'], 'construction.schedule.delete', ['construction.projects.manage']);

        // BOQ and construction budget
        $add(['construction.projects.boq.items.store'], 'construction.boq.add', ['construction.boq.manage']);
        $add(['construction.projects.boq.items.update'], 'construction.boq.edit', ['construction.boq.manage']);
        $add(['construction.projects.boq.items.destroy'], 'construction.boq.delete', ['construction.boq.manage']);
        $add(['construction.projects.boq.export'], 'construction.boq.export', ['construction.boq.manage']);
        $add(['construction.projects.boq.import', 'construction.projects.boq.import.preview', 'construction.projects.boq.import.commit'], 'construction.boq.import', ['construction.boq.manage']);
        $add(['construction.projects.boq.template'], 'construction.boq.template', ['construction.boq.manage']);
        $add(['construction.projects.boq.revise'], 'construction.boq.revise', ['construction.boq.manage']);
        $add(['construction.projects.budget.build'], 'construction.budget.build', ['construction.boq.manage']);
        $add(['construction.projects.budget.manual'], 'construction.budget.manual', ['construction.boq.manage']);
        $add(['construction.projects.budget.transfer'], 'construction.budget.transfer', ['construction.boq.manage']);
        $add(['construction.projects.budget.submit'], 'construction.budget.submit', ['construction.boq.manage']);
        $add(['construction.projects.budget.reopen'], 'construction.budget.reopen', ['construction.budget.approve']);
        $add(['construction.projects.budget.decide'], 'construction.budget.decide_transfer', ['construction.budget.approve']);

        // Materials
        $add(['construction.projects.materials.requisitions.create', 'construction.projects.materials.requisitions.store'], 'construction.materials.add', ['construction.materials.manage']);
        $add(['construction.projects.materials.requisitions.edit', 'construction.projects.materials.requisitions.update'], 'construction.materials.edit', ['construction.materials.manage']);
        $add(['construction.projects.materials.requisitions.submit'], 'construction.materials.submit', ['construction.materials.manage']);
        $add(['construction.projects.materials.requisitions.cancel'], 'construction.materials.cancel', ['construction.materials.manage']);
        $add(['construction.projects.materials.requisitions.decide'], 'construction.materials.decide', ['construction.projects.manage']);
        $add(['construction.projects.materials.requisitions.close'], 'construction.materials.close', ['construction.projects.manage']);
        $add(['construction.projects.materials.issue', 'construction.projects.materials.issue.store'], 'construction.materials.issue', ['construction.materials.manage']);
        $add(['construction.projects.materials.receive', 'construction.projects.materials.receive.store'], 'construction.materials.receive', ['construction.materials.manage']);
        $add(['construction.projects.materials.quotations.store'], 'construction.materials.add_quote', ['core.purchasing.manage']);
        $add(['construction.projects.materials.quotations.select'], 'construction.materials.choose_quote', ['core.purchasing.manage']);
        $add(['construction.projects.materials.quotations.destroy'], 'construction.materials.remove_quote', ['core.purchasing.manage']);
        $add(['construction.projects.materials.quotations.order'], 'construction.materials.make_order', ['core.purchasing.manage']);

        // Work orders
        $add(['construction.projects.workorders.create', 'construction.projects.workorders.store'], 'construction.workorders.add', ['construction.workorders.manage']);
        $add(['construction.projects.workorders.edit', 'construction.projects.workorders.update'], 'construction.workorders.edit', ['construction.workorders.manage']);
        $add(['construction.projects.workorders.submit'], 'construction.workorders.submit', ['construction.workorders.manage']);
        $add(['construction.projects.workorders.decide'], 'construction.workorders.decide', ['construction.projects.manage']);
        $add(['construction.projects.workorders.complete'], 'construction.workorders.complete', ['construction.workorders.manage']);
        $add(['construction.projects.workorders.cancel'], 'construction.workorders.cancel', ['construction.workorders.manage']);
        $add(['construction.projects.workorders.retention'], 'construction.workorders.release_retention', ['construction.workorders.manage']);
        $add(['construction.projects.workorders.bills.store'], 'construction.workorders.new_bill', ['construction.workorders.manage']);
        $add(['construction.projects.workorders.bills.update'], 'construction.workorders.edit_bill', ['construction.workorders.manage']);
        $add(['construction.projects.workorders.bills.submit'], 'construction.workorders.submit_bill', ['construction.workorders.manage']);
        $add(['construction.projects.workorders.bills.cancel'], 'construction.workorders.cancel_bill', ['construction.workorders.manage']);
        $add(['construction.projects.workorders.bills.decide'], 'construction.workorders.decide_bill', ['construction.rabills.approve']);
        $add(['construction.projects.workorders.measurements.store'], 'construction.workorders.measure', ['construction.measurements.record']);
        $add(['construction.projects.workorders.measurements.destroy'], 'construction.workorders.delete_measurement', ['construction.measurements.record']);
        $add(['construction.projects.workorders.measurements.certify'], 'construction.workorders.certify', ['construction.measurements.certify']);

        // Labour, site reports, quality, control, handover
        $add(['construction.projects.labour.workers.store'], 'construction.labour.add', ['construction.labour.manage']);
        $add(['construction.projects.labour.workers.update'], 'construction.labour.edit', ['construction.labour.manage']);
        $add(['construction.projects.labour.attendance'], 'construction.labour.attendance', ['construction.labour.manage']);
        $add(['construction.projects.labour.pay', 'construction.projects.labour.payments.store'], 'construction.labour.payment_sheet', ['construction.labour.manage']);
        $add(['construction.projects.labour.payments.pay'], 'construction.labour.pay', ['construction.labour.manage']);
        $add(['construction.projects.labour.payments.cancel'], 'construction.labour.cancel_payment', ['construction.labour.manage']);
        $add(['construction.projects.site-reports.create', 'construction.projects.site-reports.store'], 'construction.sitereport.add', ['construction.sitereport.fill']);
        $add(['construction.projects.site-reports.update'], 'construction.sitereport.save', ['construction.sitereport.fill']);
        $add(['construction.projects.site-reports.submit'], 'construction.sitereport.submit', ['construction.sitereport.fill']);
        $add(['construction.projects.site-reports.photos.store'], 'construction.sitereport.add_photo', ['construction.sitereport.fill']);
        $add(['construction.projects.site-reports.photos.destroy'], 'construction.sitereport.delete_photo', ['construction.sitereport.fill']);
        $add(['construction.projects.quality.inspections.store'], 'construction.quality.add_inspection', ['construction.quality.manage']);
        $add(['construction.projects.quality.inspections.update'], 'construction.quality.edit_inspection', ['construction.quality.manage']);
        $add(['construction.projects.quality.inspections.approve'], 'construction.quality.approve_inspection', ['construction.quality.manage']);
        $add(['construction.projects.quality.inspections.cancel'], 'construction.quality.cancel_inspection', ['construction.quality.manage']);
        $add(['construction.projects.quality.inspections.complete'], 'construction.quality.record_inspection', ['construction.quality.manage']);
        $add(['construction.projects.quality.tests.store'], 'construction.quality.add_test', ['construction.quality.manage']);
        $add(['construction.projects.quality.tests.result'], 'construction.quality.test_result', ['construction.quality.manage']);
        $add(['construction.projects.quality.ncr.store'], 'construction.quality.add_ncr', ['construction.quality.manage']);
        $add(['construction.projects.quality.ncr.update'], 'construction.quality.update_ncr', ['construction.quality.manage']);
        $add(['construction.projects.quality.incidents.store'], 'construction.quality.add_incident', ['construction.quality.manage']);
        $add(['construction.projects.quality.snags.store'], 'construction.quality.add_snag', ['construction.quality.manage']);
        $add(['construction.projects.quality.snags.update'], 'construction.quality.update_snag', ['construction.quality.manage']);
        $add(['construction.projects.control.equipment.store', 'construction.projects.control.equipment.update'], 'construction.planning.add_equipment', ['construction.planning.manage']);
        $add(['construction.projects.control.equipment.usage'], 'construction.planning.log_usage', ['construction.planning.manage']);
        $add(['construction.projects.control.equipment.settle'], 'construction.planning.settle_rent', ['construction.planning.manage']);
        $add(['construction.projects.control.vo.store'], 'construction.planning.add_vo', ['construction.planning.manage']);
        $add(['construction.projects.control.vo.decide'], 'construction.planning.decide_vo', ['construction.planning.manage']);
        $add(['construction.projects.control.rfi.store'], 'construction.planning.add_rfi', ['construction.planning.manage']);
        $add(['construction.projects.control.rfi.answer'], 'construction.planning.answer_rfi', ['construction.planning.manage']);
        $add(['construction.projects.control.meetings.store'], 'construction.planning.add_meeting', ['construction.planning.manage']);
        $add(['construction.projects.control.risks.store'], 'construction.planning.add_risk', ['construction.planning.manage']);
        $add(['construction.projects.control.risks.update'], 'construction.planning.update_risk', ['construction.planning.manage']);
        $add(['construction.projects.control.funding.store'], 'construction.planning.add_funding', ['construction.planning.manage']);
        $add(['construction.projects.control.cashflow.store'], 'construction.planning.save_cashflow', ['construction.planning.manage']);

        return $m;
    }

    /** Permission required by the current request, if that request belongs to a button. */
    public static function forRequest(Request $request): ?array
    {
        $name = $request->route()?->getName();
        if (! $name) {
            return null;
        }

        if (in_array($name, ['attachments.store', 'attachments.file', 'attachments.download'], true)) {
            $owner = (string) $request->route('owner');
            $prefix = match ($owner) {
                'property' => 'core.properties',
                'building' => 'rental.buildings',
                'unit' => 'rental.units',
                'tenant' => 'rental.tenants',
                default => null,
            };
            if (! $prefix) {
                return null;
            }
            $sources = match ($owner) {
                'property' => ['core.properties.view', 'core.properties.manage', 'core.properties.add_land', 'core.properties.add_vehicle', 'core.properties.add_other', 'core.properties.add_building'],
                'building' => ['rental.buildings.view', 'core.properties.view', 'rental.buildings.manage', 'core.properties.add_building'],
                'unit' => ['rental.units.view', 'core.properties.units', 'rental.units.manage'],
                default => ['rental.tenants.view', 'rental.tenants.manage'],
            };

            return [$prefix.($name === 'attachments.store' ? '.document_upload' : '.document_download'), $sources];
        }

        if (($name === 'rental.leases.create' && $request->filled('renew')) || ($name === 'rental.leases.store' && $request->filled('parent_lease_id'))) {
            return ['rental.leases.renew', ['rental.leases.manage']];
        }

        if ($name === 'core.inventory.documents.create' || $name === 'core.inventory.documents.store') {
            return match ((string) $request->route('type')) {
                'receipt' => ['core.inventory.receive', ['core.inventory.receive', 'core.inventory.manage']],
                'issue' => ['core.inventory.issue', ['core.inventory.issue', 'core.inventory.manage']],
                'transfer' => ['core.inventory.transfer', ['core.inventory.manage']],
                'adjustment' => ['core.inventory.adjustment', ['core.inventory.manage']],
                default => null,
            };
        }

        if ($name === 'admin.users.update') {
            $target = $request->route('user');
            if (! $target instanceof \App\Models\User && $target !== null && is_numeric($target)) {
                $target = \App\Models\User::query()->find($target);
            }
            if ($target instanceof \App\Models\User) {
                $current = $target->getRoleNames()->map(fn ($r) => (string) $r)->all();
                $roles = $request->has('roles') ? array_map('strval', (array) $request->input('roles', [])) : $current;
                sort($roles);
                sort($current);
                $rolesChanged = $roles !== $current;
                $activeChanged = $request->has('is_active') && $request->boolean('is_active') !== (bool) $target->is_active;

                if ($rolesChanged && ! $activeChanged) {
                    return ['core.users.change_roles', ['core.users.manage']];
                }
                if ($activeChanged && ! $rolesChanged) {
                    return ['core.users.toggle_active', ['core.users.manage']];
                }
                if ($rolesChanged && $activeChanged) {
                    return ['core.users.change_roles', ['core.users.manage'], ['core.users.toggle_active']];
                }
            }

            return ['core.users.edit', ['core.users.manage']];
        }

        if ($name === 'core.approvals.decide') {
            $reject = ! $request->boolean('approve');

            return [$reject ? 'core.approvals.reject' : 'core.approvals.approve', self::APPROVAL_INBOX_SOURCES];
        }

        return self::routes()[$name] ?? null;
    }

    /** Permissions that let a person open the approvals inbox and send a decision there. */
    public const APPROVAL_INBOX_SOURCES = [
        'core.approvals.decide',
        'core.expenses.approve',
        'construction.projects.manage',
        'construction.budget.approve',
        'core.requisitions.dept',
        'core.requisitions.admin',
        'core.requisitions.mgmt',
    ];

    /**
     * A permission given directly to the user carries the button permissions that started from it,
     * including permissions given after the button migration ran. A user-wise deny still wins.
     */
    public static function inheritedFromDirectPermission($user, string $permission): bool
    {
        if (! method_exists($user, 'getDirectPermissions')) {
            return false;
        }

        $sources = self::grants()[$permission] ?? null;
        if (! $sources) {
            return false;
        }

        if (method_exists($user, 'permissionOverrides')
            && $user->permissionOverrides->firstWhere('permission', $permission)?->effect === 'deny') {
            return false;
        }

        $direct = $user->getDirectPermissions()->pluck('name')->all();
        $deniedSources = method_exists($user, 'permissionOverrides')
            ? $user->permissionOverrides->where('effect', 'deny')->pluck('permission')->all()
            : [];

        return (bool) array_intersect(array_diff($sources, $deniedSources), $direct);
    }

    /** Approval buttons that a named approval person may use even without a role permission. */
    public const APPROVAL_BUTTONS = [
        'core.approvals.approve',
        'core.approvals.reject',
        'core.approvals.unapprove',
        'construction.materials.decide',
        'construction.materials.close',
        'construction.workorders.decide',
        'construction.workorders.decide_bill',
        'construction.budget.decide_transfer',
        'construction.budget.reopen',
    ];

    public static function approvalPersonMay($user, string $permission): bool
    {
        if (! in_array($permission, self::APPROVAL_BUTTONS, true) || ! method_exists($user, 'permissionOverrides')) {
            return false;
        }

        if ($user->permissionOverrides->firstWhere('permission', $permission)?->effect === 'deny') {
            return false;
        }

        return in_array((int) $user->id, app(\Modules\Core\Services\ApprovalService::class)->allApprovalPersonIds(), true);
    }

    /** @return array<string, list<string>> button permission => source permissions */
    public static function grants(): array
    {
        $grants = [];
        foreach (self::routes() as [$permission, $sources]) {
            $grants[$permission] = array_values(array_unique(array_merge($grants[$permission] ?? [], $sources)));
        }

        foreach ([
            'core.properties.open_building' => ['rental.buildings.view'],
            'core.properties.document_upload' => ['core.properties.manage', 'core.properties.add_land', 'core.properties.add_vehicle', 'core.properties.add_other'],
            'rental.buildings.units' => ['rental.units.view'],
            'rental.buildings.document_download' => ['rental.buildings.view', 'core.properties.view'],
            'rental.buildings.document_upload' => ['rental.buildings.manage', 'core.properties.add_building'],
            'rental.units.documents' => ['rental.units.view', 'core.properties.units'],
            'rental.units.building' => ['rental.buildings.view'],
            'rental.units.document_download' => ['rental.units.view', 'core.properties.units'],
            'rental.units.document_upload' => ['rental.units.manage'],
            'rental.tenants.documents' => ['rental.tenants.view'],
            'rental.tenants.whatsapp' => ['rental.tenants.view'],
            'rental.tenants.complaints' => ['rental.complaints.view'],
            'rental.tenants.document_download' => ['rental.tenants.view'],
            'rental.tenants.document_upload' => ['rental.tenants.manage'],
            'rental.leases.renew' => ['rental.leases.manage'],
            'rental.bills.print' => ['rental.bills.view'],
            'rental.bills.whatsapp' => ['rental.bills.view'],
            'rental.payments.print' => ['rental.payments.view'],
            'rental.due.whatsapp' => ['rental.due.view'],
            'rental.due.print' => ['rental.due.view'],
            'rental.reports.print' => ['rental.reports.view'],
            'rental.messages.whatsapp' => ['rental.messages.view'],
            'core.ledger.print' => ['core.ledger.view'],
            'core.purchasing.print' => ['core.purchasing.manage'],
            'core.payroll.print' => ['core.payroll.manage'],
            'core.inventory.print' => ['core.inventory.manage'],
            'core.investors.print' => ['core.investors.manage', 'core.investors.portal'],
            'core.approvals.approve' => self::APPROVAL_INBOX_SOURCES,
            'core.approvals.reject' => self::APPROVAL_INBOX_SOURCES,
            'construction.projects.open_schedule' => ['construction.projects.view'],
            'construction.workorders.open_ledger' => ['construction.workorders.view'],
            'core.users.change_roles' => ['core.users.manage'],
            'core.users.toggle_active' => ['core.users.manage'],
            'core.inventory.transfer' => ['core.inventory.manage'],
            'core.inventory.adjustment' => ['core.inventory.manage'],
            'core.ledger.reconciliation_history' => ['core.ledger.manage'],
            'core.vendors.open_contracts' => ['core.vendors.manage'],
            'core.contracts.open_vendors' => ['core.vendors.manage'],
        ] as $permission => $sources) {
            $grants[$permission] = array_values(array_unique(array_merge($grants[$permission] ?? [], $sources)));
        }

        return $grants;
    }
}
