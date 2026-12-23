<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    project: { id: number; code: string; name: string; status: string; open: boolean };
    tab: string;
    snapshot: { inspections_open: number; tests_due: number; ncr_open: number; snags_open: number; snag_percent: number; incidents_month: number };
    canManage: boolean;
    canApprove: boolean;
    today: string;
    types?: string[];
    inspections?: any[];
    testTypes?: string[];
    cubeAges?: number[];
    tests?: any[];
    severities?: string[];
    ncrs?: any[];
    incidentTypes?: string[];
    incidents?: any[];
    snagReport?: { total: number; closed: number; percent: number };
    vendors?: { id: number; name: string; type: string }[];
    snags?: any[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('qc.title'), href: '/construction/quality' },
    { title: props.project.name, href: '#' },
]);
const tabs = ['inspections', 'tests', 'ncr', 'safety', 'snags'] as const;
const goTab = (tab: string) => router.get(route('construction.projects.quality', props.project.id), { tab }, { preserveState: false });

const inspForm = useForm({ type: 'pre_pour', floor_label: '', date: props.today, remark: '' });
const saveInsp = () => inspForm.post(route('construction.projects.quality.inspections.store', props.project.id), {
    preserveScroll: true, onSuccess: () => inspForm.reset('floor_label', 'remark'),
});

const editInspId = ref<number | null>(null);
const editForm = useForm({ type: 'pre_pour', floor_label: '', date: props.today, remark: '' });
const openEdit = (insp: any) => {
    if (editInspId.value === insp.id) {
        editInspId.value = null;
        return;
    }
    editForm.type = insp.type;
    editForm.floor_label = insp.floor ?? '';
    editForm.date = insp.date;
    editForm.remark = insp.remark ?? '';
    editInspId.value = insp.id;
    activeInsp.value = null;
};
const saveEdit = (id: number) => editForm.put(route('construction.projects.quality.inspections.update', [props.project.id, id]), {
    preserveScroll: true, onSuccess: () => (editInspId.value = null),
});
const cancelInsp = (id: number) => confirm(t('qc.confirm_cancel_inspection'))
    && router.post(route('construction.projects.quality.inspections.cancel', [props.project.id, id]), {}, { preserveScroll: true });

const activeInsp = ref<number | null>(null);
const completeData = reactive<Record<number, { result: string; remark: string; checklist: { key: string; ok: boolean; note: string }[]; ncr_description: string; severity: string; photo: File | null }>>({});
const openComplete = (insp: any) => {
    if (!completeData[insp.id]) {
        completeData[insp.id] = {
            result: 'pass',
            remark: insp.remark ?? '',
            checklist: (insp.checklist ?? []).map((r: any) => ({ key: r.key, ok: !!r.ok, note: r.note ?? '' })),
            ncr_description: '',
            severity: 'major',
            photo: null,
        };
    }
    editInspId.value = null;
    activeInsp.value = activeInsp.value === insp.id ? null : insp.id;
};
const completeBusy = ref(false);
const completeInsp = (insp: any) => {
    const d = completeData[insp.id];
    if (!d) return;
    completeBusy.value = true;
    router.post(route('construction.projects.quality.inspections.complete', [props.project.id, insp.id]), { ...d }, {
        forceFormData: true, preserveScroll: true,
        onFinish: () => (completeBusy.value = false),
        onSuccess: () => (activeInsp.value = null),
    });
};
const approveInsp = (id: number) => router.post(route('construction.projects.quality.inspections.approve', [props.project.id, id]), {}, { preserveScroll: true });

const testForm = useForm({
    test_type: 'cube', sample_ref: '', floor_label: '', cast_date: props.today,
    schedule_ages: [7, 28] as number[], due_date: '', standard_value: '' as string | number, lab_name: '',
});
watch(() => testForm.test_type, (v) => { if (v !== 'cube') testForm.schedule_ages = []; else if (!testForm.schedule_ages.length) testForm.schedule_ages = [7, 28]; });
const saveTest = () => testForm.post(route('construction.projects.quality.tests.store', props.project.id), { preserveScroll: true });

