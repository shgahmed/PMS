import { type ModuleGroup, type ResourceGroup } from '@/lib/permissions';

/**
 * One sidebar page: the permission that opens the page (`entry`, the same one the sidebar checks)
 * and the permission resources (`module.resource`) its buttons belong to.
 */
interface SubMenuDef {
    key: string;
    label: string;
    resources: string[];
    entry: string[];
}

interface MenuDef {
    key: string;
    label: string;
    subs: SubMenuDef[];
}

export interface PermSubMenu {
    key: string;
    label: string;
    /** opens the page; empty when the page has no permission of its own */
    entry: string[];
    /** buttons of the page, without the entry permission */
    groups: ResourceGroup[];
    names: string[];
}

export interface PermMenu {
    key: string;
    label: string;
    subs: PermSubMenu[];
    names: string[];
}

const sub = (key: string, resources: string[], entry: string[], label = `nav.${key}`): SubMenuDef => ({ key, label, resources, entry });

/** Same order as the sidebar, so a role is set up the way people move through the app. */
const MENUS: MenuDef[] = [
    {
        key: 'dashboard',
        label: 'nav.dashboard',
        subs: [sub('dashboard', ['core.dashboard'], ['core.dashboard.view'])],
    },
    {
        key: 'portfolio',
        label: 'nav.groups.portfolio',
        subs: [
            sub('core.properties', ['core.properties'], ['core.properties.view']),
            sub('rental.buildings', ['rental.buildings'], ['rental.buildings.view']),
            sub('rental.units', ['rental.units'], ['rental.units.view']),
            sub('rental.tenants', ['rental.tenants'], ['rental.tenants.view']),
        ],
    },
    {
        key: 'billing',
        label: 'nav.groups.billing',
        subs: [
            sub('rental.leases', ['rental.leases'], ['rental.leases.view']),
            sub('rental.renewals', [], ['rental.leases.renewals']),
            sub('rental.bills', ['rental.bills'], ['rental.bills.view']),
            sub('rental.invoices', ['rental.invoices'], ['rental.invoices.view']),
            sub('rental.payments', ['rental.payments'], ['rental.payments.view']),
            sub('rental.due', ['rental.due'], ['rental.due.view']),
            sub('rental.messages', ['rental.messages'], ['rental.messages.view']),
        ],
    },
    {
        key: 'daily',
        label: 'nav.groups.daily',
        subs: [
            sub('rental.checklist', ['rental.checklist'], ['rental.checklist.view']),
            sub('rental.notices', ['rental.notices'], ['rental.notices.view']),
            sub('rental.complaints', ['rental.complaints'], ['rental.complaints.view']),
            sub('rental.meters', ['rental.meters'], ['rental.meters.entry']),
            sub('rental.maintenance', ['rental.maintenance'], ['rental.assets.board']),
            sub('rental.assets', ['rental.assets'], ['rental.assets.view']),
        ],
    },
    {
        key: 'finance',
        label: 'nav.groups.finance',
        subs: [
            sub('core.expenses', ['core.expenses'], ['core.expenses.view']),
            sub('core.pettycash', ['core.pettycash'], ['core.pettycash.manage']),
            sub('core.recurring', ['core.recurring'], []),
            sub('rental.income', ['rental.income'], ['rental.income.view']),
            sub('core.reports', ['core.reports', 'rental.reports'], ['core.reports.view', 'rental.reports.view']),
            sub('core.vendors', ['core.vendors'], ['core.vendors.manage']),
            sub('core.payables', ['core.payables'], []),
            sub('core.ledger', ['core.ledger'], ['core.ledger.view']),
            sub('core.budget', ['core.budget'], ['core.budget.view']),
            sub('core.investors', ['core.investors'], ['core.investors.manage']),
            sub('core.contracts', ['core.contracts'], []),
        ],
    },
    {
        key: 'documents',
        label: 'nav.groups.documents',
        subs: [
            sub('core.vault', ['core.vault'], ['core.vault.view'], 'nav.groups.documents'),
            sub('core.documents', ['core.documents'], ['core.documents.manage'], 'docs_hub.perm_shortcuts'),
        ],
    },
    {
        key: 'resources',
        label: 'nav.groups.resources',
        subs: [
            sub('core.inventory', ['core.inventory', 'core.purchasing'], []),
            sub('core.myattendance', ['core.attendance'], ['core.attendance.self']),
            sub('core.staff', ['core.staff', 'core.payroll'], ['core.staff.manage']),
        ],
    },
    {
        key: 'construction',
        label: 'nav.groups.construction',
        subs: [
            sub('construction.projects', ['construction.projects'], ['construction.projects.view']),
            sub('construction.schedule', ['construction.schedule'], []),
            sub('construction.boq', ['construction.boq'], ['construction.boq.manage']),
            sub('construction.budget', ['construction.budget'], ['construction.budget.view']),
            sub('construction.materials', ['construction.materials'], ['construction.materials.view']),
            sub('construction.workorders', ['construction.workorders', 'construction.measurements', 'construction.rabills'], ['construction.workorders.view']),
            sub('construction.labour', ['construction.labour'], ['construction.labour.view']),
            sub('construction.site-reports', ['construction.sitereport'], ['construction.sitereport.fill']),
            sub('construction.quality', ['construction.quality'], ['construction.quality.manage']),
            sub('construction.control', ['construction.planning'], ['construction.planning.manage']),
            sub('construction.reports', ['construction.reports'], ['construction.reports.view']),
            sub('construction.handover', ['construction.handover'], ['construction.handover.perform']),
        ],
    },
    {
        key: 'admin',
        label: 'nav.groups.admin',
        subs: [
            sub('admin.users', ['core.users'], ['core.users.manage']),
            sub('admin.roles', ['core.roles'], ['core.roles.manage'], 'admin_tabs.roles'),
            sub('admin.organization', ['core.settings'], ['core.settings.manage']),
            sub('admin.approvals', ['core.approvals', 'core.requisitions'], ['core.approvals.decide']),
            sub('admin.audit', ['core.audit'], ['core.audit.view']),
        ],
    },
];

