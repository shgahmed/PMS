<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import InventoryActionButtons from '@/components/inventory/InventoryActionButtons.vue';
import InventoryTabs from '@/components/inventory/InventoryTabs.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    item_id: number;
    code: string | null;
    name: string;
    unit: string;
    system: number;
}

const props = defineProps<{
    stores: { id: number; name: string; building: string | null }[];
    storeId: number | null;
    items: Row[];
    today: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.inventory'), href: '/inventory' },
    { title: t('inventory.count'), href: '#' },
]);

const store = ref<number | string>(props.storeId ?? '');
watch(store, (id) => id !== props.storeId && router.get(route('core.inventory.count.create'), { store_id: id }, { preserveState: false }));

const form = useForm({
    store_id: props.storeId ?? '',
    date: props.today,
    notes: '',
    counted: Object.fromEntries(props.items.map((i) => [i.item_id, ''])) as Record<number, number | string>,
});

const num = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 3 });
const diff = (r: Row) => (form.counted[r.item_id] === '' ? null : Math.round((Number(form.counted[r.item_id]) - r.system) * 1000) / 1000);
const changed = computed(() => props.items.filter((r) => (diff(r) ?? 0) !== 0).length);
const search = ref('');
const shown = computed(() => props.items.filter((r) => !search.value || `${r.name} ${r.code ?? ''}`.toLowerCase().includes(search.value.toLowerCase())));

const submit = () => {
    form.transform((d) => ({
        store_id: d.store_id,
        date: d.date,
        notes: d.notes,
        counts: props.items.map((r) => ({ item_id: r.item_id, counted: d.counted[r.item_id] })),
    })).post(route('core.inventory.count.store'));
};
</script>

<template>
    <Head :title="t('inventory.count')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.inventory') }}</h1>
                <InventoryActionButtons active="count" />
            </div>
            <InventoryTabs active="count" />
            <p class="text-sm text-muted-foreground">{{ t('inventory.count_hint') }}</p>

            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <Card>
                    <CardContent class="grid gap-3 pt-6 md:grid-cols-4">
                        <FormField :label="t('inventory.store')" for="c_store">
                            <FormSelect id="c_store" v-model="store"><option v-for="s in stores" :key="s.id" :value="s.id">{{ s.name }}{{ s.building ? ` (${s.building})` : '' }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('inventory.date')" for="c_date" :error="form.errors.date"><Input id="c_date" type="date" v-model="form.date" :max="today" required /></FormField>
                        <FormField :label="t('common.notes')" for="c_notes" :error="form.errors.notes"><Input id="c_notes" v-model="form.notes" /></FormField>
                        <FormField :label="t('inventory.item')" for="c_search"><Input id="c_search" v-model="search" :placeholder="t('inventory.search')" /></FormField>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left">
                                <tr>
                                    <th class="px-4 py-2">{{ t('inventory.item') }}</th>
                                    <th class="px-4 py-2 text-right">{{ t('inventory.in_books') }}</th>
                                    <th class="px-4 py-2">{{ t('inventory.counted') }}</th>
                                    <th class="px-4 py-2 text-right">{{ t('inventory.difference') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="r in shown" :key="r.item_id" class="border-b last:border-0">
                                    <td class="px-4 py-2"><span class="font-medium">{{ r.name }}</span> <span class="text-xs text-muted-foreground">{{ r.code }}</span></td>
                                    <td class="px-4 py-2 text-right">{{ num(r.system) }} {{ r.unit }}</td>
                                    <td class="px-4 py-2"><Input v-model="form.counted[r.item_id]" type="number" step="0.001" min="0" class="w-32" /></td>
                                    <td class="px-4 py-2 text-right font-medium" :class="(diff(r) ?? 0) < 0 ? 'text-red-600' : (diff(r) ?? 0) > 0 ? 'text-green-700' : ''">
                                        <template v-if="diff(r) !== null && diff(r) !== 0">{{ diff(r)! > 0 ? '+' : '' }}{{ num(diff(r)!) }}</template>
                                    </td>
                                </tr>
                                <tr v-if="items.length === 0"><td colspan="4" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>

                <p v-if="form.errors.counts" class="text-sm text-red-600">{{ form.errors.counts }}</p>
                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing || items.length === 0">{{ t('inventory.post_count') }}</Button>
                    <span class="text-sm text-muted-foreground">{{ t('inventory.n_differences', { n: changed }) }}</span>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
