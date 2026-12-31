<script setup lang="ts">
import DashboardDetail, { type DetailQuery } from '@/components/dashboard/DashboardDetail.vue';
import DonutChart from '@/components/dashboard/DonutChart.vue';
import KpiCard from '@/components/dashboard/KpiCard.vue';
import { dashboardEditing } from '@/composables/useDashboardChrome';
import { usePermission } from '@/composables/usePermission';
import { useDashboardLayout, type WidgetDef } from '@/composables/useDashboardLayout';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    ArrowDownRight,
    ArrowUpRight,
    Banknote,
    Building2,
    CalendarClock,
    Check,
    ChevronLeft,
    ChevronRight,
    CircleCheck,
    ClipboardCheck,
    Clock,
    Eye,
    EyeOff,
    FileClock,
    GripVertical,
    Hourglass,
    Layers,
    LayoutGrid,
    Megaphone,
    MessageSquareWarning,
    Minus,
    PackageOpen,
    Percent,
    Plus,
    RotateCcw,
    ShieldCheck,
    TrendingDown,
    TrendingUp,
    TriangleAlert,
    Users,
    Wallet,
    Wrench,
    Zap,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const { can } = usePermission();
const props = defineProps<{ rental?: Record<string, any> | null }>();

const { t } = useI18n();
const page = usePage<SharedData>();

const breadcrumbs = computed<BreadcrumbItem[]>(() => [{ title: t('nav.dashboard'), href: '/dashboard' }]);
const roles = computed(() => page.props.auth.roles);
const modules = computed(() => page.props.modules);
const d = computed(() => props.rental ?? null);

/* ---------- helpers ---------- */
const isSet = (v: unknown) => v !== null && v !== undefined;
const money = (v: string | number | null) => (v === null || v === undefined ? '—' : Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 }));
const compact = (v: number) => new Intl.NumberFormat(undefined, { notation: 'compact', maximumFractionDigits: 1 }).format(v);
const monthName = (m: string) => new Date(m + '-01').toLocaleDateString(undefined, { month: 'short' });
const initials = (name: string) =>
    (name ?? '')
        .split(' ')
        .filter(Boolean)
        .slice(0, 2)
        .map((w) => w[0])
        .join('')
        .toUpperCase();
const pct = (a: any, b: any) => (Number(b) > 0 ? Math.min(100, Math.round((Number(a) / Number(b)) * 100)) : 0);
const occPill = (p: number) =>
    p >= 90
        ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300'
        : p >= 70
          ? 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300'
          : 'bg-rose-100 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300';
const taskBar = (p: number | null) => (p === null ? 'bg-slate-300' : p >= 80 ? 'bg-emerald-500' : p >= 50 ? 'bg-amber-500' : 'bg-rose-500');

const card = 'rounded-[22px] bg-white shadow-[0_18px_50px_rgba(0,0,0,0.28)] dark:bg-card';
const ctlBtn =
    'grid h-6 w-6 place-items-center rounded-full text-slate-500 transition hover:bg-[#9b1c2e]/10 hover:text-[#9b1c2e] disabled:pointer-events-none disabled:opacity-30 dark:text-muted-foreground dark:hover:bg-muted';

/* ---------- data flags ---------- */
const hasBuildings = computed(() => !!d.value?.buildings?.length);
const showChart = computed(() => !!d.value?.trend);
const showDonut = computed(() => !!d.value?.occupancy);
const showRent = computed(() => isSet(d.value?.money?.collected) || isSet(d.value?.money?.billed));
const showBilled = computed(() => isSet(d.value?.money?.billed) || isSet(d.value?.money?.collected));

/* ---------- chart ---------- */
const trend = computed<any[]>(() => d.value?.trend ?? []);
const trendMax = computed(() => Math.max(1, ...trend.value.flatMap((m: any) => [Number(m.income), Number(m.expense)])));
const totalIncome = computed(() => trend.value.reduce((s: number, m: any) => s + Number(m.income), 0));
const totalExpense = computed(() => trend.value.reduce((s: number, m: any) => s + Number(m.expense), 0));
const barH = (v: string | number) => (Number(v) <= 0 ? 0 : Math.max(2, (Number(v) / trendMax.value) * 100));
const yTicks = computed(() => [1, 0.75, 0.5, 0.25, 0].map((f) => ({ f, label: compact(trendMax.value * f) })));
const hover = ref<number | null>(null);

/* ---------- donut ---------- */
const donut = computed(() => {
    const o = d.value?.occupancy;
    if (!o) return { segments: [], owner: 0 };
    const owner = Math.max(0, o.total - o.occupied - o.vacant);
    return {
        owner,
        segments: [
            { value: o.occupied, color: '#10b981' },
            { value: o.vacant, color: '#e8a0ab' },
            { value: owner, color: '#fbbf24' },
        ],
    };
});
const legend = computed(() => {
    const o = d.value?.occupancy;
    if (!o) return [];
    const rows = [
        { label: t('dashboard.occupied'), n: o.occupied, dot: 'bg-emerald-500' },
        { label: t('dashboard.vacant'), n: o.vacant, dot: 'bg-[#e8a0ab]' },
    ];
    if (donut.value.owner > 0) rows.push({ label: t('dashboard.owner_units'), n: donut.value.owner, dot: 'bg-amber-400' });
    return rows.map((r) => ({ ...r, p: o.total > 0 ? ((r.n / o.total) * 100).toFixed(1) : '0' }));
});

const rentPct = computed(() => {
    const m = d.value?.money;
    return m && isSet(m.billed) && isSet(m.collected) && Number(m.billed) > 0 ? pct(m.collected, m.billed) : null;
});

