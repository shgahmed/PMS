<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import InventoryTabs from '@/components/inventory/InventoryTabs.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

interface Line {
    item_id: number | string;
    qty: number | string;
    unit_cost: number | string;
}

const props = defineProps<{
    order: { id: number; po_no: string; vendor_id: number; store_id: number; order_date: string; expected_on: string | null; terms: string | null; notes: string | null; lines: Line[] } | null;
    vendors: { id: number; name: string }[];
    stores: { id: number; name: string; building: string | null }[];
    items: { id: number; code: string | null; name: string; unit: string; unit_cost: number }[];
    today: string;
}>();

const { t } = useI18n();
const o = props.order;
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('po.title'), href: '/purchasing' },
    { title: o ? o.po_no : t('po.add'), href: '#' },
]);

const form = useForm({
    vendor_id: (o?.vendor_id ?? '') as number | string,
    store_id: (o?.store_id ?? (props.stores.length === 1 ? props.stores[0].id : '')) as number | string,
    order_date: o?.order_date ?? props.today,
    expected_on: o?.expected_on ?? '',
    terms: o?.terms ?? '',
    notes: o?.notes ?? '',
    lines: (o?.lines?.length ? o.lines.map((l) => ({ ...l })) : [{ item_id: '', qty: '', unit_cost: '' }]) as Line[],
});

const itemOf = (id: number | string) => props.items.find((i) => i.id === Number(id));
const pick = (l: Line) => {
    const it = itemOf(l.item_id);
    if (it && (l.unit_cost === '' || Number(l.unit_cost) === 0)) l.unit_cost = it.unit_cost || '';
};
const add = () => form.lines.push({ item_id: '', qty: '', unit_cost: '' });
const remove = (i: number) => form.lines.splice(i, 1);
const lineTotal = (l: Line) => (Number(l.qty) || 0) * (Number(l.unit_cost) || 0);
const total = computed(() => form.lines.reduce((s, l) => s + lineTotal(l), 0));
const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const submit = () => (o ? form.put(route('core.purchasing.update', o.id)) : form.post(route('core.purchasing.store')));
const lineError = (i: number, k: string) => (form.errors as Record<string, string>)[`lines.${i}.${k}`];
</script>

<template>
    <Head :title="o ? o.po_no : t('po.add')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ o ? `${t('common.edit')} ${o.po_no}` : t('po.add') }}</h1>
            <InventoryTabs active="purchasing" />

            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <Card>
                    <CardContent class="grid gap-3 pt-6 md:grid-cols-4">
                        <FormField :label="t('contracts.vendor')" for="p_vendor" :error="form.errors.vendor_id">
                            <FormSelect id="p_vendor" v-model="form.vendor_id" :placeholder="t('common.select')" required><option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('po.deliver_to')" for="p_store" :error="form.errors.store_id">
                            <FormSelect id="p_store" v-model="form.store_id" :placeholder="t('common.select')" required><option v-for="s in stores" :key="s.id" :value="s.id">{{ s.name }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('po.order_date')" for="p_date" :error="form.errors.order_date"><Input id="p_date" type="date" v-model="form.order_date" required /></FormField>
                        <FormField :label="t('po.expected')" for="p_exp" :error="form.errors.expected_on"><Input id="p_exp" type="date" v-model="form.expected_on" :min="form.order_date" /></FormField>
                        <FormField :label="t('po.terms')" for="p_terms" :error="form.errors.terms" class="md:col-span-2"><Input id="p_terms" v-model="form.terms" /></FormField>
                        <FormField :label="t('common.notes')" for="p_notes" :error="form.errors.notes" class="md:col-span-2"><Input id="p_notes" v-model="form.notes" /></FormField>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left">
                                <tr>
                                    <th class="px-4 py-2">{{ t('inventory.item') }}</th>
                                    <th class="w-32 px-4 py-2">{{ t('po.qty') }}</th>
                                    <th class="w-36 px-4 py-2">{{ t('po.unit_cost') }}</th>
                                    <th class="w-36 px-4 py-2 text-right">{{ t('po.line_total') }}</th>
                                    <th class="w-16 px-4 py-2"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(l, i) in form.lines" :key="i" class="border-b align-top last:border-0">
                                    <td class="px-4 py-2">
                                        <FormSelect v-model="l.item_id" :placeholder="t('common.select')" required @update:model-value="pick(l)">
                                            <option v-for="it in items" :key="it.id" :value="it.id">{{ it.name }}{{ it.code ? ` (${it.code})` : '' }}</option>
                                        </FormSelect>
                                        <p v-if="lineError(i, 'item_id')" class="mt-1 text-xs text-red-600">{{ lineError(i, 'item_id') }}</p>
                                    </td>
                                    <td class="px-4 py-2">
                                        <Input type="number" min="0.001" step="0.001" v-model="l.qty" required />
                                        <span v-if="itemOf(l.item_id)" class="text-xs text-muted-foreground">{{ itemOf(l.item_id)?.unit }}</span>
                                        <p v-if="lineError(i, 'qty')" class="mt-1 text-xs text-red-600">{{ lineError(i, 'qty') }}</p>
                                    </td>
                                    <td class="px-4 py-2">
                                        <Input type="number" min="0" step="0.0001" v-model="l.unit_cost" required />
                                        <p v-if="lineError(i, 'unit_cost')" class="mt-1 text-xs text-red-600">{{ lineError(i, 'unit_cost') }}</p>
                                    </td>
                                    <td class="px-4 py-2 pt-4 text-right">{{ money(lineTotal(l)) }}</td>
                                    <td class="px-4 py-2 text-right"><Button v-if="form.lines.length > 1" type="button" size="sm" variant="ghost" @click="remove(i)">✕</Button></td>
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr class="border-t font-semibold">
                                    <td class="px-4 py-2" colspan="3">{{ t('po.total') }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(total) }}</td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                        <p v-if="form.errors.lines" class="px-4 pb-2 text-sm text-red-600">{{ form.errors.lines }}</p>
                    </CardContent>
                </Card>

                <div class="flex gap-2">
                    <Button type="button" variant="outline" @click="add">{{ t('inventory.add_line') }}</Button>
                    <Button type="submit" :disabled="form.processing">{{ t('po.save_draft') }}</Button>
                    <Button as-child variant="ghost"><Link :href="o ? route('core.purchasing.show', o.id) : route('core.purchasing.index')">{{ t('common.cancel') }}</Link></Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
