<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { X } from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

export interface DetailQuery {
    metric: string;
    filter?: string;
    month?: string;
    building_id?: number;
    title: string;
}

interface DetailRow {
    title: string;
    subtitle?: string | null;
    value?: string | null;
    status?: string | null;
    href?: string | null;
    group?: string | null;
}

interface DetailPayload {
    metric: string;
    summary: { key: string; value: string }[];
    rows: DetailRow[];
    truncated: boolean;
    more: string | null;
}

const props = defineProps<{ query: DetailQuery | null }>();
const emit = defineEmits<{ close: [] }>();

const { t, te } = useI18n();
const loading = ref(false);
const error = ref('');
const data = ref<DetailPayload | null>(null);

const money = (v: string | null | undefined) => (v === null || v === undefined || v === '' ? '' : Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 }));

    const statusText = (status: string | null | undefined) => {
    if (!status) return '';
    if (te(`enums.unit_status.${status}`)) return t(`enums.unit_status.${status}`);
    if (te(`enums.complaint_status.${status}`)) return t(`enums.complaint_status.${status}`);
    if (te(`notices.${status}`)) return t(`notices.${status}`);
    return status;
};

const subtitle = (row: DetailRow) => {
    const status = statusText(row.status);
    if (!row.subtitle) return status;
    if (row.status && row.subtitle.includes(row.status)) return row.subtitle.replace(row.status, status);
    return status ? `${row.subtitle} · ${status}` : row.subtitle;
};

const summaryLabel = (key: string) => {
    const map: Record<string, string> = {
        count: t('dashboard.detail_count'),
        amount: t('dashboard.detail_amount'),
        income: t('dashboard.income'),
        expense: t('dashboard.expense'),
        net: t('dashboard.net'),
        units: t('dashboard.kpi_units'),
        occupied: t('dashboard.occupied'),
    };
    return map[key] ?? key;
};

async function load(query: DetailQuery) {
    loading.value = true;
    error.value = '';
    data.value = null;
    const params = new URLSearchParams({ metric: query.metric });
    if (query.filter) params.set('filter', query.filter);
    if (query.month) params.set('month', query.month);
    if (query.building_id) params.set('building_id', String(query.building_id));

    try {
        const res = await fetch(`${route('dashboard.details')}?${params}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        if (!res.ok) throw new Error(String(res.status));
        data.value = await res.json();
    } catch {
        error.value = t('dashboard.detail_error');
    } finally {
        loading.value = false;
    }
}

watch(
    () => props.query,
    (query) => {
        document.body.style.overflow = query ? 'hidden' : '';
        if (query) load(query);
    },
);

const onKey = (e: KeyboardEvent) => {
    if (e.key === 'Escape' && props.query) emit('close');
};
onMounted(() => window.addEventListener('keydown', onKey));
onUnmounted(() => {
    window.removeEventListener('keydown', onKey);
    document.body.style.overflow = '';
});

const open = computed(() => props.query !== null);
</script>

<template>
    <Teleport to="body">
        <div v-if="open" class="fixed inset-0 z-50">
            <button type="button" class="absolute inset-0 bg-slate-900/45" :aria-label="t('common.close')" @click="emit('close')" />

            <section
                class="absolute inset-x-0 bottom-0 flex max-h-[88vh] flex-col rounded-t-2xl bg-white shadow-2xl dark:bg-card md:inset-y-0 md:left-auto md:right-0 md:h-full md:max-h-none md:w-[min(28rem,100%)] md:rounded-none"
                role="dialog"
                aria-modal="true"
            >
                <header class="flex items-start justify-between gap-3 border-b px-4 py-3 md:px-5">
                    <div class="min-w-0">
                        <h2 class="truncate text-base font-semibold text-slate-900 dark:text-foreground">{{ query?.title }}</h2>
                        <p class="text-xs text-slate-500 dark:text-muted-foreground">{{ t('dashboard.detail_hint') }}</p>
                    </div>
                    <button type="button" class="grid h-8 w-8 shrink-0 place-items-center rounded-full hover:bg-slate-100 dark:hover:bg-muted" @click="emit('close')">
                        <X class="h-4 w-4" />
                    </button>
                </header>

                <div v-if="data?.summary.length" class="grid grid-cols-2 gap-2 border-b px-4 py-3 sm:grid-cols-3 md:px-5">
                    <div v-for="s in data.summary" :key="s.key" class="rounded-xl bg-slate-50 px-3 py-2 dark:bg-muted/50">
                        <div class="text-[11px] text-slate-500 dark:text-muted-foreground">{{ summaryLabel(s.key) }}</div>
                        <div class="truncate text-sm font-bold tabular-nums">{{ ['count', 'units', 'occupied'].includes(s.key) ? s.value : money(s.value) }}</div>
                    </div>
                </div>

                <div class="min-h-0 flex-1 overflow-y-auto px-2 py-2 md:px-3">
                    <p v-if="loading" class="px-3 py-8 text-center text-sm text-slate-500">{{ t('dashboard.detail_loading') }}</p>
                    <p v-else-if="error" class="px-3 py-8 text-center text-sm text-rose-600">{{ error }}</p>
                    <p v-else-if="!data?.rows.length" class="px-3 py-8 text-center text-sm text-slate-500">{{ t('common.no_data') }}</p>
                    <ul v-else class="divide-y">
                        <li v-for="(row, i) in data.rows" :key="i">
                            <component
                                :is="row.href ? Link : 'div'"
                                :href="row.href || undefined"
                                class="flex items-center gap-3 rounded-xl px-3 py-2.5"
                                :class="row.href ? 'hover:bg-[rgba(155,28,46,0.05)]' : ''"
                            >
                                <div class="min-w-0 flex-1">
                                    <div class="truncate text-sm font-semibold text-slate-900 dark:text-foreground">{{ row.title }}</div>
                                    <div v-if="row.subtitle" class="truncate text-xs text-slate-500 dark:text-muted-foreground">{{ subtitle(row) }}</div>
                                </div>
                                <span v-if="row.value" class="shrink-0 text-sm font-semibold tabular-nums">{{ money(row.value) }}</span>
                            </component>
                        </li>
                    </ul>
                    <p v-if="data?.truncated" class="px-3 py-2 text-xs text-slate-500">{{ t('dashboard.detail_truncated') }}</p>
                </div>

                <footer v-if="data?.more" class="border-t px-4 py-3 md:px-5">
                    <Link :href="data.more" class="inline-flex w-full items-center justify-center rounded-xl bg-[#9b1c2e] px-4 py-2 text-sm font-semibold text-white hover:bg-[#861828]">
                        {{ t('dashboard.view_all') }}
                    </Link>
                </footer>
            </section>
        </div>
    </Teleport>
</template>
