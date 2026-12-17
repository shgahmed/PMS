<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    project: { id: number; code: string; name: string };
    workOrder: {
        id: number; wo_no: string; vendor_id: number; phase_id: number | null; title: string; type: string; start_date: string | null; end_date: string | null;
        advance_percent: number; retention_percent: number; tax_percent: number; terms: string | null; decision_note: string | null;
        items: { description: string; unit: string; qty: number; rate: number; boq_item_id: number | null }[];
    } | null;
    types: string[];
    vendors: { id: number; name: string; type: string }[];
    phases: { id: number; name: string; name_bn: string | null }[];
    boqItems: { id: number; code: string | null; description: string; unit: string; qty: string; rate: string }[];
    defaults: { tax: number; retention: number };
}>();

const { t, locale } = useI18n();
const w = props.workOrder;
const title = computed(() => (w ? `${t('wo.edit')} ${w.wo_no}` : t('wo.new')));
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('wo.title'), href: route('construction.workorders.index', { project: props.project.id }) },
    { title: title.value, href: '#' },
]);

type Item = { description: string; unit: string; qty: string | number; rate: string | number; boq_item_id: string };
const blank = (): Item => ({ description: '', unit: 'sft', qty: '', rate: '', boq_item_id: '' });
const form = useForm({
    title: w?.title ?? '',
    vendor_id: w ? String(w.vendor_id) : '',
    type: w?.type ?? 'item_rate',
    phase_id: w?.phase_id ? String(w.phase_id) : '',
    start_date: w?.start_date ?? '',
    end_date: w?.end_date ?? '',
    advance_percent: w?.advance_percent ?? 0,
    retention_percent: w?.retention_percent ?? props.defaults.retention,
    tax_percent: w?.tax_percent ?? props.defaults.tax,
    terms: w?.terms ?? '',
    send: false,
    items: (w?.items.length ? w.items.map((i) => ({ description: i.description, unit: i.unit, qty: i.qty, rate: i.rate, boq_item_id: i.boq_item_id ? String(i.boq_item_id) : '' })) : [blank()]) as Item[],
});

const lump = computed(() => form.type === 'lump_sum');
const total = computed(() => form.items.reduce((s, i) => s + (lump.value ? 1 : Number(i.qty) || 0) * (Number(i.rate) || 0), 0));
const money = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 2 });
const phaseName = (p: { name: string; name_bn: string | null }) => (locale.value === 'bn' && p.name_bn ? p.name_bn : p.name);
const pick = (i: Item) => {
    const b = props.boqItems.find((x) => String(x.id) === i.boq_item_id);
    if (b && !i.description) {
        i.description = b.description;
        i.unit = b.unit;
        i.qty = b.qty;
    }
};
const submit = (send: boolean) => {
    form.transform((d) => ({ ...d, send, items: d.items.map((i) => ({ ...i, boq_item_id: i.boq_item_id || null, qty: lump.value ? 1 : i.qty })) }));
    if (w) form.put(route('construction.projects.workorders.update', [props.project.id, w.id]));
    else form.post(route('construction.projects.workorders.store', props.project.id));
};
const err = (k: string) => (form.errors as Record<string, string>)[k];
</script>