/**
 * Arrange the permission matrix as sidebar menu → sub menu → buttons.
 * Resources of switched-off modules drop out; anything not placed above lands in "Other".
 */
export function buildPermissionMenus(matrix: ModuleGroup[], t: (key: string) => string): PermMenu[] {
    const byResource = new Map<string, ResourceGroup>();
    const known = new Set<string>();
    for (const m of matrix) {
        for (const g of m.resources) {
            byResource.set(`${m.module}.${g.resource}`, g);
            g.permissions.forEach((p) => known.add(p.name));
        }
    }

    // a page's entry may live in another resource (e.g. Renewals in leases); it is shown only as that page's tick
    const entries = new Set(MENUS.flatMap((m) => m.subs.flatMap((s) => s.entry)));
    const used = new Set<string>();
    const names = (groups: ResourceGroup[]) => groups.flatMap((g) => g.permissions.map((p) => p.name));
    const menus: PermMenu[] = [];

    for (const menu of MENUS) {
        const subs: PermSubMenu[] = [];
        for (const s of menu.subs) {
            const all = s.resources.map((r) => byResource.get(r)).filter((g): g is ResourceGroup => Boolean(g));
            s.resources.forEach((r) => used.add(r));
            const entry = s.entry.filter((e) => known.has(e));
            if (!all.length && !entry.length) continue;
            const groups = all
                .map((g) => ({ ...g, permissions: g.permissions.filter((p) => !entries.has(p.name)) }))
                .filter((g) => g.permissions.length);
            subs.push({ key: s.key, label: t(s.label), entry, groups, names: [...entry, ...names(groups)] });
        }
        if (subs.length) menus.push({ key: menu.key, label: t(menu.label), subs, names: subs.flatMap((s) => s.names) });
    }

    const rest = [...byResource.entries()].filter(([r]) => !used.has(r));
    if (rest.length) {
        const subs = rest.map(([r, g]) => ({ key: r, label: g.resource, entry: [], groups: [g], names: names([g]) }));
        menus.push({ key: 'other', label: t('perm.other'), subs, names: subs.flatMap((s) => s.names) });
    }

    return menus;
}
