<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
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
    type: 'receipt' | 'issue' | 'transfer' | 'adjustment';
    stores: { id: number; name: string; building_id: number | null; building: string | null }[];
    items: { id: number; code: string | null; name: string; unit: string; unit_cost: number }[];
    onHand: Record<string, Record<string, number>>;
    buildings: { id: number; name: string }[];
    vendors: { id: number; name: string }[];
    today: string;
    storeId: number | null;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.inventory'), href: '/inventory' },
    { title: t(`enums.stock_doc.${props.type}`), href: '#' },
]);

const blankLine = (): Line => ({ item_id: '', qty: '', unit_cost: '' });
const form = useForm({
    store_id: (props.storeId ?? props.stores[0]?.id ?? '') as number | string,
    to_store_id: '' as number | string,
    date: props.today,
    vendor_id: '' as number | string,
    reference: '',
    building_id: '' as number | string,
    purpose: '',
    notes: '',
    lines: [blankLine()] as Line[],
});

const store = computed(() => props.stores.find((s) => s.id === Number(form.store_id)));
const itemOf = (id: number | string) => props.items.find((i) => i.id === Number(id));
const stockOf = (line: Line) => (line.item_id === '' ? null : (props.onHand[String(form.store_id)]?.[String(line.item_id)] ?? 0));
const needsBuilding = computed(() => props.type === 'issue' && store.value && store.value.building_id === null);

const pick = (line: Line) => {
    // pre-fill the last known price on a receipt
    if (props.type === 'receipt' && line.unit_cost === '') line.unit_cost = itemOf(line.item_id)?.unit_cost ?? '';
};
const addLine = () => form.lines.push(blankLine());
const removeLine = (i: number) => form.lines.length > 1 && form.lines.splice(i, 1);

const total = computed(() => form.lines.reduce((s, l) => s + Math.abs(Number(l.qty) || 0) * (Number(l.unit_cost) || 0), 0));
const lineError = (i: number, field: string) => (form.errors as Record<string, string>)[`lines.${i}.${field}`];
const rootError = computed(() => (form.errors as Record<string, string>)['lines']);

const submit = () => {
    form.transform((d) => ({
        ...d,
        lines: d.lines.filter((l) => l.item_id !== '' || l.qty !== '').map((l) => (props.type === 'receipt' ? l : { item_id: l.item_id, qty: l.qty })),
        to_store_id: props.type === 'transfer' ? d.to_store_id : undefined,
        vendor_id: props.type === 'receipt' ? d.vendor_id : undefined,
        reference: props.type === 'receipt' ? d.reference : undefined,
        building_id: props.type === 'issue' ? d.building_id : undefined,
        purpose: props.type === 'issue' || props.type === 'adjustment' ? d.purpose : undefined,
    })).post(route('core.inventory.documents.store', props.type));
};
const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const num = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 3 });
</script>

