<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

type Worker = {
    id: number; name: string; phone: string | null; skill: string; team: string | null; daily_rate: number;
    joined_on: string | null; left_on: string | null; is_active: boolean; notes: string | null;
    attendance: { status: string; overtime_hours: number; note: string | null } | null;
};

const props = defineProps<{
    project: { id: number; code: string; name: string; status: string; open: boolean };
    date: string;
    skills: string[];
    snapshot: { workers: number; present_today: number; owed: number; paid_month: number };
    workers: Worker[];
    payments: { id: number; pay_no: string; from: string; to: string; status: string; total: string; paid_on: string | null }[];
    canManage: boolean;
    today: string;
}>();

const { t } = useI18n();
const tab = ref<'attendance' | 'register' | 'payments'>('attendance');
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('lab.title'), href: '/construction/labour' },
    { title: props.project.name, href: '#' },
]);
const money = (v: number | string) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 });
const date = ref(props.date);
watch(date, (d) => router.get(route('construction.projects.labour', props.project.id), { date: d }, { preserveState: true, replace: true }));

const rows = reactive(
    Object.fromEntries(props.workers.filter((w) => w.is_active).map((w) => [w.id, {
        status: w.attendance?.status ?? '',
        overtime_hours: w.attendance?.overtime_hours ?? 0,
        note: w.attendance?.note ?? '',
    }])),
);
watch(() => props.workers, (list) => {
    list.filter((w) => w.is_active).forEach((w) => {
        rows[w.id] = { status: w.attendance?.status ?? '', overtime_hours: w.attendance?.overtime_hours ?? 0, note: w.attendance?.note ?? '' };
    });
}, { deep: true });

const mark = useForm({ date: props.date, rows: [] as { labour_id: number; status: string; overtime_hours: number | string; note: string }[] });
const saveAttendance = () => {
    mark.date = date.value;
    mark.rows = Object.entries(rows).map(([id, r]) => ({ labour_id: Number(id), status: r.status, overtime_hours: r.overtime_hours, note: r.note }));
    mark.post(route('construction.projects.labour.attendance', props.project.id), { preserveScroll: true });
};

const editing = ref<Worker | null>(null);
const adding = ref(false);
const worker = useForm({
    name: '', phone: '', skill: 'helper', team: '', daily_rate: 0 as number | string, joined_on: '', left_on: '', is_active: true, notes: '',
});
const openAdd = () => { adding.value = true; editing.value = null; worker.reset(); worker.skill = 'helper'; worker.is_active = true; };
const openEdit = (w: Worker) => {
    adding.value = true; editing.value = w;
    worker.name = w.name; worker.phone = w.phone ?? ''; worker.skill = w.skill; worker.team = w.team ?? '';
    worker.daily_rate = w.daily_rate; worker.joined_on = w.joined_on ?? ''; worker.left_on = w.left_on ?? '';
    worker.is_active = w.is_active; worker.notes = w.notes ?? '';
};
const saveWorker = () => {
    if (editing.value) worker.put(route('construction.projects.labour.workers.update', [props.project.id, editing.value.id]), { preserveScroll: true, onSuccess: () => (adding.value = false) });
    else worker.post(route('construction.projects.labour.workers.store', props.project.id), { preserveScroll: true, onSuccess: () => (adding.value = false) });
};

const payFrom = ref('');
const payTo = ref('');
const goPay = () => router.get(route('construction.projects.labour.pay', props.project.id), { period_from: payFrom.value, period_to: payTo.value });
</script>

