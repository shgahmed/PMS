<script setup lang="ts">
import NavMain from '@/components/NavMain.vue';
import { Sidebar, SidebarContent, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { usePermission } from '@/composables/usePermission';
import { type NavItem } from '@/types';
import { Link } from '@inertiajs/vue3';
import {
    AlertCircle,
    Archive,
    Banknote,
    BarChart3,
    BookOpen,
    Boxes,
    Building2,
    CalendarClock,
    Camera,
    Car,
    CheckCircle2,
    ClipboardCheck,
    ClipboardList,
    Coins,
    DoorOpen,
    FileSignature,
    FileText,
    FolderOpen,
    Gauge,
    Hammer,
    HandCoins,
    Handshake,
    HardHat,
    History,
    KeyRound,
    Landmark,
    LayoutGrid,
    LineChart,
    ListOrdered,
    Map,
    Megaphone,
    MessageSquareText,
    MessageSquareWarning,
    Package,
    PiggyBank,
    Receipt,
    Repeat,
    Scale,
    Settings2,
    ShieldCheck,
    ScrollText,
    Stamp,
    Truck,
    UserCog,
    Users,
    Wallet,
    Wrench,
    type LucideIcon,
} from 'lucide-vue-next';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLogo from './AppLogo.vue';

const { t } = useI18n();
const { can, hasModule } = usePermission();

/** [i18n key under `nav.`, href, icon, permission] */
type Def = [key: string, href: string, icon: NavItem['icon'], permission: string];

const items = (defs: Def[]): NavItem[] =>
    defs.filter(([, , , permission]) => permission.split('|').some(can)).map(([key, href, icon]) => ({ title: t(`nav.${key}`), href, icon }));

type NavGroup = { key: string; label: string; icon: LucideIcon; items: NavItem[] };

const groups = computed(() => {
    const list: NavGroup[] = [];
    const add = (key: string, icon: LucideIcon, defs: Def[]) => {
        const children = items(defs);
        if (children.length) list.push({ key, label: t(`nav.groups.${key}`), icon, items: children });
    };

    add('portfolio', Landmark, [
        ['core.properties', '/properties', Landmark, 'core.properties.view'],
        ['core.props_land', '/properties?kind=land', Map, 'core.properties.view'],
        ['core.props_vehicle', '/properties?kind=vehicle', Car, 'core.properties.view'],
        ...(hasModule('rental') ? ([['rental.buildings', '/rental/buildings', Building2, 'rental.buildings.view']] as Def[]) : []),
    ]);

    if (hasModule('rental')) {
        add('property', Building2, [
            ['rental.units', '/rental/units', DoorOpen, 'rental.units.view'],
            ['rental.tenants', '/rental/tenants', Users, 'rental.tenants.view'],
        ]);
        add('billing', Wallet, [
            ['rental.leases', '/rental/leases', FileText, 'rental.leases.view'],
            ['rental.renewals', '/rental/leases/renewals', CalendarClock, 'rental.leases.view'],
            ['rental.bills', '/rental/bills', Receipt, 'rental.bills.view'],
            ['rental.payments', '/rental/payments', Wallet, 'rental.payments.view'],
            ['rental.due', '/rental/due', AlertCircle, 'rental.due.view'],
            ['rental.messages', '/rental/messages', MessageSquareText, 'rental.messages.view'],
        ]);
        add('daily', ClipboardCheck, [
            ['rental.checklist', '/rental/checklist', ClipboardCheck, 'rental.checklist.view'],
            ['rental.notices', '/rental/notices', Megaphone, 'rental.notices.view'],
            ['rental.complaints', '/rental/complaints', MessageSquareWarning, 'rental.complaints.view'],
            ['rental.meters', '/rental/meters', Gauge, 'rental.meters.entry'],
            ['rental.maintenance', '/rental/maintenance', Wrench, 'rental.assets.view'],
            ['rental.assets', '/rental/assets', Boxes, 'rental.assets.view'],
        ]);
    }

    add('finance', Banknote, [
        ['core.expenses', '/expenses', Banknote, 'core.expenses.view'],
        ['core.pettycash', '/petty-cash', Coins, 'core.expenses.view'],
        ['core.recurring', '/recurring-expenses', Repeat, 'core.expenses.approve'],
        ...(hasModule('rental') ? ([['rental.income', '/rental/income', HandCoins, 'rental.income.view']] as Def[]) : []),
        ['core.reports', '/reports', BarChart3, 'core.reports.view|rental.reports.view'],
        ...(hasModule('rental') ? ([['rental.analytics', '/rental/analytics', LineChart, 'rental.reports.view']] as Def[]) : []),
        ['core.vendors', '/vendors', Truck, 'core.vendors.manage'],
        ['core.payables', '/payables', Scale, 'core.vendors.manage'],
        ['core.ledger', '/accounting', BookOpen, 'core.ledger.view'],
        ['core.budget', '/budget', PiggyBank, 'core.budget.view'],
        ['core.investors', '/investors', Handshake, 'core.investors.manage'],
        ['core.myinvestments', '/my-investments', Landmark, 'core.investors.portal'],
        ['core.contracts', '/contracts', FileSignature, 'core.vendors.manage'],
        ['core.approvals', '/approvals', CheckCircle2, 'core.approvals.decide'],
    ]);

    add('documents', FolderOpen, [
        ['core.documents', '/documents', LayoutGrid, 'core.vault.view|core.documents.manage'],
        ['core.vault', '/vault', Archive, 'core.vault.view'],
        ['core.docs_renewal', '/vault?state=attention', CalendarClock, 'core.vault.view'],
        ['core.docs_property', '/vault?group=property', Building2, 'core.vault.view'],
        ['core.docs_government', '/vault?group=government', Stamp, 'core.vault.view'],
        ['core.docs_amc', '/vault?group=amc', ShieldCheck, 'core.vault.view'],
        ['core.docs_agreements', '/vault?group=agreements', ScrollText, 'core.vault.view'],
        ['core.contracts', '/contracts', FileSignature, 'core.vendors.manage'],
        ...(hasModule('rental') ? ([['rental.tenants', '/rental/tenants', Users, 'rental.tenants.view']] as Def[]) : []),
    ]);

    add('resources', Package, [
        ['core.inventory', '/inventory', Package, 'core.inventory.manage'],
        ['core.myattendance', '/my-attendance', Camera, 'core.attendance.self'],
        ['core.staff', '/staff', UserCog, 'core.staff.manage'],
    ]);

    if (hasModule('construction')) {
        add('construction', HardHat, [
            ['construction.dashboard', '/construction', LayoutGrid, 'construction.projects.view'],
            ['construction.projects', '/construction/projects', HardHat, 'construction.projects.view'],
            ['construction.boq', '/construction/boq', ListOrdered, 'construction.boq.manage'],
            ['construction.budget', '/construction/budget', PiggyBank, 'construction.budget.view'],
            ['construction.materials', '/construction/materials', Boxes, 'construction.materials.view'],
            ['construction.workorders', '/construction/workorders', FileSignature, 'construction.workorders.view'],
            ['construction.labour', '/construction/labour', Hammer, 'construction.labour.view'],
            ['construction.site-reports', '/construction/site-reports', ClipboardList, 'construction.sitereport.fill'],
            ['construction.quality', '/construction/quality', ShieldCheck, 'construction.quality.manage'],
            ['construction.control', '/construction/control', LineChart, 'construction.planning.manage'],
            ['construction.handover', '/construction/handover', Handshake, 'construction.handover.perform'],
        ]);
    }

    add('admin', Settings2, [
        ['admin.users', '/admin/users', KeyRound, 'core.users.manage'],
        ['admin.audit', '/audit', History, 'core.audit.view'],
        ['admin.organization', '/admin/organization', Settings2, 'core.settings.manage'],
    ]);

    return list;
});

const topItems = computed<NavItem[]>(() => [{ title: t('nav.dashboard'), href: '/dashboard', icon: LayoutGrid }]);
</script>

<template>
    <Sidebar collapsible="icon" variant="sidebar">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="route('dashboard')">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="topItems" class="mt-2" />
            <NavMain v-for="group in groups" :key="group.key" :label="group.label" :icon="group.icon" :items="group.items" collapsible class="mt-1" />
        </SidebarContent>
    </Sidebar>
    <slot />
</template>
