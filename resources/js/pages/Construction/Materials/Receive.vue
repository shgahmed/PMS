<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    project: { id: number; code: string; name: string };
    po: { id: number; po_no: string; vendor: string | null; total: string; expected_on: string | null };
    lines: { line_id: number; item: string; code: string | null; unit: string; qty: number; received: number; remaining: number; unit_cost: number }[];
    today: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('mat.title'), href: '/construction/materials' },
    { title: props.project.name, href: route('construction.projects.materials', props.project.id) },
    { title: t('mat.receive'), href: '#' },
]);
const qty = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 3 });
const money = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 2 });

const form = useForm({
    date: props.today,
    challan_no: '',
    truck_no: '',
    quality: 'ok',
    note: '',
    create_bill: true,
    due_date: '',
    photo: null as File | null,
    lines: props.lines.map((l) => ({ line_id: l.line_id, qty: '' as string | number })),
});
const value = computed(() => form.lines.reduce((s, l, i) => s + (Number(l.qty) || 0) * props.lines[i].unit_cost, 0));
const fillAll = () => props.lines.forEach((l, i) => (form.lines[i].qty = l.remaining));
const submit = () => form.post(route('construction.projects.materials.receive.store', [props.project.id, props.po.id]), { forceFormData: true });
</script>

<template>
    <Head :title="`${t('mat.grn')} - ${po.po_no}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('mat.grn') }}</h1>
                <p class="text-sm text-muted-foreground">{{ po.po_no }} · {{ po.vendor }} · {{ project.name }}</p>
            </div>

            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <Card>
                    <CardContent class="grid gap-4 pt-6 md:grid-cols-4">
                        <FormField :label="t('mat.date')" for="g_date" :error="form.errors.date"><Input id="g_date" type="date" :max="today" v-model="form.date" /></FormField>
                        <FormField :label="t('mat.challan_no')" for="g_ch" :error="form.errors.challan_no"><Input id="g_ch" v-model="form.challan_no" maxlength="60" /></FormField>
                        <FormField :label="t('mat.truck_no')" for="g_tr" :error="form.errors.truck_no"><Input id="g_tr" v-model="form.truck_no" maxlength="40" /></FormField>
                        <FormField :label="t('mat.quality')" for="g_q" :error="form.errors.quality">
                            <FormSelect id="g_q" v-model="form.quality"><option value="ok">{{ t('mat.quality_ok') }}</option><option value="issue">{{ t('mat.quality_issue') }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('mat.note')" for="g_note" :error="form.errors.note" class="md:col-span-2"><Input id="g_note" v-model="form.note" maxlength="500" /></FormField>
                        <FormField :label="t('mat.photo')" for="g_photo" :error="form.errors.photo" class="md:col-span-2">
                            <Input id="g_photo" type="file" accept="image/*,.pdf" @input="form.photo = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                            <span class="text-xs text-muted-foreground">{{ t('mat.photo_hint') }}</span>
                        </FormField>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('mat.item') }}</th><th class="px-4 py-2 text-right">{{ t('mat.ordered_qty') }}</th><th class="px-4 py-2 text-right">{{ t('mat.received_so_far') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('mat.remaining') }}</th><th class="px-4 py-2 text-right">{{ t('mat.unit_cost') }}</th><th class="w-40 px-4 py-2">{{ t('mat.arrived') }}</th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="(l, i) in lines" :key="l.line_id" class="border-b last:border-0">
                                    <td class="px-4 py-2"><div class="font-medium">{{ l.item }}</div><div class="text-xs text-muted-foreground">{{ l.code }}</div></td>
                                    <td class="px-4 py-2 text-right">{{ qty(l.qty) }} {{ l.unit }}</td><td class="px-4 py-2 text-right">{{ qty(l.received) }}</td>
                                    <td class="px-4 py-2 text-right font-medium">{{ qty(l.remaining) }}</td><td class="px-4 py-2 text-right">{{ money(l.unit_cost) }}</td>
                                    <td class="px-4 py-2">
                                        <Input type="number" min="0" :max="l.remaining" step="0.001" v-model="form.lines[i].qty" :disabled="l.remaining <= 0" />
                                        <p v-if="(form.errors as Record<string, string>)[`lines.${i}.qty`]" class="text-xs text-red-600">{{ (form.errors as Record<string, string>)[`lines.${i}.qty`] }}</p>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
                <p v-if="form.errors.lines" class="text-sm text-red-600">{{ form.errors.lines }}</p>
                <p v-if="form.errors.status" class="text-sm text-red-600">{{ form.errors.status }}</p>

                <Card>
                    <CardContent class="flex flex-wrap items-end gap-4 pt-6">
                        <label class="flex items-center gap-2 text-sm"><Checkbox :model-value="form.create_bill" @update:model-value="form.create_bill = Boolean($event)" />{{ t('mat.create_bill') }}</label>
                        <FormField v-if="form.create_bill" :label="t('mat.due_date')" for="g_due" :error="form.errors.due_date"><Input id="g_due" type="date" :min="form.date" v-model="form.due_date" /></FormField>
                        <div class="ml-auto text-sm">{{ t('mat.value') }}: <span class="font-medium">{{ money(value) }}</span></div>
                    </CardContent>
                </Card>

                <div class="flex gap-2">
                    <Button type="submit" :disabled="form.processing">{{ t('mat.receive') }}</Button>
                    <Button type="button" variant="outline" @click="fillAll">{{ t('mat.remaining') }}</Button>
                    <Button as-child variant="outline"><Link :href="route('construction.projects.materials', { project: project.id, tab: 'orders' })">{{ t('common.cancel') }}</Link></Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>