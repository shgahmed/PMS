<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can: canPermission } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

interface Schedule {
    id: number;
    title: string;
    every: number;
    unit: string;
    is_active: boolean;
    notes: string | null;
    assignee_id: number | null;
    assignee: string | null;
    last_done_on: string | null;
    next_due_on: string;
    est_cost: number;
    overdue: boolean;
}

const props = defineProps<{
    asset: Record<string, any>;
    schedules: Schedule[];
    logs: Record<string, any>[];
    can: { manage: boolean; log: boolean; cost: boolean };
    assignees: { id: number; name: string }[];
    costOptions: { categories: { id: number; name: string; name_bn: string | null }[]; methods: string[]; default_category: number } | null;
    units: string[];
    today: string;
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.assets'), href: '/rental/assets' },
    { title: props.asset.name, href: '#' },
]);

const money = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 2 });
const catName = (c: { name: string; name_bn: string | null }) => (locale.value === 'bn' && c.name_bn ? c.name_bn : c.name);

// ---- schedule form ----
const editingId = ref<number | null>(null);
const blankSchedule = () => ({ title: '', every: 3 as number | string, unit: 'month', next_due_on: props.today, assignee_id: '' as number | string, est_cost: '' as number | string, notes: '', is_active: true });
const sForm = useForm(blankSchedule());
const resetSchedule = () => {
    editingId.value = null;
    sForm.defaults(blankSchedule()).reset();
    sForm.clearErrors();
};
const editSchedule = (s: Schedule) => {
    editingId.value = s.id;
    sForm.defaults({ title: s.title, every: s.every, unit: s.unit, next_due_on: s.next_due_on, assignee_id: s.assignee_id ?? '', est_cost: s.est_cost || '', notes: s.notes ?? '', is_active: s.is_active }).reset();
    sForm.clearErrors();
};
const saveSchedule = () => {
    const opts = { preserveScroll: true, onSuccess: resetSchedule };
    editingId.value
        ? sForm.put(route('rental.assets.schedules.update', [props.asset.id, editingId.value]), opts)
        : sForm.post(route('rental.assets.schedules.store', props.asset.id), opts);
};
const removeSchedule = (s: Schedule) => confirm(t('common.confirm_delete')) && router.delete(route('rental.assets.schedules.destroy', [props.asset.id, s.id]), { preserveScroll: true });

// ---- record a job ----
const jobRef = ref<HTMLElement | null>(null);
const jForm = useForm({
    schedule_id: '' as number | string,
    done_on: props.today,
    type: 'preventive',
    note: '',
    cost: '' as number | string,
    category_id: (props.costOptions?.default_category ?? '') as number | string,
    payment_method: 'cash',
    photo: null as File | null,
});
const startJob = (s: Schedule) => {
    jForm.schedule_id = s.id;
    jForm.type = 'preventive';
    if (s.est_cost) jForm.cost = s.est_cost;
    jobRef.value?.scrollIntoView({ behavior: 'smooth' });
};
const onSchedule = () => {
    if (jForm.schedule_id) jForm.type = 'preventive';
};
const saveJob = () =>
    jForm
        .transform((d) => ({ ...d, schedule_id: d.schedule_id || null, cost: d.cost === '' ? null : d.cost, category_id: d.cost === '' ? null : d.category_id, payment_method: d.cost === '' ? null : d.payment_method }))
        .post(route('rental.assets.perform', props.asset.id), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => jForm.reset('schedule_id', 'note', 'cost', 'photo'),
        });

const statusClass = (s: string) => (s === 'active' ? 'bg-green-100 text-green-800' : s === 'under_repair' ? 'bg-amber-100 text-amber-800' : 'bg-muted text-muted-foreground');
</script>

