<script setup lang="ts">
import FormSelect from '@/components/FormSelect.vue';
import MonthPicker from '@/components/MonthPicker.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    results: Record<string, any>[];
    buildings: { id: number; name: string }[];
    buildingId: number | null;
    month: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.meters'), href: '/rental/meters' },
    { title: t('meters.reconcile'), href: '#' },
]);

const f = reactive({ building_id: props.buildingId ? String(props.buildingId) : '', month: props.month });
watch(f, () => {
    const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    router.get(route('rental.meters.reconcile'), query, { preserveState: true, replace: true });
});

const maxMonth = new Date().toISOString().slice(0, 7);
const badge: Record<string, string> = {
    ok: 'bg-green-100 text-green-800',
    check: 'bg-red-100 text-red-800',
    incomplete: 'bg-amber-100 text-amber-800',
    no_main: 'bg-muted text-muted-foreground',
    no_usage: 'bg-muted text-muted-foreground',
};
const n = (v: number | null) => (v === null ? '—' : Number(v).toLocaleString(undefined, { maximumFractionDigits: 1 }));
</script>

<template>
    <Head :title="t('meters.reconcile')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('meters.reconcile') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('meters.reconcile_hint') }}</p>
                </div>
                <Button as-child variant="outline"><Link :href="route('rental.meters.index', { building_id: buildingId, month })">{{ t('meters.sheet') }}</Link></Button>
            </div>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <FormSelect v-model="f.building_id"><option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option></FormSelect>
                <MonthPicker v-model="f.month" :max="maxMonth" />
            </div>

            <p v-if="results.length === 0" class="py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</p>

            <div class="grid gap-4 lg:grid-cols-3">
                <Card v-for="r in results" :key="r.type">
                    <CardContent class="flex flex-col gap-2 pt-6">
                        <div class="flex items-center justify-between">
                            <h2 class="text-lg font-semibold">{{ t(`enums.meter_type.${r.type}`) }}</h2>
                            <span class="rounded-full px-2 py-0.5 text-xs" :class="badge[r.status]">{{ t(`meters.status_${r.status}`) }}</span>
                        </div>
                        <div class="flex justify-between text-sm"><span class="text-muted-foreground">{{ t('meters.main_used') }}</span><b>{{ n(r.main_units) }}</b></div>
                        <div class="flex justify-between text-sm"><span class="text-muted-foreground">{{ t('meters.sub_used', { n: r.sub_count }) }}</span><b>{{ n(r.sub_units) }}</b></div>
                        <div class="flex justify-between border-t pt-2 text-sm">
                            <span class="text-muted-foreground">{{ t('meters.loss') }}</span>
                            <b :class="{ 'text-red-600': r.status === 'check' }">{{ n(r.loss) }}<template v-if="r.loss_pct !== null"> ({{ n(r.loss_pct) }}%)</template></b>
                        </div>
                        <p v-if="r.status === 'check'" class="text-xs text-red-700">{{ r.loss < 0 ? t('meters.loss_negative') : t('meters.loss_high', { n: r.threshold }) }}</p>
                        <div v-if="r.missing.length" class="text-xs text-amber-800">
                            {{ t('meters.missing') }}:
                            <span v-for="m in r.missing" :key="m.id" class="mr-1 rounded bg-amber-100 px-1.5 py-0.5">{{ m.meter_no }}</span>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </div>
    </AppLayout>
</template>
