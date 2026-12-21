<?php

namespace Modules\Core\Support;

/**
 * Single source of truth for permissions and role -> permission mapping.
 * Permission names are "<module>.<resource>.<action>".
 * Re-run:  php artisan db:seed --class="Modules\Core\Database\Seeders\RolePermissionSeeder"
 * after changing this file (safe to run many times).
 */
class PermissionCatalog
{
    /** @return array<string, list<string>> module => permission suffixes */
    public static function permissions(): array
    {
        return [
            'core' => [
                'users.manage', 'roles.manage', 'settings.manage', 'audit.view',
                'reports.view',
                'expenses.view', 'expenses.create', 'expenses.approve',
                'vendors.manage', 'pettycash.manage',
                'inventory.manage', 'inventory.receive', 'inventory.issue', 'inventory.count',
                'staff.manage', 'payroll.manage', 'documents.manage',
                'purchasing.manage', 'approvals.decide',
                'requisitions.dept', 'requisitions.admin', 'requisitions.mgmt',
                'attendance.self',
                'ledger.view', 'ledger.manage', 'ledger.close', 'ledger.reopen',
                'budget.view', 'budget.manage',
                'investors.manage', 'investors.portal',
                'vault.view', 'vault.manage',
                'properties.view', 'properties.manage',
                'properties.add_building', 'properties.add_land', 'properties.add_vehicle', 'properties.add_other',
            ],
            'rental' => [
                'buildings.view', 'buildings.manage',
                'units.view', 'units.manage',
                'tenants.view', 'tenants.manage',
                'leases.view', 'leases.manage',
                'bills.view', 'bills.generate',
                'payments.view', 'payments.receive', 'payments.reverse',
                'due.view',
                'income.view', 'income.manage',
                'checklist.view', 'checklist.fill', 'checklist.review', 'checklist.templates',
                'complaints.view', 'complaints.create', 'complaints.manage',
                'meters.entry', 'meters.manage',
                'assets.view', 'assets.manage', 'maintenance.log',
                'messages.view', 'messages.send', 'notices.view', 'notices.manage',
                'reports.view',
            ],
            'construction' => [
                'projects.view', 'projects.manage',
                'boq.manage',
                'budget.view', 'budget.approve',
                'materials.view', 'materials.manage',
                'workorders.view', 'workorders.manage', 'measurements.record', 'measurements.certify', 'rabills.approve',
                'labour.view', 'labour.manage',
                'sitereport.fill', 'sitereport.review',
                'quality.manage',
                'planning.manage',
                'handover.perform',
                'reports.view',
            ],
        ];
    }

    /** @return list<string> every permission (full names) */
    public static function all(): array
    {
        $all = [];
        foreach (self::permissions() as $module => $list) {
            foreach ($list as $perm) {
                $all[] = "$module.$perm";
            }
        }

        return $all;
    }

    /**
     * The permissions laid out for the admin screens: module -> resource -> actions.
     * Only modules that are switched on are shown ("core" is always on).
     *
     * @return list<array{module: string, resources: list<array{resource: string, permissions: list<array{name: string, action: string}>}>}>
     */
    public static function matrix(): array
    {
        $enabled = ['core' => true, ...config('cpms.modules', [])];
        $out = [];

        foreach (self::permissions() as $module => $list) {
            if (empty($enabled[$module])) {
                continue;
            }

            $resources = [];
            foreach ($list as $suffix) {
                $dot = strrpos($suffix, '.');
                $resources[substr($suffix, 0, $dot)][] = ['name' => "$module.$suffix", 'action' => substr($suffix, $dot + 1)];
            }

            $out[] = [
                'module' => $module,
                'resources' => array_map(fn ($resource, $permissions) => compact('resource', 'permissions'), array_keys($resources), array_values($resources)),
            ];
        }

        return $out;
    }

    /** @return list<string> */
    private static function module(string $module, ?array $only = null): array
    {
        $list = self::permissions()[$module];
        $list = $only === null ? $list : array_values(array_intersect($list, $only));

        return array_map(fn ($p) => "$module.$p", $list);
    }

