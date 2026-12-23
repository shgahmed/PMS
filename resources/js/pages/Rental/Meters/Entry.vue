<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import MeterRow from '@/components/rental/MeterRow.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import MonthPicker from '@/components/MonthPicker.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    rows: Record<string, any>[];
    buildings: { id: number; name: string }[];
    buildingId: number | null;
    month: string;
    progress: { done: number; total: number; flagged: number };
    missingRates: string[];
    today: string;
    canManage: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.meters'), href: '/rental/meters' },
]);

const f = reactive({ building_id: props.buildingId ? String(props.buildingId) : '', month: props.month });
watch(f, () => {
    const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    router.get(route('rental.meters.index'), query, { preserveState: true, replace: true });
});

const maxMonth = props.today.slice(0, 7);
const groups = computed(() => {
    const by: Record<string, Record<string, any>[]> = {};
    props.rows.forEach((r) => (by[r.type] ??= []).push(r));
    return Object.entries(by);
});
const pct = computed(() => (props.progress.total ? Math.round((props.progress.done * 100) / props.progress.total) : 0));
</script>

<template>
    <Head :title="t('nav.rental.meters')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('meters.title') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('meters.hint') }}</p>
                </div>
                <div v-if="can('rental.meters.setup') || can('rental.meters.rates') || can('rental.meters.reconcile')" class="flex flex-wrap gap-2">
<Button v-if="can('rental.meters.setup')" as-child variant="outline" size="sm"><Link :href="route('rental.meters.setup.index')">{{ t('meters.setup') }}</Link></Button>
        <Button v-if="can('rental.meters.rates')" as-child variant="outline" size="sm"><Link :href="route('rental.meters.rates.index')">{{ t('meters.rates') }}</Link></Button>
        <Button v-if="can('rental.meters.reconcile')" as-child variant="outline" size="sm"><Link :href="route('rental.meters.reconcile', { building_id: buildingId, month })">{{ t('meters.reconcile') }}</Link></Button>
                </div>
            </div>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <FormSelect v-model="f.building_id">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <MonthPicker v-model="f.month" :max="maxMonth" />
            </div>

            <Card v-if="progress.total">
                <CardContent class="flex flex-col gap-2 pt-6">
                    <div class="flex flex-wrap items-center justify-between text-sm">
                        <span>{{ t('meters.progress', { done: progress.done, total: progress.total }) }}</span>
                        <span v-if="progress.flagged" class="text-amber-700">{{ t('meters.flagged_n', { n: progress.flagged }) }}</span>
                    </div>
                    <div class="h-2 w-full overflow-hidden rounded bg-muted"><div class="h-full bg-green-500" :style="{ width: pct + '%' }"></div></div>
                </CardContent>
            </Card>

            <p v-for="type in missingRates" :key="type" class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">
                {{ t('meters.no_tariff', { type: t(`enums.meter_type.${type}`) }) }}
                <Link v-if="can('rental.meters.rates')" :href="route('rental.meters.rates.index')" class="ml-1 underline">{{ t('meters.rates') }}</Link>
            </p>

            <p v-if="rows.length === 0" class="py-8 text-center text-muted-foreground">{{ t('meters.none') }}</p>

            <section v-for="[type, list] in groups" :key="type" class="flex flex-col gap-2">
                <h2 class="text-lg font-semibold">{{ t(`enums.meter_type.${type}`) }}</h2>
                <MeterRow v-for="r in list" :key="`${r.meter_id}-${month}`" :row="r" :month="month" :today="today" />
            </section>
        </div>
    </AppLayout>
</template>