<template>
    <Head :title="t(`enums.stock_doc.${type}`)" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <div>
                <h1 class="text-2xl font-semibold">{{ t(`enums.stock_doc.${type}`) }}</h1>
                <p class="text-sm text-muted-foreground">{{ t(`inventory.hint_${type}`) }}</p>
            </div>

            <Card>
                <CardContent class="grid gap-3 pt-6 md:grid-cols-3">
                    <FormField :label="type === 'transfer' ? t('inventory.from_store') : t('inventory.store')" for="d_store" :error="form.errors.store_id">
                        <FormSelect id="d_store" v-model="form.store_id">
                            <option v-for="s in stores" :key="s.id" :value="s.id">{{ s.name }}{{ s.building ? ` (${s.building})` : '' }}</option>
                        </FormSelect>
                    </FormField>

                    <FormField v-if="type === 'transfer'" :label="t('inventory.to_store')" for="d_to" :error="form.errors.to_store_id">
                        <FormSelect id="d_to" v-model="form.to_store_id" :placeholder="t('common.select')">
                            <option v-for="s in stores.filter((x) => x.id !== Number(form.store_id))" :key="s.id" :value="s.id">{{ s.name }}{{ s.building ? ` (${s.building})` : '' }}</option>
                        </FormSelect>
                    </FormField>

                    <FormField v-if="type === 'receipt'" :label="t('inventory.vendor')" for="d_vendor" :error="form.errors.vendor_id">
                        <FormSelect id="d_vendor" v-model="form.vendor_id" :placeholder="t('common.select')"><option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option></FormSelect>
                    </FormField>
                    <FormField v-if="type === 'receipt'" :label="t('inventory.reference')" for="d_ref" :error="form.errors.reference"><Input id="d_ref" v-model="form.reference" :placeholder="t('inventory.reference_hint')" /></FormField>

                    <FormField v-if="needsBuilding" :label="t('inventory.used_in')" for="d_building" :error="form.errors.building_id">
                        <FormSelect id="d_building" v-model="form.building_id" :placeholder="t('common.select')"><option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option></FormSelect>
                    </FormField>
                    <FormField v-if="type === 'issue' || type === 'adjustment'" :label="type === 'adjustment' ? t('inventory.reason') : t('inventory.purpose')" for="d_purpose" :error="form.errors.purpose">
                        <Input id="d_purpose" v-model="form.purpose" :required="type === 'adjustment'" />
                    </FormField>

                    <FormField :label="t('inventory.date')" for="d_date" :error="form.errors.date"><Input id="d_date" type="date" v-model="form.date" :max="today" required /></FormField>
                    <FormField :label="t('common.notes')" for="d_notes" :error="form.errors.notes" class="md:col-span-2"><Input id="d_notes" v-model="form.notes" /></FormField>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle>{{ t('inventory.lines') }}</CardTitle></CardHeader>
                <CardContent class="flex flex-col gap-3">
                    <p v-if="rootError" class="text-sm text-red-600">{{ rootError }}</p>

                    <div v-for="(l, i) in form.lines" :key="i" class="grid items-start gap-2 rounded-md border p-3 md:grid-cols-[1fr_9rem_9rem_auto]">
                        <div>
                            <FormSelect v-model="l.item_id" :placeholder="t('inventory.choose_item')" @update:model-value="pick(l)">
                                <option v-for="it in items" :key="it.id" :value="it.id">{{ it.name }}{{ it.code ? ` (${it.code})` : '' }}</option>
                            </FormSelect>
                            <p v-if="lineError(i, 'item_id')" class="mt-1 text-sm text-red-600">{{ lineError(i, 'item_id') }}</p>
                            <p v-if="l.item_id !== '' && type !== 'receipt'" class="mt-1 text-xs text-muted-foreground">
                                {{ t('inventory.on_hand') }}: {{ num(stockOf(l) ?? 0) }} {{ itemOf(l.item_id)?.unit }}
                            </p>
                        </div>
                        <div>
                            <Input v-model="l.qty" type="number" step="0.001" :min="type === 'adjustment' ? undefined : 0.001" :placeholder="type === 'adjustment' ? t('inventory.qty_signed') : t('inventory.qty')" />
                            <span v-if="itemOf(l.item_id)" class="text-xs text-muted-foreground">{{ itemOf(l.item_id)?.unit }}</span>
                            <p v-if="lineError(i, 'qty')" class="mt-1 text-sm text-red-600">{{ lineError(i, 'qty') }}</p>
                        </div>
                        <div v-if="type === 'receipt'">
                            <Input v-model="l.unit_cost" type="number" step="0.01" min="0" :placeholder="t('inventory.unit_cost')" />
                            <p v-if="lineError(i, 'unit_cost')" class="mt-1 text-sm text-red-600">{{ lineError(i, 'unit_cost') }}</p>
                        </div>
                        <div v-else></div>
                        <Button type="button" variant="ghost" size="sm" :disabled="form.lines.length === 1" @click="removeLine(i)">{{ t('common.delete') }}</Button>
                    </div>

                    <div class="flex items-center justify-between">
                        <Button type="button" variant="outline" size="sm" @click="addLine">{{ t('inventory.add_line') }}</Button>
                        <div v-if="type === 'receipt'" class="text-sm">{{ t('inventory.total') }}: <span class="font-semibold">{{ money(total) }}</span></div>
                    </div>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button as-child variant="outline"><Link :href="route('core.inventory.index')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>