<template>
    <Head :title="`${t('lab.title')} - ${project.name}`" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ project.name }}</h1>
                    <p class="text-sm text-muted-foreground">{{ project.code }} · {{ t(`cons.status.${project.status}`) }}</p>
                </div>
                <div class="flex flex-wrap gap-4 text-sm">
                    <div>{{ t('lab.workers') }}: <span class="font-medium">{{ snapshot.workers }}</span></div>
                    <div>{{ t('lab.present_today') }}: <span class="font-medium">{{ snapshot.present_today }}</span></div>
                    <div>{{ t('lab.owed') }}: <span class="font-medium">{{ money(snapshot.owed) }}</span></div>
                </div>
            </div>

            <div class="flex flex-wrap gap-1 border-b">
                <button v-for="k in (['attendance', 'register', 'payments'] as const)" :key="k" type="button" class="-mb-px border-b-2 px-3 py-2 text-sm" :class="tab === k ? 'border-primary font-medium' : 'border-transparent text-muted-foreground'" @click="tab = k">{{ t(`lab.${k === 'register' ? 'register' : k}`) }}</button>
            </div>

            <template v-if="tab === 'attendance'">
                <div class="flex flex-wrap items-end gap-2">
                    <FormField :label="t('lab.attendance')" for="d"><Input id="d" type="date" :max="today" v-model="date" /></FormField>
                    <Button v-if="can('construction.labour.attendance') && project.open" :disabled="mark.processing" @click="saveAttendance">{{ t('lab.mark') }}</Button>
                </div>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('lab.name') }}</th><th class="px-4 py-2">{{ t('lab.skill') }}</th><th class="px-4 py-2">{{ t('lab.team') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th><th class="w-24 px-4 py-2">{{ t('lab.ot') }}</th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="w in workers.filter((x) => x.is_active)" :key="w.id" class="border-b last:border-0">
                                    <td class="px-4 py-2 font-medium">{{ w.name }}</td>
                                    <td class="px-4 py-2">{{ t(`lab.skills.${w.skill}`) }}</td>
                                    <td class="px-4 py-2">{{ w.team }}</td>
                                    <td class="px-4 py-2">
                                        <FormSelect v-if="project.open && can('construction.labour.attendance')" v-model="rows[w.id].status" :placeholder="t('lab.clear')">
                                            <option v-for="s in ['present', 'half', 'absent', 'holiday']" :key="s" :value="s">{{ t(`lab.status.${s}`) }}</option>
                                        </FormSelect>
                                        <span v-else>{{ w.attendance ? t(`lab.status.${w.attendance.status}`) : '-' }}</span>
                                    </td>
                                    <td class="px-4 py-2"><Input v-if="project.open && can('construction.labour.attendance')" type="number" min="0" max="12" step="0.5" v-model="rows[w.id].overtime_hours" /><span v-else>{{ w.attendance?.overtime_hours || '' }}</span></td>
                                </tr>
                                <tr v-if="workers.filter((x) => x.is_active).length === 0"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('lab.empty') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <template v-if="tab === 'register'">
                <div class="flex justify-end"><Button v-if="can('construction.labour.add') && project.open" @click="openAdd">{{ t('lab.add_worker') }}</Button></div>
                <Card v-if="adding">
                    <CardContent class="grid gap-4 pt-6 md:grid-cols-3">
                        <FormField :label="t('lab.name')" for="n" :error="worker.errors.name"><Input id="n" v-model="worker.name" maxlength="120" /></FormField>
                        <FormField :label="t('lab.phone')" for="p" :error="worker.errors.phone"><Input id="p" v-model="worker.phone" /></FormField>
                        <FormField :label="t('lab.skill')" for="s" :error="worker.errors.skill">
                            <FormSelect id="s" v-model="worker.skill"><option v-for="sk in skills" :key="sk" :value="sk">{{ t(`lab.skills.${sk}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('lab.team')" for="t"><Input id="t" v-model="worker.team" /></FormField>
                        <FormField :label="t('lab.daily_rate')" for="r" :error="worker.errors.daily_rate"><Input id="r" type="number" min="0" step="1" v-model="worker.daily_rate" /></FormField>
                        <FormField :label="t('lab.joined_on')" for="j"><Input id="j" type="date" v-model="worker.joined_on" /></FormField>
                        <label v-if="editing" class="flex items-center gap-2 text-sm md:col-span-3"><Checkbox :model-value="worker.is_active" @update:model-value="worker.is_active = Boolean($event)" />{{ t('lab.active') }}</label>
                        <div class="flex gap-2 md:col-span-3">
                            <Button :disabled="worker.processing" @click="saveWorker">{{ t('common.save') }}</Button>
                            <Button variant="outline" @click="adding = false">{{ t('common.cancel') }}</Button>
                        </div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('lab.name') }}</th><th class="px-4 py-2">{{ t('lab.skill') }}</th><th class="px-4 py-2">{{ t('lab.team') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('lab.daily_rate') }}</th><th class="px-4 py-2">{{ t('lab.active') }}</th><th class="px-4 py-2"></th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="w in workers" :key="w.id" class="border-b last:border-0" :class="w.is_active ? '' : 'opacity-50'">
                                    <td class="px-4 py-2 font-medium">{{ w.name }}<div class="text-xs text-muted-foreground">{{ w.phone }}</div></td>
                                    <td class="px-4 py-2">{{ t(`lab.skills.${w.skill}`) }}</td><td class="px-4 py-2">{{ w.team }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(w.daily_rate) }}</td>
                                    <td class="px-4 py-2">{{ w.is_active ? t('common.active') : t('common.inactive') }}</td>
                                    <td class="px-4 py-2 text-right"><Button v-if="can('construction.labour.edit')" size="sm" variant="outline" @click="openEdit(w)">{{ t('common.edit') }}</Button></td>
                                </tr>
                                <tr v-if="workers.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('lab.empty') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <template v-if="tab === 'payments'">
                <Card v-if="can('construction.labour.payment_sheet') && project.open">
                    <CardContent class="flex flex-wrap items-end gap-2 pt-6">
                        <FormField :label="t('lab.from')" for="pf"><Input id="pf" type="date" v-model="payFrom" /></FormField>
                        <FormField :label="t('lab.to')" for="pt"><Input id="pt" type="date" v-model="payTo" /></FormField>
                        <Button v-if="can('construction.labour.payment_sheet')" :disabled="!payFrom || !payTo" @click="goPay">{{ t('lab.preview') }}</Button>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('lab.pay_no') }}</th><th class="px-4 py-2">{{ t('lab.period') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('lab.total') }}</th><th class="px-4 py-2">{{ t('common.status') }}</th><th class="px-4 py-2"></th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="p in payments" :key="p.id" class="border-b last:border-0">
                                    <td class="px-4 py-2 font-medium">{{ p.pay_no }}</td>
                                    <td class="px-4 py-2">{{ p.from }} → {{ p.to }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(p.total) }}</td>
                                    <td class="px-4 py-2">{{ t(`lab.pay_status.${p.status}`) }}</td>
                                    <td class="px-4 py-2 text-right"><Button as-child size="sm" variant="outline"><Link :href="route('construction.projects.labour.payments.show', [project.id, p.id])">{{ t('common.view') }}</Link></Button></td>
                                </tr>
                                <tr v-if="payments.length === 0"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('lab.empty_pay') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>
        </div>
    </AppLayout>
</template>
