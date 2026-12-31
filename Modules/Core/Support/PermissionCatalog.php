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
        $permissions = self::basePermissions();

        foreach (array_keys(ButtonPermissions::grants()) as $name) {
            [$module, $suffix] = explode('.', $name, 2);
            if (isset($permissions[$module]) && ! in_array($suffix, $permissions[$module], true)) {
                $permissions[$module][] = $suffix;
            }
        }

        return $permissions;
    }

    /** Dashboard page and each of its cards; every built-in role gets them so nobody loses the home page. */
    public const DASHBOARD = [
        'dashboard.view',
        'dashboard.summary_cards',
        'dashboard.trend_chart',
        'dashboard.occupancy',
        'dashboard.rent_collection',
        'dashboard.property_performance',
        'dashboard.maintenance',
        'dashboard.lease_expirations',
        'dashboard.notices',
        'dashboard.complaints',
        'dashboard.action_center',
        'dashboard.defaulters',
    ];

    /** @return array<string, list<string>> module => permission suffixes */
    private static function basePermissions(): array
    {
        return [
            'core' => [
                ...self::DASHBOARD,
                'users.manage', 'roles.manage', 'settings.manage', 'audit.view',
                'reports.view',
                'expenses.view', 'expenses.create', 'expenses.approve',
                'vendors.manage', 'pettycash.manage',
                'inventory.manage', 'inventory.receive', 'inventory.issue', 'inventory.count',
                'staff.manage', 'staff.import', 'staff.export', 'payroll.manage', 'documents.manage',
                'purchasing.manage', 'approvals.decide',
                'requisitions.dept', 'requisitions.admin', 'requisitions.mgmt',
                'attendance.self',
                'ledger.view', 'ledger.manage', 'ledger.close', 'ledger.reopen',
                'budget.view', 'budget.manage',
                'investors.manage', 'investors.portal',
                'vault.view', 'vault.manage',
                'properties.view', 'properties.manage',
                'properties.add_building', 'properties.add_land', 'properties.add_vehicle', 'properties.add_other',
                'properties.units',
                'properties.import_land', 'properties.export_land',
                'properties.import_vehicle', 'properties.export_vehicle',
                'properties.import_machine', 'properties.export_machine',
                'properties.edit', 'properties.delete', 'properties.open_building',
                'properties.document_download', 'properties.document_upload',
                'vault.edit', 'vault.delete', 'vault.download', 'vault.upload',
                'vendors.edit', 'vendors.delete',
                'contracts.edit', 'contracts.delete', 'contracts.download',
                'recurring.edit', 'recurring.delete',
                'investors.edit', 'investors.delete',
                'inventory.edit', 'inventory.delete',
                'ledger.edit', 'ledger.delete',
                'reports.export',
                'ledger.print',
                'purchasing.print',
                'payroll.print',
                'inventory.print',
            ],
            'rental' => [
                'buildings.view', 'buildings.manage', 'buildings.import', 'buildings.export',
                'buildings.edit', 'buildings.delete', 'buildings.add_floor', 'buildings.delete_floor', 'buildings.units',
                'buildings.document_download', 'buildings.document_upload',
                'units.view', 'units.manage', 'units.import', 'units.export',
                'units.edit', 'units.delete', 'units.documents', 'units.building',
                'units.document_download', 'units.document_upload',
                'tenants.view', 'tenants.manage', 'tenants.import', 'tenants.export',
                'tenants.edit', 'tenants.delete', 'tenants.documents', 'tenants.kyc_documents',
                'tenants.whatsapp', 'tenants.due', 'tenants.complaints',
                'tenants.document_download', 'tenants.document_upload',
                'tenants.kyc_upload', 'tenants.kyc_review', 'tenants.kyc_delete',
                'leases.view', 'leases.manage',
                'leases.add', 'leases.renewals', 'leases.activate', 'leases.renew', 'leases.terminate', 'leases.move_out',
                'bills.print', 'bills.whatsapp',
                'payments.print',
                'due.whatsapp', 'due.print',
                'reports.print',
                'notices.edit', 'notices.delete',
                'income.delete',
                'assets.edit', 'assets.delete',
                'messages.whatsapp',
                'bills.view', 'bills.generate', 'invoices.view',
                'payments.view', 'payments.receive', 'payments.reverse',
                'due.view',
                'income.view', 'income.manage',
                'checklist.view', 'checklist.fill', 'checklist.review', 'checklist.templates',
                'complaints.view', 'complaints.create', 'complaints.manage',
                'meters.entry', 'meters.manage',
                'assets.view', 'assets.manage', 'assets.import', 'assets.export', 'maintenance.log',
                'messages.view', 'messages.send', 'notices.view', 'notices.manage',
                'reports.view',
            ],
            'construction' => [
                'projects.view', 'projects.manage',
                'projects.edit', 'projects.delete',
                'boq.manage', 'boq.edit', 'boq.delete', 'boq.export',
                'schedule.edit', 'schedule.delete',
                'workorders.edit',
                'materials.edit',
                'labour.edit',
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

    /** Office roles that run the business, as opposed to field staff. */
    public const MANAGEMENT_ROLES = ['owner', 'general_manager', 'accountant', 'building_manager', 'project_manager', 'investor'];

    /** Field and site roles. */
    public const STAFF_ROLES = ['caretaker', 'guard', 'cleaner', 'site_engineer', 'store_keeper', 'foreman'];

    /**
     * Staff, Management or Customer, from the roles a login already has.
     *
     * @param  list<string>  $roles
     */
    public static function categoryOf(array $roles): string
    {
        $roles = array_values($roles);
        if (count($roles) === 1 && $roles[0] === 'customer_role') {
            return 'customer';
        }

        if (array_intersect($roles, self::MANAGEMENT_ROLES)) {
            return 'management';
        }

        return 'staff';
    }

    /** @return list<string> */
    public static function rolesForCategory(string $category, array $allRoles): array
    {
        if ($category === 'customer') {
            return in_array('customer_role', $allRoles, true) ? ['customer_role'] : [];
        }

        if ($category === 'management') {
            return array_values(array_intersect($allRoles, self::MANAGEMENT_ROLES));
        }

        $custom = array_values(array_diff($allRoles, [...self::MANAGEMENT_ROLES, ...self::STAFF_ROLES, 'customer_role', 'customer']));

        return array_values(array_unique([...array_values(array_intersect($allRoles, self::STAFF_ROLES)), ...$custom]));
    }

    /** @return array<string, list<string>> role => full permission names */
    public static function roles(): array
    {
        $roles = self::baseRoles();

        foreach ($roles as $role => $permissions) {
            if ($role === 'owner') {
                $roles[$role] = self::all();

                continue;
            }
            // A tenant keeps only the dashboard cards that show their own notices and complaints.
            if ($role !== 'customer_role') {
                $permissions = array_values(array_unique(array_merge(self::module('core', self::DASHBOARD), $permissions)));
            }
            foreach (ButtonPermissions::grants() as $button => $sources) {
                if (array_intersect($sources, $permissions) && ! in_array($button, $permissions, true)) {
                    $permissions[] = $button;
                }
            }
            $roles[$role] = $permissions;
        }

        return $roles;
    }

    /** @return array<string, list<string>> role => full permission names */
    private static function baseRoles(): array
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
                self::module('rental', ['leases.view', 'bills.view', 'invoices.view', 'bills.generate', 'payments.view', 'payments.receive', 'payments.reverse', 'due.view', 'income.view', 'income.manage', 'reports.view', 'messages.view']),
                self::module('construction', ['budget.view', 'materials.view', 'workorders.view', 'labour.view', 'reports.view']),
            ),

            'building_manager' => array_merge(
                self::module('core', ['expenses.view', 'expenses.create', 'pettycash.manage', 'inventory.manage', 'inventory.receive', 'inventory.issue', 'inventory.count', 'staff.manage', 'purchasing.manage', 'requisitions.dept', 'attendance.self', 'budget.view', 'vault.view', 'vault.manage', 'properties.view', 'properties.manage', 'properties.add_building', 'properties.add_land', 'properties.add_vehicle', 'properties.add_other', 'properties.units',
                    'properties.import_land', 'properties.export_land', 'properties.import_vehicle', 'properties.export_vehicle', 'properties.import_machine', 'properties.export_machine']),
                self::module('rental', [
                    'buildings.view', 'buildings.import', 'buildings.export', 'units.view', 'tenants.view', 'tenants.manage', 'tenants.import', 'tenants.export', 'leases.view', 'leases.manage',
                    'bills.view', 'invoices.view', 'bills.generate', 'payments.view', 'payments.receive', 'due.view', 'income.view', 'income.manage',
                    'checklist.view', 'checklist.fill', 'checklist.review', 'checklist.templates',
                    'complaints.view', 'complaints.create', 'complaints.manage', 'meters.entry', 'meters.manage',
                    'assets.view', 'assets.manage', 'assets.import', 'assets.export', 'maintenance.log', 'reports.view',
                    'messages.view', 'messages.send', 'notices.view', 'notices.manage',
                ]),
            ),

            'caretaker' => array_merge(
                self::module('core', ['expenses.view', 'expenses.create', 'attendance.self', 'properties.units']),
                self::module('rental', [
                    'units.view', 'tenants.view', 'leases.view', 'bills.view', 'invoices.view', 'payments.view', 'payments.receive',
                    'checklist.view', 'checklist.fill', 'complaints.view', 'complaints.create', 'meters.entry',
                    'assets.view', 'assets.export', 'maintenance.log', 'notices.view',
                ]),
            ),

            'guard' => array_merge(self::module('core', ['attendance.self']), self::module('rental', ['checklist.view', 'checklist.fill'])),
            'cleaner' => array_merge(self::module('core', ['attendance.self']), self::module('rental', ['checklist.view', 'checklist.fill'])),

            'project_manager' => array_merge(
                self::module('core', ['expenses.view', 'expenses.create', 'vendors.manage', 'inventory.manage', 'inventory.receive', 'inventory.issue', 'inventory.count', 'purchasing.manage', 'requisitions.dept', 'documents.manage', 'vault.view', 'vault.manage', 'properties.view', 'properties.manage', 'properties.add_building', 'properties.add_land', 'properties.add_vehicle', 'properties.add_other', 'properties.units',
                'properties.import_land', 'properties.export_land', 'properties.import_vehicle', 'properties.export_vehicle', 'properties.import_machine', 'properties.export_machine', 'reports.view']),
                // the budget is approved by the top, not by the person who spends it
                self::module('construction', array_values(array_diff(self::permissions()['construction'], ['budget.approve', 'budget.reopen', 'budget.decide_transfer']))),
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

            // a tenant login: own bills, payments, lease, notices and complaints only
            'customer_role' => array_merge(
                self::module('core', ['dashboard.view', 'dashboard.notices', 'dashboard.complaints']),
                self::module('rental', [
                    'bills.view', 'invoices.view', 'bills.pay', 'payments.view', 'due.view', 'leases.view',
                    'notices.view', 'complaints.view', 'complaints.create',
                ]),
            ),
        ];
    }
}