const resultData = reactive<Record<number, { result_value: string; standard_value: string; test_date: string; lab_name: string; report: File | null }>>({});
const ensureResult = (row: any) => {
    if (!resultData[row.id]) {
        resultData[row.id] = {
            result_value: '', standard_value: row.standard_value != null ? String(row.standard_value) : '',
            test_date: props.today, lab_name: row.lab_name ?? '', report: null,
        };
    }
    return resultData[row.id];
};
const resultBusy = ref<number | null>(null);
const saveResult = (row: any) => {
    const d = ensureResult(row);
    resultBusy.value = row.id;
    router.post(route('construction.projects.quality.tests.result', [props.project.id, row.id]), { ...d }, {
        forceFormData: true, preserveScroll: true, onFinish: () => (resultBusy.value = null),
    });
};

const ncrForm = useForm({ description: '', severity: 'minor', assigned_to: '' as string | number, due_date: '' });
const saveNcr = () => ncrForm.post(route('construction.projects.quality.ncr.store', props.project.id), { preserveScroll: true, onSuccess: () => ncrForm.reset() });
const patchNcr = (n: any, status: string) => router.put(route('construction.projects.quality.ncr.update', [props.project.id, n.id]), { status }, { preserveScroll: true });

const incidentForm = useForm({ date: props.today, type: 'near_miss', injured_person: '', description: '', action_taken: '', cost: 0 });
const saveIncident = () => incidentForm.post(route('construction.projects.quality.incidents.store', props.project.id), {
    preserveScroll: true, onSuccess: () => incidentForm.reset('description', 'injured_person', 'action_taken'),
});

const snagForm = useForm({ unit_label: '', area: '', description: '', assigned_vendor_id: '' as string | number, due_date: '', photo_before: null as File | null });
const saveSnag = () => snagForm.post(route('construction.projects.quality.snags.store', props.project.id), {
    forceFormData: true, preserveScroll: true, onSuccess: () => snagForm.reset(),
});
const fixSnag = (s: any, file: File | null, status: string) => {
    router.post(route('construction.projects.quality.snags.update', [props.project.id, s.id]), { status, photo_after: file }, {
        forceFormData: true, preserveScroll: true,
    });
};
</script>