/* ---------- action center ---------- */
const actions = computed(() => {
    const x = d.value;
    if (!x) return [];
    const list: { key: string; label: string; value: string | number; sub?: string; icon: any; tone: string; href?: string; detail?: DetailQuery }[] = [];
    if (isSet(x.money?.overdue))
        list.push({ key: 'overdue', label: t('dashboard.act_overdue'), value: money(x.money.overdue), icon: Hourglass, tone: 'rose', href: route('rental.due.index') });
    if (x.complaints)
        list.push({
            key: 'complaints',
            label: t('dashboard.act_complaints'),
            value: x.complaints.active,
            sub: x.complaints.urgent ? t('dashboard.urgent_n', { n: x.complaints.urgent }) : undefined,
            icon: MessageSquareWarning,
            tone: 'amber',
            detail: { metric: 'complaints', filter: 'active', title: t('dashboard.complaints') },
        });
    if (x.maintenance)
        list.push({
            key: 'maintenance',
            label: t('dashboard.act_maintenance'),
            value: x.maintenance.overdue + x.maintenance.due_soon,
            sub: x.maintenance.overdue ? t('dashboard.overdue_n', { n: x.maintenance.overdue }) : undefined,
            icon: Wrench,
            tone: 'brand',
            href: route('rental.maintenance.index'),
        });
    if (isSet(x.approvals)) list.push({ key: 'approvals', label: t('dashboard.act_approvals'), value: x.approvals, icon: ShieldCheck, tone: 'sky', href: route('core.approvals.index') });
    if (x.pendingExpenses)
        list.push({
            key: 'expenses',
            label: t('dashboard.act_expenses'),
            value: x.pendingExpenses.count,
            sub: money(x.pendingExpenses.amount),
            icon: Wallet,
            tone: 'orange',
            href: route('core.expenses.index', { status: 'pending' }),
        });
    if (x.contracts)
        list.push({
            key: 'contracts',
            label: t('dashboard.act_contracts'),
            value: x.contracts.expired + x.contracts.expiring,
            sub: x.contracts.expired ? t('dashboard.expired_n', { n: x.contracts.expired }) : undefined,
            icon: FileClock,
            tone: 'brand',
            href: route('core.contracts.index', { view: 'attention' }),
        });
    if (x.lowStock)
        list.push({
            key: 'stock',
            label: t('dashboard.act_stock'),
            value: x.lowStock.count,
            sub: x.lowStock.names?.join(', ') || undefined,
            icon: PackageOpen,
            tone: 'orange',
            href: route('core.inventory.index', { low: 1 }),
        });
    if (x.tasks)
        list.push({
            key: 'tasks',
            label: t('dashboard.act_tasks'),
            value: x.tasks.percent === null ? '—' : x.tasks.percent + '%',
            sub: x.tasks.overdue ? t('checklist.overdue_n', { n: x.tasks.overdue }) : undefined,
            icon: ClipboardCheck,
            tone: 'emerald',
            href: route('rental.checklist.index'),
        });
    return list;
});
const tiles: Record<string, { box: string; icon: string; num: string }> = {
    rose: { box: 'bg-rose-50 border-rose-200 dark:bg-rose-500/10 dark:border-rose-500/20', icon: 'text-rose-700', num: 'text-slate-900 dark:text-white' },
    amber: { box: 'bg-amber-50 border-amber-200 dark:bg-amber-500/10 dark:border-amber-500/20', icon: 'text-amber-700', num: 'text-slate-900 dark:text-white' },
    brand: { box: 'bg-[rgba(155,28,46,0.06)] border-[rgba(155,28,46,0.2)] dark:bg-[rgba(155,28,46,0.15)] dark:border-[rgba(155,28,46,0.25)]', icon: 'text-[#9b1c2e]', num: 'text-slate-900 dark:text-white' },
    sky: { box: 'bg-sky-50 border-sky-200 dark:bg-sky-500/10 dark:border-sky-500/20', icon: 'text-sky-700', num: 'text-slate-900 dark:text-white' },
    orange: { box: 'bg-orange-50 border-orange-200 dark:bg-orange-500/10 dark:border-orange-500/20', icon: 'text-orange-700', num: 'text-slate-900 dark:text-white' },
    indigo: { box: 'bg-[rgba(155,28,46,0.06)] border-[rgba(155,28,46,0.2)] dark:bg-[rgba(155,28,46,0.15)] dark:border-[rgba(155,28,46,0.25)]', icon: 'text-[#9b1c2e]', num: 'text-slate-900 dark:text-white' },
    emerald: { box: 'bg-emerald-50 border-emerald-200 dark:bg-emerald-500/10 dark:border-emerald-500/20', icon: 'text-emerald-700', num: 'text-slate-900 dark:text-white' },
};
const leaseBadge = (days: number) =>
    days <= 15
        ? 'bg-rose-100 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300'
        : days <= 30
          ? 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300'
          : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300';

/* ---------- customisable widget layout ---------- */
const widgetDefs = computed<WidgetDef[]>(() => {
    const x = d.value;
    const list: WidgetDef[] = [];
    if (x) {
        // each card needs its own core.dashboard.* permission on top of the data permission behind it
        const kpis: [string, string][] = [];
        if (can('core.dashboard.summary_cards')) {
            if (hasBuildings.value) kpis.push(['kpi_buildings', t('dashboard.kpi_buildings')]);
            if (x.occupancy) kpis.push(['kpi_units', t('dashboard.kpi_units')], ['kpi_occ', t('dashboard.occupancy')]);
            if (showBilled.value) kpis.push(['kpi_billed', isSet(x.money?.billed) ? t('dashboard.billed') : t('dashboard.collected')]);
            if (x.profit) kpis.push(['kpi_net', t('dashboard.net')]);
            if (isSet(x.money?.overdue)) kpis.push(['kpi_overdue', t('dashboard.overdue')]);
        }
        const kpiSpan = ({ 1: 6, 2: 6, 3: 4, 4: 3, 5: 2, 6: 2 } as Record<number, number>)[kpis.length] ?? 2;
        for (const [id, label] of kpis) list.push({ id, label, span: kpiSpan, sizes: [2, 3, 4, 6], base: 'kpi' });

        if (showChart.value && can('core.dashboard.trend_chart')) list.push({ id: 'chart', label: t('dashboard.trend'), span: 5, sizes: [4, 5, 6, 7, 8, 12], base: 'full' });
        if (showDonut.value && can('core.dashboard.occupancy')) list.push({ id: 'donut', label: t('dashboard.occupancy_overview'), span: 4, sizes: [3, 4, 5, 6, 12], base: 'half' });
        if (showRent.value && can('core.dashboard.rent_collection')) list.push({ id: 'rent', label: t('dashboard.rent_collection'), span: 3, sizes: [3, 4, 5, 6, 12], base: 'half' });
        if (hasBuildings.value && can('core.dashboard.property_performance'))
            list.push({ id: 'performance', label: t('dashboard.property_performance'), span: 6, sizes: [5, 6, 7, 8, 12], base: 'full', tall: true });
        if (x.maintenance && can('core.dashboard.maintenance')) list.push({ id: 'maintenance', label: t('dashboard.maintenance_status'), span: 3, sizes: [3, 4, 5, 6, 12], base: 'half' });
    if (x.expiring && can('core.dashboard.lease_expirations')) list.push({ id: 'leases', label: t('dashboard.lease_expirations'), span: 3, sizes: [3, 4, 5, 6, 12], base: 'half' });
    if (x.notices && can('core.dashboard.notices')) list.push({ id: 'notices', label: t('dashboard.notices'), span: 3, sizes: [3, 4, 5, 6, 12], base: 'half' });
    if (x.complaints && can('core.dashboard.complaints')) list.push({ id: 'complaints', label: t('dashboard.complaints'), span: 3, sizes: [3, 4, 5, 6, 12], base: 'half' });
    if (actions.value.length && can('core.dashboard.action_center')) list.push({ id: 'actions', label: t('dashboard.action_center'), span: 6, sizes: [4, 5, 6, 7, 8, 12], base: 'full' });
        if (x.defaulters && can('core.dashboard.defaulters')) list.push({ id: 'defaulters', label: t('dashboard.defaulters'), span: 6, sizes: [4, 5, 6, 7, 8, 12], base: 'full' });
    }
    list.push({ id: 'access', label: t('dashboard.access'), span: 6, sizes: [6, 8, 12], base: 'full' });
    return list;
});
const layout = useDashboardLayout(page.props.auth.user.id, widgetDefs);

const editing = dashboardEditing;
const dragId = ref<string | null>(null);
const overId = ref<string | null>(null);
const onDragStart = (id: string, e: DragEvent) => {
    dragId.value = id;
    if (e.dataTransfer) {
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', id);
    }
};
const onDragOver = (id: string, e: DragEvent) => {
    if (!dragId.value) return;
    e.preventDefault();
    if (e.dataTransfer) e.dataTransfer.dropEffect = 'move';
    overId.value = id;
};
const onDrop = (id: string) => {
    if (dragId.value) layout.move(dragId.value, id);
    onDragEnd();
};
const onDragEnd = () => {
    dragId.value = null;
    overId.value = null;
};

