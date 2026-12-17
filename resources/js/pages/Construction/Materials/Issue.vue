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
    stock: { item_id: number; code: string | null; name: string; unit: string; qty: number }[];
    phases: { id: number; name: string; name_bn: string | null }[];
    workOrders: { id: number; wo_no: string; title: string; vendor: string | null }[];
    boqItems: { id: number; code: string | null; description: string }[];
    today: string;
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('mat.title'), href: '/construction/materials' },
    { title: props.project.name, href: route('construction.projects.materials', props.project.id) },
    { title: t('mat.issue_title'), href: '#' },
]);

type Line = { item_id: string; qty: string | number; boq_item_id: string };
const blank = (): Line => ({ item_id: '', qty: '', boq_item_id: '' });
const form = useForm({ date: props.today, phase_id: '', work_order_id: '', floor: '', issued_to: '', note: '', lines: [blank()] as Line[] });
const qty = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 3 });
const have = (id: string) => props.stock.find((s) => String(s.item_id) === id);
const phaseName = (p: { name: string; name_bn: string | null }) => (locale.value === 'bn' && p.name_bn ? p.name_bn : p.name);
const submit = () => {
    form.transform((d) => ({ ...d, lines: d.lines.map((l) => ({ ...l, boq_item_id: l.boq_item_id || null })) }));
    form.post(route('construction.projects.materials.issue.store', props.project.id));
};
</script>

<template>
    <Head :title="t('mat.issue_title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('mat.issue_title') }}<span class="ml-2 text-base font-normal text-muted-foreground">{{ project.name }}</span></h1>

            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <Card>
                    <CardContent class="grid gap-4 pt-6 md:grid-cols-4">
                        <FormField :label="t('mat.date')" for="i_date" :error="form.errors.date"><Input id="i_date" type="date" :max="today" v-model="form.date" /></FormField>
                        <FormField :label="t('mat.phase')" for="i_phase" :error="form.errors.phase_id">
                            <FormSelect id="i_phase" v-model="form.phase_id" :placeholder="t('mat.no_phase')"><option v-for="p in phases" :key="p.id" :value="String(p.id)">{{ phaseName(p) }}</option></FormSelect>
                        </FormField>
                        <FormField v-if="workOrders.length" :label="t('mat.work_order')" for="i_wo" :error="form.errors.work_order_id">
                            <FormSelect id="i_wo" v-model="form.work_order_id" placeholder="-"><option v-for="w in workOrders" :key="w.id" :value="String(w.id)">{{ w.wo_no }} - {{ w.vendor }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('mat.floor')" for="i_floor" :error="form.errors.floor"><Input id="i_floor" v-model="form.floor" maxlength="40" /></FormField>
                        <FormField :label="t('mat.issued_to')" for="i_to" :error="form.errors.issued_to"><Input id="i_to" v-model="form.issued_to" maxlength="120" :placeholder="t('mat.issued_to_hint')" /></FormField>
                        <FormField :label="t('mat.note')" for="i_note" :error="form.errors.note" class="md:col-span-4"><Input id="i_note" v-model="form.note" maxlength="250" /></FormField>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent class="flex flex-col gap-3 pt-6">
                        <div v-for="(l, i) in form.lines" :key="i" class="grid items-start gap-2 md:grid-cols-12">
                            <FormField :label="t('mat.item')" :for="`l_item_${i}`" :error="(form.errors as Record<string, string>)[`lines.${i}.item_id`]" class="md:col-span-5">
                                <FormSelect :id="`l_item_${i}`" v-model="l.item_id" :placeholder="t('common.select')"><option v-for="s in stock" :key="s.item_id" :value="String(s.item_id)">{{ s.name }} - {{ qty(s.qty) }} {{ s.unit }}</option></FormSelect>
                            </FormField>
                            <FormField :label="`${t('mat.qty')} ${have(l.item_id)?.unit ?? ''}`" :for="`l_qty_${i}`" :error="(form.errors as Record<string, string>)[`lines.${i}.qty`]" class="md:col-span-2">
                                <Input :id="`l_qty_${i}`" type="number" min="0" :max="have(l.item_id)?.qty" step="0.001" v-model="l.qty" />
                            </FormField>
                            <FormField :label="t('mat.boq')" :for="`l_boq_${i}`" class="md:col-span-4">
                                <FormSelect :id="`l_boq_${i}`" v-model="l.boq_item_id" placeholder="-"><option v-for="b in boqItems" :key="b.id" :value="String(b.id)">{{ b.code ? b.code + ' ' : '' }}{{ b.description }}</option></FormSelect>
                            </FormField>
                            <div class="flex items-end md:col-span-1 md:pt-6"><Button type="button" variant="outline" size="sm" :disabled="form.lines.length === 1" @click="form.lines.splice(i, 1)">×</Button></div>
                        </div>
                        <InputError :message="form.errors.lines" />
                        <p v-if="stock.length === 0" class="text-sm text-muted-foreground">{{ t('mat.no_stock') }}</p>
                        <div><Button type="button" variant="outline" size="sm" @click="form.lines.push(blank())">{{ t('mat.add_line') }}</Button></div>
                    </CardContent>
                </Card>

                <div class="flex gap-2">
                    <Button type="submit" :disabled="form.processing || stock.length === 0">{{ t('mat.new_issue') }}</Button>
                    <Button as-child variant="outline"><Link :href="route('construction.projects.materials', project.id)">{{ t('common.cancel') }}</Link></Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>