<template>
    <Head :title="`${t('qc.title')} - ${project.name}`" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ project.name }}</h1>
                    <p class="text-sm text-muted-foreground">{{ project.code }} · {{ t('qc.title') }}</p>
                </div>
                <div class="flex flex-wrap gap-3 text-sm">
                    <div>{{ t('qc.open_ncr') }}: <span class="font-medium" :class="snapshot.ncr_open ? 'text-red-600' : ''">{{ snapshot.ncr_open }}</span></div>
                    <div>{{ t('qc.snag_percent') }}: <span class="font-medium">{{ snapshot.snag_percent }}%</span></div>
                </div>
            </div>

            <div class="flex flex-wrap gap-1 border-b">
                <button v-for="tb in tabs" :key="tb" type="button" class="px-3 py-2 text-sm" :class="tab === tb ? 'border-b-2 border-primary font-medium' : 'text-muted-foreground'" @click="goTab(tb)">{{ t(`qc.tabs.${tb}`) }}</button>
            </div>

            <template v-if="tab === 'inspections'">
                <Card v-if="project.open && can('construction.quality.add_inspection')">
                    <CardContent class="grid gap-3 pt-6 sm:grid-cols-4">
                        <FormField :label="t('qc.type')" for="it"><FormSelect id="it" v-model="inspForm.type"><option v-for="x in types" :key="x" :value="x">{{ t(`qc.insp_types.${x}`) }}</option></FormSelect></FormField>
                        <FormField :label="t('qc.floor')" for="if"><Input id="if" v-model="inspForm.floor_label" /></FormField>
                        <FormField :label="t('qc.date')" for="id"><Input id="id" type="date" :max="today" v-model="inspForm.date" /></FormField>
                        <div class="flex items-end"><Button v-if="can('construction.quality.add_inspection')" :disabled="inspForm.processing" @click="saveInsp">{{ t('qc.new_inspection') }}</Button></div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="space-y-4 p-4">
                        <div v-for="insp in inspections" :key="insp.id" class="rounded-md border p-3">
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div>
                                    <div class="font-medium">{{ t(`qc.insp_types.${insp.type}`) }} <span v-if="insp.floor" class="text-muted-foreground">· {{ insp.floor }}</span></div>
                                    <div class="text-xs text-muted-foreground">{{ insp.date }} · {{ insp.inspector }} · {{ t(`qc.results.${insp.result}`) }}</div>
                                </div>
                                <div class="flex flex-wrap gap-1">
                                    <Button v-if="project.open && insp.needs_approval && can('construction.quality.approve_inspection')" size="sm" @click="approveInsp(insp.id)">{{ t('qc.sign_off') }}</Button>
                                    <Button v-if="project.open && ['pending','rework'].includes(insp.result) && can('construction.quality.record_inspection')" size="sm" variant="outline" @click="openComplete(insp)">{{ t('qc.record') }}</Button>
                                    <Button v-if="project.open && ['pending','rework'].includes(insp.result) && can('construction.quality.edit_inspection')" size="sm" variant="outline" @click="openEdit(insp)">{{ t('common.edit') }}</Button>
                                    <Button v-if="project.open && ['pending','rework'].includes(insp.result) && can('construction.quality.cancel_inspection')" size="sm" variant="ghost" @click="cancelInsp(insp.id)">{{ t('qc.cancel_inspection') }}</Button>
                                </div>
                            </div>
                            <div v-if="editInspId === insp.id" class="mt-3 grid gap-2 border-t pt-3 sm:grid-cols-4">
                                <FormField :label="t('qc.type')"><FormSelect v-model="editForm.type"><option v-for="x in types" :key="x" :value="x">{{ t(`qc.insp_types.${x}`) }}</option></FormSelect></FormField>
                                <FormField :label="t('qc.floor')"><Input v-model="editForm.floor_label" /></FormField>
                                <FormField :label="t('qc.date')"><Input type="date" :max="today" v-model="editForm.date" /></FormField>
                                <div class="flex items-end gap-2">
                                    <Button size="sm" :disabled="editForm.processing" @click="saveEdit(insp.id)">{{ t('common.save') }}</Button>
                                    <Button size="sm" variant="outline" @click="editInspId = null">{{ t('common.cancel') }}</Button>
                                </div>
                            </div>
                            <div v-if="activeInsp === insp.id && completeData[insp.id]" class="mt-3 grid gap-2 border-t pt-3 sm:grid-cols-2">
                                <FormField :label="t('qc.result')">
                                    <FormSelect v-model="completeData[insp.id].result">
                                        <option value="pass">{{ t('qc.results.pass') }}</option>
                                        <option value="fail">{{ t('qc.results.fail') }}</option>
                                        <option value="rework">{{ t('qc.results.rework') }}</option>
                                    </FormSelect>
                                </FormField>
                                <FormField :label="t('qc.photo')"><Input type="file" accept="image/*" @change="(e: any) => completeData[insp.id].photo = e.target.files?.[0] ?? null" /></FormField>
                                <div v-if="insp.type === 'pre_pour'" class="space-y-1 sm:col-span-2">
                                    <label v-for="c in completeData[insp.id].checklist" :key="c.key" class="flex items-center gap-2 text-sm">
                                        <input v-model="c.ok" type="checkbox" />
                                        <span>{{ t(`qc.pre_pour.${c.key}`) }}</span>
                                    </label>
                                </div>
                                <FormField v-if="completeData[insp.id].result === 'fail'" :label="t('qc.ncr_note')" class="sm:col-span-2"><textarea v-model="completeData[insp.id].ncr_description" rows="2" class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm" /></FormField>
                                <div class="sm:col-span-2"><Button size="sm" :disabled="completeBusy" @click="completeInsp(insp)">{{ t('common.save') }}</Button></div>
                            </div>
                        </div>
                        <p v-if="!inspections?.length" class="py-6 text-center text-muted-foreground">{{ t('common.no_data') }}</p>
                    </CardContent>
                </Card>
            </template>

            <template v-else-if="tab === 'tests'">
                <Card v-if="project.open && can('construction.quality.add_test')">
                    <CardContent class="grid gap-3 pt-6 sm:grid-cols-3">
                        <FormField :label="t('qc.test_type')" for="tt"><FormSelect id="tt" v-model="testForm.test_type"><option v-for="x in testTypes" :key="x" :value="x">{{ t(`qc.test_types.${x}`) }}</option></FormSelect></FormField>
                        <FormField :label="t('qc.sample')" for="ts"><Input id="ts" v-model="testForm.sample_ref" /></FormField>
                        <FormField :label="t('qc.floor')" for="tf"><Input id="tf" v-model="testForm.floor_label" /></FormField>
                        <FormField v-if="testForm.test_type === 'cube'" :label="t('qc.cast_date')" for="tc"><Input id="tc" type="date" :max="today" v-model="testForm.cast_date" /></FormField>
                        <FormField v-if="testForm.test_type === 'cube'" :label="t('qc.cube_ages')">
                            <div class="flex gap-3 pt-2 text-sm">
                                <label v-for="a in cubeAges" :key="a" class="flex items-center gap-1"><input v-model="testForm.schedule_ages" type="checkbox" :value="a" /> {{ a }}d</label>
                            </div>
                        </FormField>
                        <FormField :label="t('qc.standard')" for="tst"><Input id="tst" type="number" step="0.001" v-model="testForm.standard_value" /></FormField>
                        <div class="flex items-end"><Button v-if="can('construction.quality.add_test')" :disabled="testForm.processing" @click="saveTest">{{ t('qc.schedule_test') }}</Button></div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('qc.test_type') }}</th><th class="px-4 py-2">{{ t('qc.sample') }}</th>
                                <th class="px-4 py-2">{{ t('qc.due') }}</th><th class="px-4 py-2">{{ t('qc.result') }}</th><th class="px-4 py-2"></th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="row in tests" :key="row.id" class="border-b align-top last:border-0">
                                    <td class="px-4 py-2">{{ t(`qc.test_types.${row.type}`) }}<div v-if="row.age_days" class="text-xs text-muted-foreground">{{ row.age_days }}d</div></td>
                                    <td class="px-4 py-2">{{ row.sample || '—' }}</td>
                                    <td class="px-4 py-2" :class="row.overdue ? 'text-red-600' : ''">{{ row.due_date || '—' }}</td>
                                    <td class="px-4 py-2">
                                        <span v-if="row.pass_flag === true" class="text-green-700">{{ t('qc.results.pass') }}</span>
                                        <span v-else-if="row.pass_flag === false" class="text-red-600">{{ t('qc.results.fail') }}</span>
                                        <span v-else class="text-amber-600">{{ t('qc.pending') }}</span>
                                        <div v-if="row.result_value != null" class="text-xs text-muted-foreground">{{ row.result_value }} / {{ row.standard_value }}</div>
                                    </td>
                                    <td class="px-4 py-2">
                                        <div v-if="project.open && row.pass_flag === null && can('construction.quality.test_result')" class="flex max-w-xs flex-col gap-1">
                                            <Input type="number" step="0.001" :placeholder="t('qc.result_value')" :model-value="ensureResult(row).result_value" @update:model-value="(v) => ensureResult(row).result_value = String(v)" />
                                            <Input type="number" step="0.001" :placeholder="t('qc.standard')" :model-value="ensureResult(row).standard_value" @update:model-value="(v) => ensureResult(row).standard_value = String(v)" />
                                            <Input type="file" accept="image/*,.pdf" @change="(e: any) => ensureResult(row).report = e.target.files?.[0] ?? null" />
                                            <Button v-if="can('construction.quality.test_result')" size="sm" :disabled="resultBusy === row.id" @click="saveResult(row)">{{ t('qc.save_result') }}</Button>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="!tests?.length"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <template v-else-if="tab === 'ncr'">
                <Card v-if="project.open && can('construction.quality.add_ncr')">
                    <CardContent class="grid gap-3 pt-6 sm:grid-cols-2">
                        <FormField :label="t('qc.description')" for="nd" class="sm:col-span-2"><textarea id="nd" v-model="ncrForm.description" rows="2" class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm" /></FormField>
                        <FormField :label="t('qc.severity')" for="ns"><FormSelect id="ns" v-model="ncrForm.severity"><option v-for="x in severities" :key="x" :value="x">{{ t(`qc.severities.${x}`) }}</option></FormSelect></FormField>
                        <FormField :label="t('qc.due')" for="nu"><Input id="nu" type="date" v-model="ncrForm.due_date" /></FormField>
                        <div><Button v-if="can('construction.quality.add_ncr')" :disabled="ncrForm.processing" @click="saveNcr">{{ t('qc.new_ncr') }}</Button></div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('qc.ncr_no') }}</th><th class="px-4 py-2">{{ t('qc.description') }}</th>
                                <th class="px-4 py-2">{{ t('qc.severity') }}</th><th class="px-4 py-2">{{ t('qc.status') }}</th><th class="px-4 py-2"></th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="n in ncrs" :key="n.id" class="border-b last:border-0">
                                    <td class="px-4 py-2 font-medium">{{ n.ncr_no }}</td>
                                    <td class="px-4 py-2 max-w-md">{{ n.description }}</td>
                                    <td class="px-4 py-2">{{ t(`qc.severities.${n.severity}`) }}</td>
                                    <td class="px-4 py-2">{{ t(`qc.ncr_status.${n.status}`) }}</td>
                                    <td class="px-4 py-2 text-right">