const detail = ref<DetailQuery | null>(null);
const openDetail = (query: DetailQuery) => {
    if (!editing.value) detail.value = query;
};
const monthLabel = (m: string) => new Date(m + '-01').toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
</script>

<template>
    <Head :title="t('nav.dashboard')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="ep-login relative w-full overflow-hidden">
            <div class="pointer-events-none absolute inset-0 overflow-hidden" aria-hidden="true">
                <div class="absolute inset-0 bg-[radial-gradient(125%_95%_at_88%_42%,#8a1630_0%,#4a0d1a_38%,#1a070e_72%,#090308_100%)]" />
                <svg class="absolute inset-0 h-full w-full opacity-[0.28]" viewBox="0 0 1440 900" preserveAspectRatio="xMidYMid slice" fill="none">
                    <path d="M-100 180C260 40 520 90 780 220C1040 350 1220 330 1540 180" stroke="white" stroke-width="1.15" />
                    <path d="M-120 280C240 120 500 160 780 300C1060 440 1260 410 1560 250" stroke="white" stroke-width="1" opacity="0.75" />
                    <path d="M-80 520C220 360 480 390 760 520C1040 650 1240 620 1520 460" stroke="white" stroke-width="1.05" opacity="0.65" />
                    <path d="M-60 640C260 480 520 500 800 630C1080 760 1280 730 1560 560" stroke="white" stroke-width="0.9" opacity="0.45" />
                    <path d="M-40 760C280 600 560 610 840 740C1120 870 1320 840 1580 680" stroke="white" stroke-width="0.8" opacity="0.3" />
                </svg>
                <div class="absolute inset-0 bg-[radial-gradient(circle_at_18%_18%,rgba(255,255,255,0.07),transparent_40%)]" />
            </div>
            <div class="relative z-10 mx-auto flex w-full max-w-[1600px] flex-col gap-5 p-4 md:p-6">
                <!-- ================= HEADER ================= -->
                <header class="relative rounded-[22px] bg-white px-5 py-5 shadow-[0_28px_80px_rgba(0,0,0,0.35)] md:px-7">
                    <button
                        type="button"
                        class="absolute right-3 top-3 grid h-9 w-9 place-items-center rounded-xl border shadow-sm transition md:right-4 md:top-4"
                        :class="editing ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-[#9b1c2e]/15 bg-white text-[#9b1c2e] hover:bg-[#9b1c2e]/5'"
                        :title="editing ? t('dashboard.done') : t('dashboard.customize')"
                        :aria-label="editing ? t('dashboard.done') : t('dashboard.customize')"
                        @click="editing = !editing"
                    >
                        <Check v-if="editing" class="h-4 w-4" />
                        <LayoutGrid v-else class="h-4 w-4" />
                    </button>
                    <div class="flex items-center gap-4 pr-10">
                        <div class="h-[64px] w-[64px] shrink-0 overflow-hidden rounded-[14px] shadow-md ring-1 ring-black/5">
                            <img src="/images/logo-ep.jpg" alt="Elegant Property" class="h-full w-full object-cover" />
                        </div>
                        <div>
                            <h1 class="ep-login-title text-[26px] leading-tight tracking-[-0.01em] text-[#2f2f2f] md:text-[30px]">
                                Property Management
                            </h1>
                            <p class="mt-1 text-[13.5px] leading-snug text-[#8a8a8a]">
                                {{ t('dashboard.welcome', { name: page.props.auth.user.name }) }}
                            </p>
                            <p class="mt-0.5 text-sm text-[#6a6a6a]">{{ t('dashboard.subtitle') }}</p>
                        </div>
                    </div>
                </header>

                <!-- ================= CUSTOMISE BAR ================= -->
                <div v-if="editing" class="sticky top-2 z-30 flex flex-col gap-3 rounded-2xl border border-[#9b1c2e]/20 bg-white/90 p-4 shadow-lg shadow-[#9b1c2e]/10 backdrop-blur dark:border-border dark:bg-card/90">
                    <p class="text-sm text-slate-600 dark:text-muted-foreground">{{ t('dashboard.edit_hint') }}</p>
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-xs font-semibold uppercase tracking-wider text-slate-500">{{ t('dashboard.hidden_widgets') }}:</span>
                        <button
                            v-for="w in layout.hidden.value"
                            :key="w.id"
                            type="button"
                            class="inline-flex items-center gap-1.5 rounded-full border border-[rgba(155,28,46,0.2)] bg-[rgba(155,28,46,0.06)] px-3 py-1 text-xs font-medium text-[#9b1c2e] transition hover:bg-[rgba(155,28,46,0.1)] dark:border-[rgba(155,28,46,0.3)] dark:bg-[rgba(155,28,46,0.15)] dark:text-rose-300"
                            :title="t('dashboard.w_show')"
                            @click="layout.show(w.id)"
                        >
                            <Eye class="h-3.5 w-3.5" />{{ w.label }}
                        </button>
                        <span v-if="!layout.hidden.value.length" class="text-xs text-slate-400">{{ t('dashboard.no_hidden') }}</span>
                        <button
                            type="button"
                            class="ml-auto inline-flex items-center gap-1.5 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-600 transition hover:bg-slate-50 disabled:opacity-40 dark:border-border dark:text-foreground dark:hover:bg-muted"
                            :disabled="!layout.isCustom.value"
                            @click="layout.reset()"
                        >
                            <RotateCcw class="h-3.5 w-3.5" />{{ t('dashboard.reset_layout') }}
                        </button>
                    </div>
                </div>

                <!-- ================= WIDGET GRID ================= -->
                <TransitionGroup tag="div" move-class="transition-transform duration-300 ease-out" class="grid grid-flow-dense grid-cols-12 gap-4 xl:gap-5">
                    <div
                        v-for="w in layout.visible.value"
                        :key="w.id"
                        class="relative flex min-w-0"
                        :class="[
                            ...layout.classes(w),
                            editing ? 'cursor-grab rounded-2xl outline-dashed outline-2 outline-offset-2 outline-[#9b1c2e]/40 active:cursor-grabbing' : '',
                            dragId === w.id ? 'opacity-40' : '',
                            editing && overId === w.id && dragId !== w.id ? 'ring-4 ring-[#9b1c2e]/40 ring-offset-2 ring-offset-[#f8eef0]' : '',
                        ]"
                        :draggable="editing"
                        @dragstart="onDragStart(w.id, $event)"
                        @dragover="onDragOver(w.id, $event)"
                        @drop.prevent="onDrop(w.id)"
                        @dragend="onDragEnd"
                    >
                        <!-- edit controls -->
                        <div
                            v-if="editing"
                            class="absolute -top-3.5 left-1/2 z-20 flex -translate-x-1/2 items-center gap-0.5 whitespace-nowrap rounded-full border border-[#9b1c2e]/20 bg-white px-1.5 py-1 shadow-lg dark:border-border dark:bg-card"
                        >
                            <span class="flex items-center gap-1 px-1.5 text-[11px] font-semibold text-[#9b1c2e] dark:text-rose-300" :title="t('dashboard.w_move')">
                                <GripVertical class="h-3.5 w-3.5" /><span class="max-w-[120px] truncate">{{ w.label }}</span>
                            </span>
                            <button type="button" :class="ctlBtn" :title="t('dashboard.w_earlier')" @click="layout.nudge(w.id, -1)"><ChevronLeft class="h-3.5 w-3.5" /></button>
                            <button type="button" :class="ctlBtn" :title="t('dashboard.w_later')" @click="layout.nudge(w.id, 1)"><ChevronRight class="h-3.5 w-3.5" /></button>
                            <button type="button" :class="ctlBtn" :title="t('dashboard.w_narrower')" :disabled="!layout.canShrink(w)" @click="layout.resize(w, -1)"><Minus class="h-3.5 w-3.5" /></button>
                            <button type="button" :class="ctlBtn" :title="t('dashboard.w_wider')" :disabled="!layout.canGrow(w)" @click="layout.resize(w, 1)"><Plus class="h-3.5 w-3.5" /></button>
                            <button type="button" :class="ctlBtn" :title="t('dashboard.w_hide')" @click="layout.hide(w.id)"><EyeOff class="h-3.5 w-3.5" /></button>
                        </div>

                        <div class="flex min-w-0 flex-1 flex-col [&>*]:flex-1" :class="editing ? 'pointer-events-none select-none' : ''">
                            <!-- ============ KPI cards ============ -->
                            <KpiCard v-if="w.id === 'kpi_buildings'" clickable :label="t('dashboard.kpi_buildings')" :icon="Building2" tone="indigo" pill="info" @open="openDetail({ metric: 'buildings', title: t('dashboard.kpi_buildings') })">
                                {{ d!.buildings.length }}
                                <template v-if="d!.occupancy" #pill>{{ t('dashboard.n_units', { n: d!.occupancy.total }) }}</template>
                            </KpiCard>

                            <KpiCard v-else-if="w.id === 'kpi_units'" clickable :label="t('dashboard.kpi_units')" :icon="Layers" tone="violet" :pill="d!.occupancy.vacant > 0 ? 'warn' : 'good'" @open="openDetail({ metric: 'units', filter: 'all', title: t('dashboard.kpi_units') })">
                                {{ d!.occupancy.total }}
                                <template #pill>{{ t('dashboard.n_vacant', { n: d!.occupancy.vacant }) }}</template>
                            </KpiCard>

                            <KpiCard v-else-if="w.id === 'kpi_occ'" clickable :label="t('dashboard.occupancy')" :icon="Percent" tone="emerald" @open="openDetail({ metric: 'occupancy', title: t('dashboard.occupancy') })">
                                {{ d!.occupancy.percent === null ? '—' : d!.occupancy.percent + '%' }}
                                <template #pill><ArrowUpRight class="h-3 w-3" />{{ d!.occupancy.occupied }} {{ t('dashboard.occupied') }}</template>
                            </KpiCard>

                            <KpiCard
                                v-else-if="w.id === 'kpi_billed'"
                                clickable
                                :label="isSet(d!.money?.billed) ? t('dashboard.billed') : t('dashboard.collected')"
                                :icon="Banknote"
                                tone="amber"
                                pill="warn"
                                @open="openDetail({ metric: isSet(d!.money?.billed) ? 'billed' : 'collected', month: d!.month, title: isSet(d!.money?.billed) ? t('dashboard.billed') : t('dashboard.collected') })"
                            >
                                {{ money(isSet(d!.money?.billed) ? d!.money.billed : d!.money.collected) }}
                                <template v-if="isSet(d!.money?.billed) && isSet(d!.money.collected)" #pill>{{ t('dashboard.n_collected_pct', { n: pct(d!.money.collected, d!.money.billed) }) }}</template>
                            </KpiCard>

                            <KpiCard
                                v-else-if="w.id === 'kpi_net'"
                                clickable
                                :label="t('dashboard.net')"
                                :icon="Number(d!.profit.net) < 0 ? TrendingDown : TrendingUp"
                                :tone="Number(d!.profit.net) < 0 ? 'rose' : 'emerald'"
                                :pill="Number(d!.profit.net) < 0 ? 'bad' : 'good'"
                                @open="openDetail({ metric: 'net', month: d!.month, title: t('dashboard.net') })"
                            >
                                {{ money(d!.profit.net) }}
                                <template #pill>
                                    <component :is="Number(d!.profit.net) < 0 ? ArrowDownRight : ArrowUpRight" class="h-3 w-3" />
                                    {{ compact(Number(d!.profit.income)) }} − {{ compact(Number(d!.profit.expense)) }}
                                </template>
                            </KpiCard>

                            <KpiCard v-else-if="w.id === 'kpi_overdue'" clickable :label="t('dashboard.overdue')" :icon="TriangleAlert" tone="rose" pill="bad" @open="openDetail({ metric: 'overdue', title: t('dashboard.overdue') })">
                                {{ money(d!.money.overdue) }}
                                <template v-if="isSet(d!.money.due)" #pill>{{ t('dashboard.due') }}: {{ money(d!.money.due) }}</template>
                            </KpiCard>

                            <!-- ============ revenue vs expenses ============ -->
                            <section v-else-if="w.id === 'chart'" :class="[card, 'min-w-0 p-5']">
                                <div class="flex flex-wrap items-start justify-between gap-2">
                                    <h3 class="text-[15px] font-semibold text-slate-900 dark:text-foreground">{{ t('dashboard.trend') }}</h3>
                                    <div class="flex items-center gap-3 text-xs text-slate-500 dark:text-muted-foreground">
                                        <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-[#9b1c2e]" />{{ t('dashboard.income') }}</span>
                                        <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-teal-400" />{{ t('dashboard.expense') }}</span>
                                    </div>
                                </div>
                                <div class="mt-1 flex gap-4 text-xs text-slate-500 dark:text-muted-foreground">
                                    <span>{{ t('dashboard.income') }}: <b class="tabular-nums text-slate-800 dark:text-foreground">{{ money(totalIncome) }}</b></span>
                                    <span>{{ t('dashboard.expense') }}: <b class="tabular-nums text-slate-800 dark:text-foreground">{{ money(totalExpense) }}</b></span>
                                </div>

                                <div class="relative mt-6 h-56" @mouseleave="hover = null">
                                    <div class="absolute inset-y-0 left-0 right-0">
                                        <div v-for="tk in yTicks" :key="tk.f" class="absolute inset-x-0 flex items-center gap-2" :style="{ bottom: tk.f * 100 + '%' }">
                                            <span class="w-10 -translate-y-1/2 text-right text-[10px] tabular-nums text-slate-400">{{ tk.label }}</span>
                                            <div class="h-px flex-1 border-t border-dashed border-slate-200 dark:border-border" />
                                        </div>
                                    </div>
                                    <div class="absolute inset-y-0 left-12 right-0 flex">
                                        <div
                                            v-for="(m, i) in trend"
                                            :key="m.month"
                                            class="relative flex h-full flex-1 cursor-pointer items-end justify-center gap-1 rounded-lg px-0.5 transition"
                                            :class="hover === i ? 'bg-[rgba(155,28,46,0.07)]' : ''"
                                            @mouseenter="hover = i"
                                            @click="openDetail({ metric: 'trend', month: m.month, title: monthLabel(m.month) })"
                                        >
                                            <div v-if="hover === i" class="pointer-events-none absolute left-1/2 top-1 z-10 w-36 -translate-x-1/2 rounded-xl border bg-popover p-2.5 text-xs shadow-xl">
                                                <div class="mb-1.5 font-semibold">{{ monthName(m.month) }} {{ m.month.slice(0, 4) }}</div>
                                                <div class="flex items-center justify-between gap-2"><span class="flex items-center gap-1.5 text-muted-foreground"><span class="h-2 w-2 rounded-full bg-[#9b1c2e]" />{{ t('dashboard.income') }}</span><b class="tabular-nums">{{ money(m.income) }}</b></div>
                                                <div class="mt-1 flex items-center justify-between gap-2"><span class="flex items-center gap-1.5 text-muted-foreground"><span class="h-2 w-2 rounded-full bg-teal-400" />{{ t('dashboard.expense') }}</span><b class="tabular-nums">{{ money(m.expense) }}</b></div>
                                            </div>
                                            <div class="relative flex h-full w-full max-w-[22px] items-end">
                                                <span
                                                    v-if="barH(m.income) > 0"
                                                    class="absolute left-1/2 hidden -translate-x-1/2 whitespace-nowrap text-[9px] font-medium tabular-nums text-[#9b1c2e] sm:block dark:text-rose-300"
                                                    :style="{ bottom: `calc(${barH(m.income)}% + 3px)` }"
                                                    >{{ compact(Number(m.income)) }}</span
                                                >
                                                <div class="w-full rounded-t-md bg-gradient-to-t from-[#861828] to-[#9b1c2e] transition-all duration-700" :style="{ height: barH(m.income) + '%' }" />
                                            </div>
                                            <div class="relative flex h-full w-full max-w-[22px] items-end">
                                                <span
                                                    v-if="barH(m.expense) > 0"
                                                    class="absolute left-1/2 hidden -translate-x-1/2 whitespace-nowrap text-[9px] font-medium tabular-nums text-teal-600 sm:block dark:text-teal-300"
                                                    :style="{ bottom: `calc(${barH(m.expense)}% + 3px)` }"
                                                    >{{ compact(Number(m.expense)) }}</span
                                                >
                                                <div class="w-full rounded-t-md bg-gradient-to-t from-teal-500 to-emerald-300 transition-all duration-700" :style="{ height: barH(m.expense) + '%' }" />
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="mt-2 flex pl-12">
                                    <span
                                        v-for="(m, i) in trend"
                                        :key="m.month"
                                        class="flex-1 text-center text-xs font-medium"
                                        :class="hover === i ? 'text-slate-900 dark:text-foreground' : 'text-slate-500 dark:text-muted-foreground'"
                                        >{{ monthName(m.month) }}</span
                                    >
                                </div>
                            </section>

                            <!-- ============ occupancy overview ============ -->
                            <section v-else-if="w.id === 'donut'" :class="[card, 'min-w-0 p-5']">
                                <h3 class="text-[15px] font-semibold text-slate-900 dark:text-foreground">{{ t('dashboard.occupancy_overview') }}</h3>
                                <div class="mt-4 flex flex-wrap items-center justify-center gap-5 sm:flex-nowrap">
                                    <DonutChart :segments="donut.segments" class="shrink-0" :style="{ width: '170px' }">
                                        <div class="text-2xl font-bold tabular-nums text-slate-900 dark:text-foreground">{{ d!.occupancy.percent === null ? '—' : d!.occupancy.percent + '%' }}</div>
                                        <div class="text-xs text-slate-500 dark:text-muted-foreground">{{ t('dashboard.occupied') }}</div>
                                    </DonutChart>
                                    <div class="flex min-w-0 flex-1 flex-col gap-2.5 text-sm">
                                        <button
                                            v-for="r in legend"
                                            :key="r.label"
                                            type="button"
                                            class="flex items-center justify-between gap-3 rounded-lg px-1 py-0.5 text-left hover:bg-slate-50 dark:hover:bg-muted/40"
                                            @click="openDetail({ metric: 'units', filter: r.label === t('dashboard.occupied') ? 'occupied' : r.label === t('dashboard.vacant') ? 'vacant' : 'owner', title: r.label })"
                                        >
                                            <span class="flex items-center gap-2 text-slate-600 dark:text-muted-foreground"><span class="h-2.5 w-2.5 rounded-full" :class="r.dot" />{{ r.label }}</span>
                                            <span class="whitespace-nowrap tabular-nums text-slate-800 dark:text-foreground"
                                                ><b>{{ r.n }}</b> <span class="text-xs text-slate-400">({{ r.p }}%)</span></span
                                            >
                                        </button>
                                        <div class="mt-1 flex items-center justify-between border-t pt-2.5 font-medium">
                                            <span class="text-slate-600 dark:text-muted-foreground">{{ t('dashboard.kpi_units') }}</span>
                                            <b class="tabular-nums">{{ d!.occupancy.total }}</b>
                                        </div>
                                    </div>
                                </div>
                            </section>

                            <!-- ============ rent collection ============ -->
                            <section v-else-if="w.id === 'rent'" :class="[card, 'flex min-w-0 flex-col p-5']">
                                <h3 class="text-[15px] font-semibold text-slate-900 dark:text-foreground">{{ t('dashboard.rent_collection') }}</h3>
                                <div class="mt-3 flex flex-wrap items-end justify-between gap-2">
                                    <div class="text-4xl font-bold tabular-nums tracking-tight text-slate-900 dark:text-foreground">{{ rentPct === null ? money(d!.money.collected) : rentPct + '%' }}</div>
                                    <div v-if="rentPct !== null" class="text-right text-xs text-slate-500 dark:text-muted-foreground">
                                        {{ t('dashboard.of_billed', { collected: money(d!.money.collected), billed: money(d!.money.billed) }) }}
                                    </div>
                                </div>
                                <div v-if="rentPct !== null" class="mt-3 h-2.5 w-full overflow-hidden rounded-full bg-emerald-100 dark:bg-muted">
                                    <div class="h-full rounded-full bg-gradient-to-r from-emerald-500 to-teal-400 transition-all duration-700" :style="{ width: rentPct + '%' }" />
                                </div>
                                <div class="mt-auto grid grid-cols-2 gap-3 pt-5">
                                    <button type="button" class="rounded-xl bg-slate-50 p-3 text-left hover:bg-emerald-50 dark:bg-muted/50" @click="openDetail({ metric: 'collected', month: d!.month, title: t('dashboard.collected') })">
                                        <span class="grid h-6 w-6 place-items-center rounded-full bg-emerald-500 text-white"><Check class="h-3.5 w-3.5" /></span>
                                        <div class="mt-2 truncate text-lg font-bold tabular-nums">{{ money(d!.money.collected) }}</div>
                                        <div class="text-xs text-slate-500 dark:text-muted-foreground">{{ t('dashboard.collected') }}</div>
                                    </button>
                                    <button v-if="isSet(d!.money.overdue)" type="button" class="rounded-xl bg-slate-50 p-3 text-left hover:bg-amber-50 dark:bg-muted/50" @click="openDetail({ metric: 'overdue', title: t('dashboard.overdue') })">
                                        <span class="grid h-6 w-6 place-items-center rounded-full bg-amber-400 text-white"><Clock class="h-3.5 w-3.5" /></span>
                                        <div class="mt-2 truncate text-lg font-bold tabular-nums">{{ money(d!.money.overdue) }}</div>
                                        <div class="text-xs text-slate-500 dark:text-muted-foreground">{{ t('dashboard.overdue') }}</div>
                                    </button>
                                </div>
                            </section>

                            <!-- ============ property performance ============ -->
                            <section v-else-if="w.id === 'performance'" :class="[card, 'overflow-hidden']">
                                <div class="flex items-center justify-between p-5 pb-3">
                                    <h3 class="text-[15px] font-semibold text-slate-900 dark:text-foreground">{{ t('dashboard.property_performance') }}</h3>
                                </div>
                                <div class="overflow-x-auto">
                                    <table class="w-full text-sm">
                                        <thead class="border-y bg-slate-50/70 text-left text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:bg-muted/40 dark:text-muted-foreground">
                                            <tr>
                                                <th class="px-5 py-2.5">{{ t('units.building') }}</th>
                                                <th v-if="d!.occupancy" class="px-3 py-2.5 text-center">{{ t('dashboard.col_units') }}</th>
                                                <th v-if="d!.occupancy" class="px-3 py-2.5 text-center">{{ t('dashboard.occupancy') }}</th>
                                                <th v-if="d!.buildings[0].collected !== null" class="px-3 py-2.5 text-right">{{ t('dashboard.col_collected') }}</th>
                                                <th v-if="d!.buildings[0].due !== null" class="px-3 py-2.5 text-right">{{ t('dashboard.col_due') }}</th>
                                                <th v-if="d!.tasks" class="px-5 py-2.5">{{ t('dashboard.tasks_today') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y">
                                            <tr v-for="b in d!.buildings" :key="b.id" class="cursor-pointer transition hover:bg-[rgba(155,28,46,0.04)] dark:hover:bg-muted/40" @click="openDetail({ metric: 'building', building_id: b.id, title: b.name })">
                                                <td class="px-5 py-3">
                                                    <div class="flex items-center gap-3">
                                                        <span class="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-gradient-to-br from-[#9b1c2e]/10 to-rose-100 text-[#9b1c2e] dark:from-[#9b1c2e]/20 dark:to-rose-500/20 dark:text-rose-300"
                                                            ><Building2 class="h-5 w-5"
                                                        /></span>
                                                        <span class="font-semibold text-slate-900 dark:text-foreground">{{ b.name }}</span>
                                                    </div>
                                                </td>
                                                <td v-if="d!.occupancy" class="px-3 py-3 text-center tabular-nums">{{ b.units }}</td>
                                                <td v-if="d!.occupancy" class="px-3 py-3 text-center">
                                                    <span class="inline-block min-w-[3.5rem] rounded-md px-2 py-0.5 text-xs font-semibold tabular-nums" :class="occPill(pct(b.occupied, b.units))">{{ pct(b.occupied, b.units) }}%</span>
                                                </td>
                                                <td v-if="b.collected !== null" class="px-3 py-3 text-right font-medium tabular-nums">{{ money(b.collected) }}</td>
                                                <td v-if="b.due !== null" class="px-3 py-3 text-right font-medium tabular-nums" :class="Number(b.due) > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-slate-400'">{{ money(b.due) }}</td>
                                                <td v-if="d!.tasks" class="px-5 py-3">
                                                    <div class="flex items-center gap-2.5">
                                                        <div class="h-1.5 w-16 overflow-hidden rounded-full bg-slate-100 dark:bg-muted">
                                                            <div class="h-full rounded-full transition-all duration-700" :class="taskBar(b.task_percent)" :style="{ width: (b.task_percent ?? 0) + '%' }" />
                                                        </div>
                                                        <span class="text-xs font-medium tabular-nums">{{ b.task_percent === null ? '—' : b.task_percent + '%' }}</span>
                                                    </div>
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </section>

                            <!-- ============ maintenance ============ -->
                            <section v-else-if="w.id === 'maintenance'" :class="[card, 'p-5']">
                                <div class="flex items-center justify-between">
                                    <h3 class="flex items-center gap-2 text-[15px] font-semibold text-slate-900 dark:text-foreground"><Wrench class="h-4 w-4 text-[#9b1c2e]" />{{ t('dashboard.maintenance_status') }}</h3>
                                    <Link :href="route('rental.maintenance.index')" class="inline-flex items-center gap-0.5 whitespace-nowrap text-xs font-medium text-[#9b1c2e] hover:underline dark:text-rose-300"
                                        >{{ t('dashboard.view_all') }}<ChevronRight class="h-3.5 w-3.5"
                                    /></Link>
                                </div>
                                <div class="mt-3 flex items-center gap-3">
                                    <span class="text-4xl font-bold tabular-nums text-slate-900 dark:text-foreground">{{ d!.maintenance.overdue + d!.maintenance.due_soon }}</span>
                                    <span class="text-sm text-slate-500 dark:text-muted-foreground">{{ t('dashboard.open_jobs') }}</span>
                                    <span v-if="d!.maintenance.overdue > 0" class="ml-auto rounded-md bg-rose-100 px-2.5 py-1 text-xs font-semibold text-rose-700 dark:bg-rose-500/15 dark:text-rose-300">{{
                                        t('dashboard.overdue_n', { n: d!.maintenance.overdue })
                                    }}</span>
                                </div>
                                <div class="mt-3 flex flex-col gap-2.5 border-t pt-3 text-sm">
                                    <button type="button" class="flex items-center justify-between rounded-lg px-1 py-1 hover:bg-slate-50 dark:hover:bg-muted/40" @click="openDetail({ metric: 'maintenance', filter: 'overdue', title: t('dashboard.m_overdue') })">
                                        <span class="flex items-center gap-2 text-slate-600 dark:text-muted-foreground"><span class="h-2 w-2 rounded-full bg-rose-500" />{{ t('dashboard.m_overdue') }}</span
                                        ><b class="tabular-nums">{{ d!.maintenance.overdue }}</b>
                                    </button>
                                    <button type="button" class="flex items-center justify-between rounded-lg px-1 py-1 hover:bg-slate-50 dark:hover:bg-muted/40" @click="openDetail({ metric: 'maintenance', filter: 'due_soon', title: t('dashboard.m_due_week') })">
                                        <span class="flex items-center gap-2 text-slate-600 dark:text-muted-foreground"><span class="h-2 w-2 rounded-full bg-[#9b1c2e]" />{{ t('dashboard.m_due_week') }}</span
                                        ><b class="tabular-nums">{{ d!.maintenance.due_soon }}</b>
                                    </button>
                                    <button type="button" class="flex items-center justify-between rounded-lg px-1 py-1 hover:bg-slate-50 dark:hover:bg-muted/40" @click="openDetail({ metric: 'maintenance', filter: 'warranty', title: t('dashboard.m_warranty') })">
                                        <span class="flex items-center gap-2 text-slate-600 dark:text-muted-foreground"><span class="h-2 w-2 rounded-full bg-amber-400" />{{ t('dashboard.m_warranty') }}</span
                                        ><b class="tabular-nums">{{ d!.maintenance.warranty }}</b>
                                    </button>
                                </div>
                            </section>

                            <!-- ============ lease expirations ============ -->
                            <section v-else-if="w.id === 'leases'" :class="[card, 'p-5']">
                                <div class="flex items-center justify-between">
                                    <h3 class="flex items-center gap-2 text-[15px] font-semibold text-slate-900 dark:text-foreground"><CalendarClock class="h-4 w-4 text-amber-500" />{{ t('dashboard.lease_expirations') }}</h3>
                                    <Link :href="route('rental.leases.index')" class="inline-flex items-center gap-0.5 whitespace-nowrap text-xs font-medium text-[#9b1c2e] hover:underline dark:text-rose-300"
                                        >{{ t('dashboard.view_all') }}<ChevronRight class="h-3.5 w-3.5"
                                    /></Link>
                                </div>
                                <div class="mt-3 flex items-baseline gap-3">
                                    <span class="text-4xl font-bold tabular-nums text-slate-900 dark:text-foreground">{{ d!.expiring.count }}</span>
                                    <span class="text-sm text-slate-500 dark:text-muted-foreground">{{ t('dashboard.leases_next_60') }}</span>
                                </div>
                                <div class="mt-3 flex flex-col divide-y border-t">
                                    <Link v-for="l in d!.expiring.list" :key="l.id" :href="route('rental.leases.show', l.id)" class="flex items-center gap-3 py-2.5 transition hover:opacity-80">
                                        <div class="min-w-0 flex-1">
                                            <div class="truncate text-[13px] font-semibold">{{ l.place }}</div>
                                            <div class="truncate text-xs text-slate-500 dark:text-muted-foreground">{{ l.tenant }} · {{ l.end_date }}</div>
                                        </div>
                                        <span class="whitespace-nowrap rounded-md px-2.5 py-1 text-[11px] font-semibold" :class="leaseBadge(l.days)">{{ t('dashboard.days_left', { n: l.days }) }}</span>
                                    </Link>
                                    <div v-if="d!.expiring.list.length === 0" class="flex flex-col items-center gap-2 py-6 text-center text-sm text-slate-500">
                                        <CircleCheck class="h-8 w-8 text-emerald-500" />
                                        <p>{{ t('dashboard.none_expiring') }}</p>
                                    </div>
                                </div>
                            </section>

                            <!-- ============ notices ============ -->
                            <section v-else-if="w.id === 'notices'" :class="[card, 'p-5']">
                                <div class="flex items-center justify-between">
                                    <h3 class="flex items-center gap-2 text-[15px] font-semibold text-slate-900 dark:text-foreground"><Megaphone class="h-4 w-4 text-[#9b1c2e]" />{{ t('dashboard.notices') }}</h3>
                                    <button type="button" class="inline-flex items-center gap-0.5 whitespace-nowrap text-xs font-medium text-[#9b1c2e] hover:underline dark:text-rose-300" @click="openDetail({ metric: 'notices', filter: 'live', title: t('dashboard.notices_live') })">
                                        {{ t('dashboard.view_all') }}<ChevronRight class="h-3.5 w-3.5" />
                                    </button>
                                </div>
                                <div class="mt-3 flex items-baseline gap-3">
                                    <span class="text-4xl font-bold tabular-nums text-slate-900 dark:text-foreground">{{ d!.notices.live }}</span>
                                    <span class="text-sm text-slate-500 dark:text-muted-foreground">{{ t('dashboard.notices_live') }}</span>
                                </div>
                                <div class="mt-3 flex flex-col gap-2.5 border-t pt-3 text-sm">
                                    <button type="button" class="flex items-center justify-between rounded-lg px-1 py-1 hover:bg-slate-50 dark:hover:bg-muted/40" @click="openDetail({ metric: 'notices', filter: 'pinned', title: t('dashboard.notices_pinned') })">
                                        <span class="text-slate-600 dark:text-muted-foreground">{{ t('dashboard.notices_pinned') }}</span><b class="tabular-nums">{{ d!.notices.pinned }}</b>
                                    </button>
                                    <button type="button" class="flex items-center justify-between rounded-lg px-1 py-1 hover:bg-slate-50 dark:hover:bg-muted/40" @click="openDetail({ metric: 'notices', filter: 'upcoming', title: t('dashboard.notices_upcoming') })">
                                        <span class="text-slate-600 dark:text-muted-foreground">{{ t('dashboard.notices_upcoming') }}</span><b class="tabular-nums">{{ d!.notices.upcoming }}</b>
                                    </button>
                                </div>
                                <div class="mt-2 flex flex-col divide-y border-t">
                                    <button v-for="n in d!.notices.list" :key="n.id" type="button" class="flex items-center gap-3 py-2.5 text-left transition hover:opacity-80" @click="openDetail({ metric: 'notices', filter: 'live', title: t('dashboard.notices_live') })">
                                        <div class="min-w-0 flex-1">
                                            <div class="truncate text-[13px] font-semibold">{{ n.title }}</div>
                                            <div class="truncate text-xs text-slate-500 dark:text-muted-foreground">{{ n.building || t('dashboard.notices_all') }} · {{ n.starts_on }}</div>
                                        </div>
                                    </button>
                                    <div v-if="d!.notices.list.length === 0" class="flex flex-col items-center gap-2 py-6 text-center text-sm text-slate-500">
                                        <CircleCheck class="h-8 w-8 text-emerald-500" />
                                        <p>{{ t('dashboard.no_notices') }}</p>
                                    </div>
                                </div>
                            </section>

                            <!-- ============ complaints ============ -->
                            <section v-else-if="w.id === 'complaints'" :class="[card, 'p-5']">
                                <div class="flex items-center justify-between">
                                    <h3 class="flex items-center gap-2 text-[15px] font-semibold text-slate-900 dark:text-foreground"><MessageSquareWarning class="h-4 w-4 text-amber-500" />{{ t('dashboard.complaints') }}</h3>
                                    <button type="button" class="inline-flex items-center gap-0.5 whitespace-nowrap text-xs font-medium text-[#9b1c2e] hover:underline dark:text-rose-300" @click="openDetail({ metric: 'complaints', filter: 'active', title: t('dashboard.complaints') })">
                                        {{ t('dashboard.view_all') }}<ChevronRight class="h-3.5 w-3.5" />
                                    </button>
                                </div>
                                <div class="mt-3 flex items-baseline gap-3">
                                    <span class="text-4xl font-bold tabular-nums text-slate-900 dark:text-foreground">{{ d!.complaints.active }}</span>
                                    <span class="text-sm text-slate-500 dark:text-muted-foreground">{{ t('dashboard.complaints_open') }}</span>
                                    <span v-if="d!.complaints.overdue > 0" class="ml-auto rounded-md bg-rose-100 px-2.5 py-1 text-xs font-semibold text-rose-700 dark:bg-rose-500/15 dark:text-rose-300">{{ t('dashboard.overdue_n', { n: d!.complaints.overdue }) }}</span>
                                </div>
                                <div class="mt-3 flex flex-col gap-2.5 border-t pt-3 text-sm">
                                    <button type="button" class="flex items-center justify-between rounded-lg px-1 py-1 hover:bg-slate-50 dark:hover:bg-muted/40" @click="openDetail({ metric: 'complaints', filter: 'overdue', title: t('dashboard.complaints_overdue') })">
                                        <span class="text-slate-600 dark:text-muted-foreground">{{ t('dashboard.complaints_overdue') }}</span><b class="tabular-nums">{{ d!.complaints.overdue }}</b>
                                    </button>
                                    <button type="button" class="flex items-center justify-between rounded-lg px-1 py-1 hover:bg-slate-50 dark:hover:bg-muted/40" @click="openDetail({ metric: 'complaints', filter: 'urgent', title: t('dashboard.complaints_urgent') })">
                                        <span class="text-slate-600 dark:text-muted-foreground">{{ t('dashboard.complaints_urgent') }}</span><b class="tabular-nums">{{ d!.complaints.urgent }}</b>
                                    </button>
                                </div>
                                <div class="mt-2 flex flex-col divide-y border-t">
                                    <button v-for="c in d!.complaints.list" :key="c.id" type="button" class="flex items-center gap-3 py-2.5 text-left transition hover:opacity-80" @click="openDetail({ metric: 'complaints', filter: c.overdue ? 'overdue' : c.priority === 'urgent' ? 'urgent' : 'active', title: t('dashboard.complaints') })">
                                        <div class="min-w-0 flex-1">
                                            <div class="truncate text-[13px] font-semibold">{{ c.title }}</div>
                                            <div class="truncate text-xs text-slate-500 dark:text-muted-foreground">{{ c.ticket_no }} · {{ c.place }}</div>
                                        </div>
                                        <span v-if="c.priority === 'urgent'" class="whitespace-nowrap rounded-md bg-rose-100 px-2 py-1 text-[11px] font-semibold text-rose-700">{{ t('enums.complaint_priority.urgent') }}</span>
                                    </button>
                                    <div v-if="d!.complaints.list.length === 0" class="flex flex-col items-center gap-2 py-6 text-center text-sm text-slate-500">
                                        <CircleCheck class="h-8 w-8 text-emerald-500" />
                                        <p>{{ t('dashboard.no_complaints') }}</p>
                                    </div>
                                </div>
                            </section>

                            <!-- ============ action center ============ -->
                            <section v-else-if="w.id === 'actions'" :class="[card, 'p-5']">
                                <h3 class="flex items-center gap-2 text-[15px] font-semibold text-slate-900 dark:text-foreground"><Zap class="h-4 w-4 text-amber-500" />{{ t('dashboard.action_center') }}</h3>
                                <div class="mt-4 grid gap-3 [grid-template-columns:repeat(auto-fill,minmax(125px,1fr))]">
                                    <component
                                        :is="a.detail ? 'button' : Link"
                                        v-for="a in actions"
                                        :key="a.key"
                                        v-bind="a.detail ? { type: 'button' } : { href: a.href }"
                                        class="group flex flex-col rounded-xl border p-3.5 text-left transition hover:-translate-y-0.5 hover:shadow-md"
                                        :class="tiles[a.tone].box"
                                        @click="a.detail && openDetail(a.detail)"
                                    >
                                        <div class="flex items-center justify-between">
                                            <component :is="a.icon" class="h-[18px] w-[18px]" :class="tiles[a.tone].icon" />
                                            <ChevronRight class="h-4 w-4 text-slate-400 transition group-hover:translate-x-0.5" />
                                        </div>
                                        <div class="mt-2 truncate text-2xl font-extrabold leading-none tabular-nums text-slate-900 dark:text-white" :class="tiles[a.tone].num">{{ a.value }}</div>
                                        <div class="mt-1.5 truncate text-sm font-semibold text-slate-800 dark:text-slate-100">{{ a.label }}</div>
                                        <div v-if="a.sub" class="mt-0.5 truncate text-xs font-medium text-slate-600 dark:text-slate-300">{{ a.sub }}</div>
                                    </component>
                                </div>
                            </section>

                            <!-- ============ defaulters ============ -->
                            <section v-else-if="w.id === 'defaulters'" :class="[card, 'p-5']">
                                <div class="flex items-center justify-between">
                                    <h3 class="flex items-center gap-2 text-[15px] font-semibold text-slate-900 dark:text-foreground"><Users class="h-4 w-4 text-rose-500" />{{ t('dashboard.defaulters') }}</h3>
                                    <Link :href="route('rental.due.index')" class="inline-flex items-center gap-0.5 whitespace-nowrap text-xs font-medium text-[#9b1c2e] hover:underline dark:text-rose-300"
                                        >{{ t('dashboard.view_all') }}<ChevronRight class="h-3.5 w-3.5"
                                    /></Link>
                                </div>
                                <div class="mt-3 flex flex-col divide-y">
                                    <div v-for="r in d!.defaulters" :key="r.tenant_id" class="flex items-center gap-3 py-2.5">
                                        <div class="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-rose-100 text-[11px] font-bold text-rose-600 dark:bg-rose-500/15 dark:text-rose-300">{{ initials(r.name) }}</div>
                                        <div class="min-w-0 flex-1">
                                            <Link :href="route('rental.tenants.ledger', r.tenant_id)" class="block truncate text-[13px] font-semibold hover:underline">{{ r.name }}</Link>
                                            <div class="truncate text-xs text-slate-500 dark:text-muted-foreground">{{ r.place }} · {{ t('dashboard.since', { date: r.oldest_due }) }}</div>
                                        </div>
                                        <span class="whitespace-nowrap rounded-md bg-rose-100 px-2.5 py-1 text-xs font-bold tabular-nums text-rose-700 dark:bg-rose-500/15 dark:text-rose-300">{{ money(r.amount) }}</span>
                                    </div>
                                    <div v-if="d!.defaulters.length === 0" class="flex flex-col items-center gap-2 py-8 text-center text-sm text-slate-500">
                                        <CircleCheck class="h-9 w-9 text-emerald-500" />
                                        <p>{{ t('dashboard.no_defaulters') }}</p>
                                    </div>
                                </div>
                            </section>

                            <!-- ============ roles & modules ============ -->
                            <section v-else-if="w.id === 'access'" :class="[card, 'grid gap-4 p-5 md:grid-cols-2 md:divide-x']">
                                <div class="flex flex-col gap-3 md:pr-5">
                                    <div class="flex items-center gap-2 text-sm font-semibold"><ShieldCheck class="h-4 w-4 text-[#9b1c2e]" />{{ t('dashboard.roles') }}</div>
                                    <div v-if="roles.length" class="flex flex-wrap gap-2">
                                        <span v-for="r in roles" :key="r" class="rounded-full bg-[#9b1c2e]/10 px-3 py-1 text-xs font-semibold text-[#9b1c2e] dark:bg-[#9b1c2e]/20 dark:text-rose-300">{{ r }}</span>
                                    </div>
                                    <p v-else class="text-sm text-muted-foreground">{{ t('dashboard.no_role') }}</p>
                                </div>
                                <div class="flex flex-col gap-3 md:pl-5">
                                    <div class="flex items-center gap-2 text-sm font-semibold"><Layers class="h-4 w-4 text-teal-500" />{{ t('dashboard.modules') }}</div>
                                    <div class="flex flex-wrap gap-2">
                                        <span v-for="m in modules" :key="m" class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-3 py-1 text-xs font-medium text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300">
                                            <CircleCheck class="h-3.5 w-3.5" />
                                            {{ t(`dashboard.module_${m}`) }}
                                        </span>
                                    </div>
                                </div>
                            </section>
                        </div>
                    </div>
                </TransitionGroup>
            </div>
        </div>
        <DashboardDetail :query="detail" @close="detail = null" />
    </AppLayout>
</template>

<style scoped>
.ep-login-title {
    font-family: 'Libre Baskerville', Georgia, 'Times New Roman', serif;
}
</style>