    /** @return array<string, list<string>> role => full permission names */
    public static function roles(): array
    {
        $coreAdmin = ['users.manage', 'roles.manage', 'settings.manage', 'ledger.reopen', 'investors.portal'];   // only the owner opens a closed month again

        return [
            'owner' => self::all(),

            'general_manager' => array_merge(
                self::module('core', array_values(array_diff(self::permissions()['core'], $coreAdmin))),
                self::module('rental'),
                self::module('construction'),
            ),

            'accountant' => array_merge(
                self::module('core', ['reports.view', 'audit.view', 'expenses.view', 'expenses.create', 'expenses.approve', 'vendors.manage', 'pettycash.manage', 'staff.manage', 'payroll.manage', 'purchasing.manage', 'approvals.decide', 'requisitions.admin', 'requisitions.mgmt', 'ledger.view', 'ledger.manage', 'ledger.close', 'budget.view', 'vault.view', 'properties.view']),
                self::module('rental', ['leases.view', 'bills.view', 'bills.generate', 'payments.view', 'payments.receive', 'payments.reverse', 'due.view', 'income.view', 'income.manage', 'reports.view', 'messages.view']),
                self::module('construction', ['budget.view', 'materials.view', 'workorders.view', 'labour.view', 'reports.view']),
            ),

            'building_manager' => array_merge(
                self::module('core', ['expenses.view', 'expenses.create', 'pettycash.manage', 'inventory.manage', 'inventory.receive', 'inventory.issue', 'inventory.count', 'staff.manage', 'purchasing.manage', 'requisitions.dept', 'attendance.self', 'budget.view', 'vault.view', 'vault.manage', 'properties.view', 'properties.manage', 'properties.add_building', 'properties.add_land', 'properties.add_vehicle', 'properties.add_other']),
                self::module('rental', [
                    'buildings.view', 'units.view', 'tenants.view', 'tenants.manage', 'leases.view', 'leases.manage',
                    'bills.view', 'bills.generate', 'payments.view', 'payments.receive', 'due.view', 'income.view', 'income.manage',
                    'checklist.view', 'checklist.fill', 'checklist.review', 'checklist.templates',
                    'complaints.view', 'complaints.create', 'complaints.manage', 'meters.entry', 'meters.manage',
                    'assets.view', 'assets.manage', 'maintenance.log', 'reports.view',
                    'messages.view', 'messages.send', 'notices.view', 'notices.manage',
                ]),
            ),

            'caretaker' => array_merge(
                self::module('core', ['expenses.view', 'expenses.create', 'attendance.self']),
                self::module('rental', [
                    'units.view', 'tenants.view', 'leases.view', 'bills.view', 'payments.view', 'payments.receive',
                    'checklist.view', 'checklist.fill', 'complaints.view', 'complaints.create', 'meters.entry',
                    'assets.view', 'maintenance.log', 'notices.view',
                ]),
            ),

            'guard' => array_merge(self::module('core', ['attendance.self']), self::module('rental', ['checklist.view', 'checklist.fill'])),
            'cleaner' => array_merge(self::module('core', ['attendance.self']), self::module('rental', ['checklist.view', 'checklist.fill'])),

            'project_manager' => array_merge(
                self::module('core', ['expenses.view', 'expenses.create', 'vendors.manage', 'inventory.manage', 'inventory.receive', 'inventory.issue', 'inventory.count', 'purchasing.manage', 'requisitions.dept', 'documents.manage', 'vault.view', 'vault.manage', 'properties.view', 'properties.manage', 'properties.add_building', 'properties.add_land', 'properties.add_vehicle', 'properties.add_other', 'reports.view']),
                // the budget is approved by the top, not by the person who spends it
                self::module('construction', array_values(array_diff(self::permissions()['construction'], ['budget.approve']))),
            ),

            'site_engineer' => array_merge(
                self::module('core', ['inventory.manage', 'inventory.issue', 'inventory.count']),
                self::module('construction', ['projects.view', 'materials.view', 'materials.manage', 'workorders.view', 'measurements.record', 'measurements.certify', 'labour.view', 'labour.manage', 'sitereport.fill', 'quality.manage', 'planning.manage', 'reports.view']),
            ),

            'store_keeper' => array_merge(
                self::module('core', ['inventory.manage', 'inventory.receive', 'inventory.issue', 'inventory.count', 'purchasing.manage', 'requisitions.dept']),
                self::module('construction', ['projects.view', 'materials.view', 'materials.manage']),
            ),

            // a part-owner: sees only the statements of his own buildings, nothing else
            'investor' => self::module('core', ['investors.portal']),

            'foreman' => self::module('construction', ['projects.view', 'workorders.view', 'measurements.record', 'labour.view', 'labour.manage', 'sitereport.fill']),
        ];
    }
}