<Button v-if="project.open && n.status === 'open' && can('construction.quality.update_ncr')" size="sm" variant="outline" @click="patchNcr(n, 'in_progress')">{{ t('qc.start') }}</Button>
                            <Button v-if="project.open && n.status !== 'closed' && can('construction.quality.update_ncr')" size="sm" class="ml-1" @click="patchNcr(n, 'closed')">{{ t('qc.close') }}</Button>
                                    </td>
                                </tr>
                                <tr v-if="!ncrs?.length"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <template v-else-if="tab === 'safety'">
                <Card v-if="project.open && can('construction.quality.add_incident')">
                    <CardContent class="grid gap-3 pt-6 sm:grid-cols-2">
                        <FormField :label="t('qc.date')" for="sd"><Input id="sd" type="date" :max="today" v-model="incidentForm.date" /></FormField>
                        <FormField :label="t('qc.type')" for="sty"><FormSelect id="sty" v-model="incidentForm.type"><option v-for="x in incidentTypes" :key="x" :value="x">{{ t(`qc.incident_types.${x}`) }}</option></FormSelect></FormField>
                        <FormField :label="t('qc.injured')" for="si"><Input id="si" v-model="incidentForm.injured_person" /></FormField>
                        <FormField :label="t('qc.cost')" for="sc"><Input id="sc" type="number" min="0" v-model="incidentForm.cost" /></FormField>
                        <FormField :label="t('qc.description')" for="sde" class="sm:col-span-2"><textarea id="sde" v-model="incidentForm.description" rows="2" class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm" /></FormField>
                        <FormField :label="t('qc.action')" for="sa" class="sm:col-span-2"><Input id="sa" v-model="incidentForm.action_taken" /></FormField>
                        <div><Button v-if="can('construction.quality.add_incident')" :disabled="incidentForm.processing" @click="saveIncident">{{ t('qc.log_incident') }}</Button></div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('qc.date') }}</th><th class="px-4 py-2">{{ t('qc.type') }}</th>
                                <th class="px-4 py-2">{{ t('qc.description') }}</th><th class="px-4 py-2 text-right">{{ t('qc.cost') }}</th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="s in incidents" :key="s.id" class="border-b last:border-0">
                                    <td class="px-4 py-2">{{ s.date }}</td>
                                    <td class="px-4 py-2">{{ t(`qc.incident_types.${s.type}`) }}</td>
                                    <td class="px-4 py-2">{{ s.description }}</td>
                                    <td class="px-4 py-2 text-right">{{ Number(s.cost).toLocaleString() }}</td>
                                </tr>
                                <tr v-if="!incidents?.length"><td colspan="4" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <template v-else>
                <div v-if="snagReport" class="grid gap-3 sm:grid-cols-3">
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('qc.open_snags') }}</div><div class="text-2xl font-semibold">{{ snagReport.total - snagReport.closed }}</div></CardContent></Card>
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('qc.closed_snags') }}</div><div class="text-2xl font-semibold">{{ snagReport.closed }}</div></CardContent></Card>
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('qc.snag_percent') }}</div><div class="text-2xl font-semibold">{{ snagReport.percent }}%</div></CardContent></Card>
                </div>
                <Card v-if="project.open && can('construction.quality.add_snag')">
                    <CardContent class="grid gap-3 pt-6 sm:grid-cols-3">
                        <FormField :label="t('qc.unit')" for="su"><Input id="su" v-model="snagForm.unit_label" placeholder="5B" /></FormField>
                        <FormField :label="t('qc.area')" for="sar"><Input id="sar" v-model="snagForm.area" /></FormField>
                        <FormField :label="t('qc.vendor')" for="sv"><FormSelect id="sv" v-model="snagForm.assigned_vendor_id"><option value="">—</option><option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option></FormSelect></FormField>
                        <FormField :label="t('qc.description')" for="sdes" class="sm:col-span-2"><Input id="sdes" v-model="snagForm.description" /></FormField>
                        <FormField :label="t('qc.photo_before')" for="spb"><Input id="spb" type="file" accept="image/*" @change="(e: any) => snagForm.photo_before = e.target.files?.[0] ?? null" /></FormField>
                        <div class="flex items-end"><Button v-if="can('construction.quality.add_snag')" :disabled="snagForm.processing" @click="saveSnag">{{ t('qc.new_snag') }}</Button></div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('qc.unit') }}</th><th class="px-4 py-2">{{ t('qc.description') }}</th>
                                <th class="px-4 py-2">{{ t('qc.status') }}</th><th class="px-4 py-2"></th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="s in snags" :key="s.id" class="border-b last:border-0">
                                    <td class="px-4 py-2">{{ s.unit }}<div class="text-xs text-muted-foreground">{{ s.area }}</div></td>
                                    <td class="px-4 py-2">{{ s.description }}<div class="text-xs text-muted-foreground">{{ s.vendor }}</div></td>
                                    <td class="px-4 py-2">{{ t(`qc.snag_status.${s.status}`) }}</td>
                                    <td class="px-4 py-2 text-right">
                                        <Input v-if="project.open && s.status === 'open' && can('construction.quality.update_snag')" type="file" accept="image/*" class="mb-1 max-w-48" @change="(e: any) => fixSnag(s, e.target.files?.[0] ?? null, 'fixed')" />
<Button v-if="project.open && s.status === 'fixed' && can('construction.quality.update_snag')" size="sm" variant="outline" @click="fixSnag(s, null, 'verified')">{{ t('qc.verify') }}</Button>
                            <Button v-if="project.open && s.status === 'verified' && can('construction.quality.update_snag')" size="sm" class="ml-1" @click="fixSnag(s, null, 'closed')">{{ t('qc.close') }}</Button>
                                    </td>
                                </tr>
                                <tr v-if="!snags?.length"><td colspan="4" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>
        </div>
    </AppLayout>
</template>