<template>
    <Head :title="title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ title }}<span class="ml-2 text-base font-normal text-muted-foreground">{{ project.name }}</span></h1>
            <p v-if="w?.decision_note" class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">{{ t('wo.rejected_note') }}: {{ w.decision_note }}</p>

            <form class="flex flex-col gap-4" @submit.prevent="submit(false)">
                <Card>
                    <CardContent class="grid gap-4 pt-6 md:grid-cols-3">
                        <FormField :label="t('wo.title_field')" for="w_title" :error="form.errors.title" class="md:col-span-2"><Input id="w_title" v-model="form.title" maxlength="200" required /></FormField>
                        <FormField :label="t('wo.type_label')" for="w_type" :error="form.errors.type">
                            <FormSelect id="w_type" v-model="form.type"><option v-for="k in types" :key="k" :value="k">{{ t(`wo.type.${k}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('wo.contractor')" for="w_vendor" :error="form.errors.vendor_id">
                            <FormSelect id="w_vendor" v-model="form.vendor_id" :placeholder="t('common.select')"><option v-for="v in vendors" :key="v.id" :value="String(v.id)">{{ v.name }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('wo.phase')" for="w_phase" :error="form.errors.phase_id">
                            <FormSelect id="w_phase" v-model="form.phase_id" :placeholder="t('wo.no_phase')"><option v-for="p in phases" :key="p.id" :value="String(p.id)">{{ phaseName(p) }}</option></FormSelect>
                        </FormField>
                        <div class="grid grid-cols-2 gap-2">
                            <FormField :label="t('wo.start')" for="w_s" :error="form.errors.start_date"><Input id="w_s" type="date" v-model="form.start_date" /></FormField>
                            <FormField :label="t('wo.end')" for="w_e" :error="form.errors.end_date"><Input id="w_e" type="date" v-model="form.end_date" /></FormField>
                        </div>
                        <FormField :label="t('wo.advance')" for="w_adv" :error="form.errors.advance_percent"><Input id="w_adv" type="number" min="0" max="100" step="0.01" v-model="form.advance_percent" /></FormField>
                        <FormField :label="t('wo.retention')" for="w_ret" :error="form.errors.retention_percent"><Input id="w_ret" type="number" min="0" max="30" step="0.01" v-model="form.retention_percent" /></FormField>
                        <FormField :label="t('wo.tax')" for="w_tax" :error="form.errors.tax_percent"><Input id="w_tax" type="number" min="0" max="30" step="0.01" v-model="form.tax_percent" /></FormField>
                        <FormField :label="t('wo.terms')" for="w_terms" :error="form.errors.terms" class="md:col-span-3"><Input id="w_terms" v-model="form.terms" maxlength="3000" /></FormField>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent class="flex flex-col gap-3 pt-6">
                        <h2 class="font-medium">{{ t('wo.items') }}</h2>
                        <p v-if="lump" class="text-sm text-muted-foreground">{{ t('wo.lump_hint') }}</p>
                        <div v-for="(i, n) in form.items" :key="n" class="grid items-start gap-2 md:grid-cols-12">
                            <FormField v-if="boqItems.length" :label="t('wo.boq')" :for="`i_boq_${n}`" class="md:col-span-2">
                                <FormSelect :id="`i_boq_${n}`" v-model="i.boq_item_id" placeholder="-" @update:model-value="pick(i)"><option v-for="b in boqItems" :key="b.id" :value="String(b.id)">{{ b.code ? b.code + ' ' : '' }}{{ b.description }}</option></FormSelect>
                            </FormField>
                            <FormField :label="t('wo.description')" :for="`i_d_${n}`" :error="err(`items.${n}.description`)" :class="boqItems.length ? 'md:col-span-4' : 'md:col-span-6'"><Input :id="`i_d_${n}`" v-model="i.description" maxlength="250" /></FormField>
                            <FormField v-if="!lump" :label="t('wo.unit')" :for="`i_u_${n}`" class="md:col-span-1"><Input :id="`i_u_${n}`" v-model="i.unit" maxlength="20" /></FormField>
                            <FormField v-if="!lump" :label="t('wo.qty')" :for="`i_q_${n}`" :error="err(`items.${n}.qty`)" class="md:col-span-2"><Input :id="`i_q_${n}`" type="number" min="0" step="0.001" v-model="i.qty" /></FormField>
                            <FormField :label="lump ? t('wo.amount') : t('wo.rate')" :for="`i_r_${n}`" :error="err(`items.${n}.rate`)" class="md:col-span-2"><Input :id="`i_r_${n}`" type="number" min="0" step="0.0001" v-model="i.rate" /></FormField>
                            <div class="flex items-end md:col-span-1 md:pt-6"><Button type="button" variant="outline" size="sm" :disabled="form.items.length === 1" @click="form.items.splice(n, 1)">×</Button></div>
                        </div>
                        <InputError :message="form.errors.items" />
                        <div class="flex items-center justify-between">
                            <Button type="button" variant="outline" size="sm" @click="form.items.push(blank())">{{ t('wo.add_item') }}</Button>
                            <div class="text-sm">{{ t('wo.total') }}: <span class="font-medium">{{ money(total) }}</span></div>
                        </div>
                    </CardContent>
                </Card>

                <div class="flex gap-2">
                    <Button type="submit" variant="outline" :disabled="form.processing">{{ t('wo.save_draft') }}</Button>
                    <Button type="button" :disabled="form.processing" @click="submit(true)">{{ t('wo.save_send') }}</Button>
                    <Button as-child variant="outline"><Link :href="w ? route('construction.projects.workorders.show', [project.id, w.id]) : route('construction.workorders.index', { project: project.id })">{{ t('common.cancel') }}</Link></Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>