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
    requisition: { id: number; req_no: string; phase_id: number | null; needed_by: string | null; purpose: string | null; decision_note: string | null; lines: { item_id: number; qty: number; boq_item_id: number | null; note: string | null }[] } | null;
    phases: { id: number; name: string; name_bn: string | null }[];
    items: { id: number; code: string | null; name: string; unit: string }[];
    boqItems: { id: number; code: string | null; description: string }[];
    today: string;
}>();

const { t, locale } = useI18n();
const r = props.requisition;
const title = computed(() => (r ? `${t('common.edit')} ${r.req_no}` : t('mat.new_req')));
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('mat.title'), href: '/construction/materials' },
    { title: props.project.name, href: route('construction.projects.materials', props.project.id) },
    { title: title.value, href: '#' },
]);

type Line = { item_id: string; qty: string | number; boq_item_id: string; note: string };
const blank = (): Line => ({ item_id: '', qty: '', boq_item_id: '', note: '' });
const form = useForm({
    phase_id: r?.phase_id ? String(r.phase_id) : '',
    needed_by: r?.needed_by ?? '',
    purpose: r?.purpose ?? '',
    send: false,
    lines: (r?.lines.length ? r.lines.map((l) => ({ item_id: String(l.item_id), qty: l.qty, boq_item_id: l.boq_item_id ? String(l.boq_item_id) : '', note: l.note ?? '' })) : [blank()]) as Line[],
});

const unit = (id: string) => props.items.find((i) => String(i.id) === id)?.unit ?? '';
const phaseName = (p: { name: string; name_bn: string | null }) => (locale.value === 'bn' && p.name_bn ? p.name_bn : p.name);
const submit = (send: boolean) => {
    form.transform((d) => ({ ...d, send, lines: d.lines.map((l) => ({ ...l, boq_item_id: l.boq_item_id || null })) }));
    if (r) form.put(route('construction.projects.materials.requisitions.update', [props.project.id, r.id]));
    else form.post(route('construction.projects.materials.requisitions.store', props.project.id));
};
</script>

<template>
    <Head :title="title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ title }}<span class="ml-2 text-base font-normal text-muted-foreground">{{ project.name }}</span></h1>
            <p v-if="r?.decision_note" class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">{{ t('mat.rejected_note') }}: {{ r.decision_note }}</p>

            <form class="flex flex-col gap-4" @submit.prevent="submit(false)">
                <Card>
                    <CardContent class="grid gap-4 pt-6 md:grid-cols-3">
                        <FormField :label="t('mat.phase')" for="r_phase" :error="form.errors.phase_id">
                            <FormSelect id="r_phase" v-model="form.phase_id" :placeholder="t('mat.no_phase')"><option v-for="p in phases" :key="p.id" :value="String(p.id)">{{ phaseName(p) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('mat.needed_by')" for="r_need" :error="form.errors.needed_by"><Input id="r_need" type="date" :min="today" v-model="form.needed_by" /></FormField>
                        <FormField :label="t('mat.purpose')" for="r_purpose" :error="form.errors.purpose"><Input id="r_purpose" v-model="form.purpose" maxlength="250" /></FormField>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent class="flex flex-col gap-3 pt-6">
                        <div v-for="(l, i) in form.lines" :key="i" class="grid items-start gap-2 md:grid-cols-12">
                            <FormField :label="t('mat.item')" :for="`l_item_${i}`" :error="(form.errors as Record<string, string>)[`lines.${i}.item_id`]" class="md:col-span-4">
                                <FormSelect :id="`l_item_${i}`" v-model="l.item_id" :placeholder="t('common.select')"><option v-for="it in items" :key="it.id" :value="String(it.id)">{{ it.name }}{{ it.code ? ` (${it.code})` : '' }}</option></FormSelect>
                            </FormField>
                            <FormField :label="`${t('mat.qty')} ${unit(l.item_id)}`" :for="`l_qty_${i}`" :error="(form.errors as Record<string, string>)[`lines.${i}.qty`]" class="md:col-span-2">
                                <Input :id="`l_qty_${i}`" type="number" min="0" step="0.001" v-model="l.qty" />
                            </FormField>
                            <FormField :label="t('mat.boq')" :for="`l_boq_${i}`" :error="(form.errors as Record<string, string>)[`lines.${i}.boq_item_id`]" class="md:col-span-3">
                                <FormSelect :id="`l_boq_${i}`" v-model="l.boq_item_id" :placeholder="'-'"><option v-for="b in boqItems" :key="b.id" :value="String(b.id)">{{ b.code ? b.code + ' ' : '' }}{{ b.description }}</option></FormSelect>
                            </FormField>
                            <FormField :label="t('mat.note')" :for="`l_note_${i}`" class="md:col-span-2"><Input :id="`l_note_${i}`" v-model="l.note" maxlength="250" /></FormField>
                            <div class="flex items-end md:col-span-1 md:pt-6"><Button type="button" variant="outline" size="sm" :disabled="form.lines.length === 1" @click="form.lines.splice(i, 1)">×</Button></div>
                        </div>
                        <InputError :message="form.errors.lines" />
                        <div><Button type="button" variant="outline" size="sm" @click="form.lines.push(blank())">{{ t('mat.add_line') }}</Button></div>
                    </CardContent>
                </Card>

                <div class="flex gap-2">
                    <Button type="submit" variant="outline" :disabled="form.processing">{{ t('mat.save_draft') }}</Button>
                    <Button type="button" :disabled="form.processing" @click="submit(true)">{{ t('mat.save_send') }}</Button>
                    <Button as-child variant="outline"><Link :href="route('construction.projects.materials', project.id)">{{ t('common.cancel') }}</Link></Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>