<template>
    <Head :title="asset.name" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ asset.name }} <span class="ml-1 rounded-full px-2 py-0.5 align-middle text-xs" :class="statusClass(asset.status)">{{ t(`enums.asset_status.${asset.status}`) }}</span></h1>
                    <p class="text-sm text-muted-foreground">{{ [asset.building, asset.category_label || asset.category, asset.specification].filter(Boolean).join(' · ') }}</p>
                </div>
                <div class="flex gap-2">
                    <Button as-child variant="outline"><Link :href="route('rental.assets.index')">{{ t('common.back') }}</Link></Button>
                    <Button v-if="canPermission('rental.assets.edit')" as-child><Link :href="route('rental.assets.edit', asset.id)">{{ t('common.edit') }}</Link></Button>
                </div>
            </div>

            <Card>
                <CardContent class="grid gap-3 pt-6 text-sm md:grid-cols-4">
                    <div v-if="asset.code"><div class="text-xs text-muted-foreground">{{ t('assets.code') }}</div>{{ asset.code }}</div>
                    <div v-if="asset.brand || asset.model"><div class="text-xs text-muted-foreground">{{ t('assets.brand') }} / {{ t('assets.model') }}</div>{{ [asset.brand, asset.model].filter(Boolean).join(' ') }}</div>
                    <div v-if="asset.serial_no"><div class="text-xs text-muted-foreground">{{ t('assets.serial_no') }}</div>{{ asset.serial_no }}</div>
                    <div v-if="asset.specification"><div class="text-xs text-muted-foreground">{{ t('assets.specification') }}</div>{{ asset.specification }}</div>
                    <div v-if="asset.installed_on"><div class="text-xs text-muted-foreground">{{ t('assets.purchase_date') }}</div>{{ asset.installed_on }}</div>
                    <div v-if="asset.purchase_price"><div class="text-xs text-muted-foreground">{{ t('assets.purchase_price') }}</div>{{ asset.purchase_price }}</div>
                    <div v-if="asset.purchase_order_no"><div class="text-xs text-muted-foreground">{{ t('assets.purchase_requisition') }}</div>{{ asset.purchase_order_no }}</div>
                    <div v-if="asset.staff_code"><div class="text-xs text-muted-foreground">{{ t('assets.staff_id') }}</div>{{ asset.staff_code }}<span v-if="asset.staff_name"> · {{ asset.staff_name }}</span></div>
                    <div v-if="asset.warranty_until">
                        <div class="text-xs text-muted-foreground">{{ t('assets.warranty_until') }}</div>{{ asset.warranty_until }}
                        <span class="text-xs" :class="asset.in_warranty ? 'text-green-700' : 'text-muted-foreground'"> · {{ asset.in_warranty ? t('assets.in_warranty') : t('assets.warranty_over') }}</span>
                    </div>
                    <div v-if="asset.vendor"><div class="text-xs text-muted-foreground">{{ t('assets.vendor') }}</div>{{ asset.vendor }}</div>
                    <div v-if="asset.notes" class="md:col-span-4"><div class="text-xs text-muted-foreground">{{ t('common.notes') }}</div>{{ asset.notes }}</div>
                </CardContent>
            </Card>

            <!-- Schedules -->
            <Card>
                <CardHeader><CardTitle>{{ t('assets.schedules') }}</CardTitle></CardHeader>
                <CardContent class="flex flex-col gap-4">
                    <table v-if="schedules.length" class="w-full text-sm">
                        <thead class="border-b text-left text-muted-foreground">
                            <tr>
                                <th class="py-2 pr-4">{{ t('assets.job') }}</th>
                                <th class="py-2 pr-4">{{ t('assets.last_done') }}</th>
                                <th class="py-2 pr-4">{{ t('assets.next_due_on') }}</th>
                                <th class="py-2 pr-4">{{ t('assets.assignee') }}</th>
                                <th class="py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="s in schedules" :key="s.id" class="border-b last:border-0" :class="{ 'opacity-60': !s.is_active }">
                                <td class="py-2 pr-4">
                                    <div class="font-medium">{{ s.title }} <span v-if="!s.is_active" class="text-xs text-muted-foreground">({{ t('assets.off') }})</span></div>
                                    <div class="text-xs text-muted-foreground">{{ t('assets.every_unit', { n: s.every, unit: t(`enums.maintenance_unit.${s.unit}`) }) }}<template v-if="s.est_cost"> · ~{{ money(s.est_cost) }}</template></div>
                                </td>
                                <td class="py-2 pr-4">{{ s.last_done_on ?? '—' }}</td>
                                <td class="py-2 pr-4" :class="s.is_active && s.overdue ? 'font-medium text-red-600' : ''">{{ s.next_due_on }}</td>
                                <td class="py-2 pr-4">{{ s.assignee ?? t('assets.unassigned') }}</td>
                                <td class="whitespace-nowrap py-2 text-right">
                                    <Button v-if="canPermission('rental.assets.mark_done') && s.is_active" size="sm" variant="outline" @click="startJob(s)">{{ t('assets.mark_done') }}</Button>
                                    <Button v-if="canPermission('rental.assets.edit_schedule')" size="sm" variant="ghost" @click="editSchedule(s)">{{ t('common.edit') }}</Button>
                                    <Button v-if="canPermission('rental.assets.delete_schedule')" size="sm" variant="ghost" @click="removeSchedule(s)">{{ t('common.delete') }}</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-else class="text-sm text-muted-foreground">{{ t('assets.no_schedules') }}</p>

                    <form v-if="editingId ? canPermission('rental.assets.edit_schedule') : canPermission('rental.assets.add_schedule')" class="grid gap-3 border-t pt-4 md:grid-cols-4" @submit.prevent="saveSchedule">
                        <div class="text-sm font-medium md:col-span-4">{{ editingId ? t('assets.edit_schedule') : t('assets.add_schedule') }}</div>
                        <FormField :label="t('assets.schedule_title')" for="s_title" :error="sForm.errors.title" class="md:col-span-2"><Input id="s_title" v-model="sForm.title" required /></FormField>
                        <FormField :label="t('assets.every')" for="s_every" :error="sForm.errors.every"><Input id="s_every" type="number" min="1" max="999" v-model="sForm.every" required /></FormField>
                        <FormField :label="t('assets.unit')" for="s_unit" :error="sForm.errors.unit">
                            <FormSelect id="s_unit" v-model="sForm.unit"><option v-for="u in units" :key="u" :value="u">{{ t(`enums.maintenance_unit.${u}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('assets.next_due_on')" for="s_next" :error="sForm.errors.next_due_on"><Input id="s_next" type="date" v-model="sForm.next_due_on" required /></FormField>
                        <FormField :label="t('assets.assignee')" for="s_who" :error="sForm.errors.assignee_id">
                            <FormSelect id="s_who" v-model="sForm.assignee_id" :placeholder="t('assets.unassigned')"><option v-for="u in assignees" :key="u.id" :value="u.id">{{ u.name }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('assets.est_cost')" for="s_cost" :error="sForm.errors.est_cost"><Input id="s_cost" type="number" min="0" step="0.01" v-model="sForm.est_cost" /></FormField>
                        <label v-if="editingId" class="flex items-end gap-2 pb-2 text-sm"><input type="checkbox" v-model="sForm.is_active" /> {{ t('common.active') }}</label>
                        <div class="flex gap-2 md:col-span-4">
                            <Button type="submit" :disabled="sForm.processing">{{ t('common.save') }}</Button>
                            <Button v-if="editingId" type="button" variant="ghost" @click="resetSchedule">{{ t('common.cancel') }}</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <!-- Record a job -->
            <Card v-if="canPermission('rental.assets.mark_done')">
                <CardHeader><CardTitle><span ref="jobRef">{{ t('assets.log_job') }}</span></CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-4" @submit.prevent="saveJob">
                        <FormField :label="t('assets.job_for')" for="j_sched" :error="jForm.errors.schedule_id" class="md:col-span-2">
                            <FormSelect id="j_sched" v-model="jForm.schedule_id" :placeholder="t('assets.ad_hoc')" @update:model-value="onSchedule">
                                <option v-for="s in schedules.filter((x) => x.is_active)" :key="s.id" :value="s.id">{{ s.title }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('assets.done_on')" for="j_date" :error="jForm.errors.done_on"><Input id="j_date" type="date" :max="today" v-model="jForm.done_on" required /></FormField>
                        <FormField :label="t('assets.job_type')" for="j_type" :error="jForm.errors.type">
                            <FormSelect id="j_type" v-model="jForm.type" :disabled="!!jForm.schedule_id">
                                <option value="preventive">{{ t('enums.maintenance_type.preventive') }}</option>
                                <option value="repair">{{ t('enums.maintenance_type.repair') }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('assets.note')" for="j_note" :error="jForm.errors.note" class="md:col-span-4"><Input id="j_note" v-model="jForm.note" /></FormField>
                        <template v-if="can.cost && costOptions">
                            <FormField :label="t('assets.cost')" for="j_cost" :error="jForm.errors.cost"><Input id="j_cost" type="number" min="0" step="0.01" v-model="jForm.cost" /></FormField>
                            <template v-if="jForm.cost !== ''">
                                <FormField :label="t('assets.expense_category')" for="j_cat" :error="jForm.errors.category_id">
                                    <FormSelect id="j_cat" v-model="jForm.category_id"><option v-for="c in costOptions.categories" :key="c.id" :value="c.id">{{ catName(c) }}</option></FormSelect>
                                </FormField>
                                <FormField :label="t('assets.payment_method')" for="j_pm" :error="jForm.errors.payment_method">
                                    <FormSelect id="j_pm" v-model="jForm.payment_method"><option v-for="m in costOptions.methods" :key="m" :value="m">{{ t(`enums.expense_method.${m}`) }}</option></FormSelect>
                                </FormField>
                            </template>
                        </template>
                        <FormField :label="t('assets.photo')" for="j_photo" :error="jForm.errors.photo">
                            <input id="j_photo" type="file" accept="image/*" class="block w-full text-sm" @input="jForm.photo = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                        </FormField>
                        <p v-if="can.cost && jForm.cost !== ''" class="text-xs text-muted-foreground md:col-span-4">{{ t('assets.cost_hint') }}</p>
                        <div class="md:col-span-4"><Button type="submit" :disabled="jForm.processing">{{ t('common.save') }}</Button></div>
                    </form>
                </CardContent>
            </Card>

            <!-- History -->
            <Card>
                <CardHeader><CardTitle>{{ t('assets.history') }}</CardTitle></CardHeader>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('assets.done_on') }}</th>
                                <th class="px-4 py-2">{{ t('assets.job_type') }}</th>
                                <th class="px-4 py-2">{{ t('assets.note') }}</th>
                                <th class="px-4 py-2">{{ t('common.name') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('assets.cost') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="l in logs" :key="l.id" class="border-b last:border-0">
                                <td class="px-4 py-2">{{ l.done_on }}</td>
                                <td class="px-4 py-2">{{ l.title ?? t(`enums.maintenance_type.${l.type}`) }}<div v-if="l.title" class="text-xs text-muted-foreground">{{ t(`enums.maintenance_type.${l.type}`) }}</div></td>
                                <td class="px-4 py-2">{{ l.note }}</td>
                                <td class="px-4 py-2">{{ l.by }}</td>
                                <td class="px-4 py-2 text-right">{{ l.cost ? money(l.cost) : '' }}</td>
                                <td class="px-4 py-2 text-right"><a v-if="l.has_photo" :href="route('rental.assets.logs.photo', l.id)" target="_blank" class="text-primary underline">{{ t('assets.see_photo') }}</a></td>
                            </tr>
                            <tr v-if="logs.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('assets.no_history') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
