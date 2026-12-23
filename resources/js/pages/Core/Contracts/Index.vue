<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    title: string;
    contract_no: string | null;
    type: string;
    vendor: string | null;
    building: string | null;
    start_on: string;
    end_on: string | null;
    days_left: number | null;
    amount: number | null;
    billing_cycle: string;
    state: 'active' | 'expiring' | 'expired' | 'terminated';
    has_file: boolean;
}

const props = defineProps<{
    contracts: Row[];
    counts: { expired: number; expiring: number };
    buildings: { id: number; name: string }[];
    vendors: { id: number; name: string }[];
    types: string[];
    filters: { view: string; building_id?: string; vendor_id?: string; type?: string; search?: string };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.vendors'), href: '/vendors' },
    { title: t('contracts.title'), href: '/contracts' },
]);

const f = reactive({
    view: props.filters.view ?? 'running',
    search: props.filters.search ?? '',
    building_id: props.filters.building_id ?? '',
    vendor_id: props.filters.vendor_id ?? '',
    type: props.filters.type ?? '',
});
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.contracts.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const views = computed(() => [
    { key: 'running', label: t('contracts.running') },
    { key: 'attention', label: t('contracts.attention'), n: props.counts.expired + props.counts.expiring },
    { key: 'ended', label: t('contracts.ended') },
    { key: 'all', label: t('contracts.all') },
]);

const money = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 2 });
const badge = (s: Row['state']) =>
    ({ active: 'bg-green-100 text-green-800', expiring: 'bg-amber-100 text-amber-800', expired: 'bg-red-100 text-red-800', terminated: 'bg-muted text-muted-foreground' })[s];
const left = (r: Row) => (r.days_left === null ? t('contracts.open_ended') : r.days_left < 0 ? t('contracts.expired_ago', { n: -r.days_left }) : t('contracts.days_left', { n: r.days_left }));

const act = (name: string, id: number) => router.post(route(name, id), {}, { preserveScroll: true });
const remove = (id: number) => confirm(t('common.confirm_delete')) && router.delete(route('core.contracts.destroy', id), { preserveScroll: true });
</script>

<template>
    <Head :title="t('contracts.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('contracts.title') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('contracts.hint') }}</p>
                </div>
                <div class="flex gap-2">
<Button v-if="can('core.contracts.open_vendors')" as-child variant="outline"><Link :href="route('core.vendors.index')">{{ t('nav.core.vendors') }}</Link></Button>
            <Button v-if="can('core.contracts.add')" as-child><Link :href="route('core.contracts.create')">{{ t('contracts.add') }}</Link></Button>
                </div>
            </div>

            <div class="flex flex-wrap gap-2">
                <Button v-for="v in views" :key="v.key" size="sm" :variant="f.view === v.key ? 'default' : 'outline'" @click="f.view = v.key">
                    {{ v.label }}<span v-if="v.n" class="ml-1.5 rounded-full bg-red-600 px-1.5 text-xs text-white">{{ v.n }}</span>
                </Button>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <Input v-model="f.search" :placeholder="t('contracts.search')" />
                <FormSelect v-model="f.vendor_id" :placeholder="t('contracts.all_vendors')"><option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option></FormSelect>
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')"><option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option></FormSelect>
                <FormSelect v-model="f.type" :placeholder="t('common.all_types')"><option v-for="x in types" :key="x" :value="x">{{ t(`enums.contract_type.${x}`) }}</option></FormSelect>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('contracts.contract') }}</th>
                                <th class="px-4 py-2">{{ t('contracts.vendor') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('contracts.period') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('contracts.amount') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in contracts" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2">
                                    <div class="font-medium">{{ r.title }}</div>
                                    <div class="text-xs text-muted-foreground">{{ [t(`enums.contract_type.${r.type}`), r.contract_no].filter(Boolean).join(' · ') }}</div>
                                </td>
                                <td class="px-4 py-2">{{ r.vendor }}</td>
                                <td class="px-4 py-2">{{ r.building ?? t('inventory.head_office') }}</td>
                                <td class="px-4 py-2">{{ r.start_on }} → {{ r.end_on ?? '∞' }}</td>
                                <td class="px-4 py-2 text-right">
                                    <template v-if="r.amount !== null">{{ money(r.amount) }}<div class="text-xs text-muted-foreground">{{ t(`enums.billing_cycle.${r.billing_cycle}`) }}</div></template>
                                </td>
                                <td class="px-4 py-2">
                                    <span class="rounded-full px-2 py-0.5 text-xs" :class="badge(r.state)">{{ t(`contracts.state.${r.state}`) }}</span>
                                    <div v-if="r.state !== 'terminated'" class="mt-0.5 text-xs text-muted-foreground">{{ left(r) }}</div>
                                </td>
                                <td class="whitespace-nowrap px-4 py-2 text-right">
                                    <Button v-if="r.has_file && can('core.contracts.download')" as-child size="sm" variant="ghost"><a :href="route('core.contracts.file', r.id)" target="_blank">{{ t('contracts.file') }}</a></Button>
                                    <Button v-if="can('core.contracts.edit')" as-child size="sm" variant="outline"><Link :href="route('core.contracts.edit', r.id)">{{ t('common.edit') }}</Link></Button>
                                    <Button v-if="r.state === 'terminated' && can('core.contracts.reactivate')" size="sm" variant="ghost" @click="act('core.contracts.reactivate', r.id)">{{ t('contracts.reactivate') }}</Button>
                                    <Button v-else-if="r.state !== 'terminated' && can('core.contracts.terminate')" size="sm" variant="ghost" @click="act('core.contracts.terminate', r.id)">{{ t('contracts.end') }}</Button>
                                    <Button v-if="can('core.contracts.delete')" size="sm" variant="ghost" @click="remove(r.id)">{{ t('common.delete') }}</Button>
                                </td>
                            </tr>
                            <tr v-if="contracts.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
