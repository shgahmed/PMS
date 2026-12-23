<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

interface Approval {
    id: number;
    kind: string;
    title: string;
    authority: string | null;
    stage: 'pre' | 'post';
    mandatory: boolean;
    status: string;
    reference_no: string | null;
    applied_on: string | null;
    approved_on: string | null;
    expires_on: string | null;
    fee: string | null;
    notes: string | null;
    vault_document_id: number | null;
}

const props = defineProps<{
    project: {
        id: number;
        code: string;
        name: string;
        status: string;
        building_id: number;
        building: string | null;
        building_address: string | null;
        manager: string | null;
        planned_start: string | null;
        planned_end: string | null;
        actual_start: string | null;
        actual_end: string | null;
        budget_total: string;
        progress: number;
        planned_progress: number | null;
        behind: number | null;
        land_area: string | null;
        land_unit: string;
        plot_no: string | null;
        dag_no: string | null;
        mouza: string | null;
        floors_planned: number | null;
        basements: number;
        units_planned: number | null;
        area_sqft_planned: string | null;
        notes: string | null;
        open: boolean;
    };
    stakeholders: { id: number; role: string; name: string; company: string | null; phone: string | null; email: string | null; note: string | null }[];
    approvals: Approval[];
    pending: string[];
    documents: { id: number; title: string; category: string; expires_on: string | null; state: string }[];
    roles: string[];
    approvalStatuses: string[];
    statuses: string[];
    canManage: boolean;
    canForce: boolean;
    canVault: boolean;
}>();

const { t } = useI18n();
const { can } = usePermission();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('cons.title'), href: '/construction/projects' },
    { title: props.project.name, href: '#' },
]);
const money = (v: string | number | null) => (v === null || v === undefined ? '—' : Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 }));

// ───── status ─────
const status = useForm({ status: props.project.status, force: false });
const changeStatus = () => status.post(route('construction.projects.status', props.project.id), { preserveScroll: true });
const statusBadge = (s: string) =>
    ({
        planning: 'bg-muted text-muted-foreground',
        approvals: 'bg-blue-100 text-blue-800',
        active: 'bg-green-100 text-green-800',
        on_hold: 'bg-amber-100 text-amber-800',
        completed: 'bg-emerald-100 text-emerald-800',
        handed_over: 'bg-emerald-100 text-emerald-800',
        cancelled: 'bg-red-100 text-red-800',
    })[s] ?? 'bg-muted';
const settable = computed(() => props.statuses.filter((s) => s !== 'handed_over'));

// ───── permits ─────
const editing = ref<number | 'new' | null>(null);
const af = useForm({
    title: '',
    authority: '',
    stage: 'pre',
    mandatory: false,
    status: 'not_started',
    reference_no: '',
    applied_on: '',
    approved_on: '',
    expires_on: '',
    fee: '',
    notes: '',
    vault_document_id: '' as string | number,
});
const openApproval = (a: Approval | null) => {
    af.clearErrors();
    editing.value = a ? a.id : 'new';
    af.title = a?.title ?? '';
    af.authority = a?.authority ?? '';
    af.stage = a?.stage ?? 'pre';
    af.mandatory = a?.mandatory ?? false;
    af.status = a?.status ?? 'not_started';
    af.reference_no = a?.reference_no ?? '';
    af.applied_on = a?.applied_on ?? '';
    af.approved_on = a?.approved_on ?? '';
    af.expires_on = a?.expires_on ?? '';
    af.fee = a?.fee ?? '';
    af.notes = a?.notes ?? '';
    af.vault_document_id = a?.vault_document_id ?? '';
};
const saveApproval = () => {
    const opts = { preserveScroll: true, onSuccess: () => (editing.value = null) };
    editing.value === 'new'
        ? af.post(route('construction.projects.approvals.store', props.project.id), opts)
        : af.put(route('construction.projects.approvals.update', [props.project.id, editing.value]), opts);
};
const removeApproval = (a: Approval) => confirm(t('common.confirm_delete')) && router.delete(route('construction.projects.approvals.destroy', [props.project.id, a.id]), { preserveScroll: true });
const approvalBadge = (s: string) => ({ not_started: 'bg-muted text-muted-foreground', applied: 'bg-blue-100 text-blue-800', in_review: 'bg-amber-100 text-amber-800', approved: 'bg-green-100 text-green-800', rejected: 'bg-red-100 text-red-800' })[s] ?? 'bg-muted';
const stages = computed(() => (['pre', 'post'] as const).map((s) => ({ key: s, rows: props.approvals.filter((a) => a.stage === s) })));

// ───── parties ─────
const sf = useForm({ role: 'architect', name: '', company: '', phone: '', email: '', note: '' });
const addParty = () => sf.post(route('construction.projects.stakeholders.store', props.project.id), { preserveScroll: true, onSuccess: () => sf.reset('name', 'company', 'phone', 'email', 'note') });
const removeParty = (id: number) => confirm(t('common.confirm_delete')) && router.delete(route('construction.projects.stakeholders.destroy', [props.project.id, id]), { preserveScroll: true });

const docBadge = (s: string) => ({ none: 'bg-muted text-muted-foreground', valid: 'bg-green-100 text-green-800', expiring: 'bg-amber-100 text-amber-800', expired: 'bg-red-100 text-red-800' })[s] ?? 'bg-muted';
</script>

<template>
    <Head :title="project.name" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="flex items-center gap-2 text-2xl font-semibold">
                        {{ project.name }}
                        <span class="rounded-full px-2 py-0.5 text-xs font-normal" :class="statusBadge(project.status)">{{ t(`cons.status.${project.status}`) }}</span>
                    </h1>
                    <p class="text-sm text-muted-foreground">{{ project.code }} · {{ project.building }}<span v-if="project.building_address"> · {{ project.building_address }}</span></p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="can('construction.projects.open_schedule')" as-child><Link :href="route('construction.projects.schedule', project.id)">{{ t('cons.schedule') }}</Link></Button>
                    <Button v-if="can('construction.boq.manage')" as-child variant="outline"><Link :href="route('construction.projects.boq', project.id)">{{ t('boq.title') }}</Link></Button>
                    <Button v-if="can('construction.budget.view')" as-child variant="outline"><Link :href="route('construction.projects.budget', project.id)">{{ t('budgetc.title') }}</Link></Button>
                    <Button v-if="can('construction.materials.view')" as-child variant="outline"><Link :href="route('construction.projects.materials', project.id)">{{ t('mat.title') }}</Link></Button>
                    <Button v-if="can('construction.workorders.view')" as-child variant="outline"><Link :href="route('construction.workorders.index', { project: project.id })">{{ t('wo.title') }}</Link></Button>
                    <Button v-if="can('construction.labour.view')" as-child variant="outline"><Link :href="route('construction.projects.labour', project.id)">{{ t('lab.title') }}</Link></Button>
                    <Button v-if="can('construction.sitereport.fill')" as-child variant="outline"><Link :href="route('construction.projects.site-reports', project.id)">{{ t('sr.title') }}</Link></Button>
                    <Button v-if="can('construction.quality.manage')" as-child variant="outline"><Link :href="route('construction.projects.quality', project.id)">{{ t('qc.title') }}</Link></Button>
                    <Button v-if="can('construction.planning.manage')" as-child variant="outline"><Link :href="route('construction.projects.control', project.id)">{{ t('ctl.title') }}</Link></Button>
                    <Button v-if="can('construction.handover.perform') && (project.status === 'completed' || project.status === 'handed_over')" as-child variant="outline"><Link :href="route('construction.projects.handover', project.id)">{{ t('ho.title') }}</Link></Button>
                    <Button v-if="can('construction.reports.view')" as-child variant="outline"><Link :href="route('construction.projects.reports', project.id)">{{ t('cdash.reports') }}</Link></Button>
                    <Button v-if="can('construction.projects.edit')" as-child variant="outline"><Link :href="route('construction.projects.edit', project.id)">{{ t('common.edit') }}</Link></Button>
                </div>
            </div>

            <div v-if="pending.length && ['planning', 'approvals'].includes(project.status)" class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                <strong>{{ t('cons.pending_title', { n: pending.length }) }}</strong>
                <ul class="ml-5 list-disc"><li v-for="p in pending" :key="p">{{ p }}</li></ul>
            </div>

            <div class="grid gap-4 md:grid-cols-3">
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('cons.progress') }}</CardTitle></CardHeader>
                    <CardContent>
                        <div class="text-3xl font-semibold">{{ project.progress }}%</div>
                        <div class="my-2 h-2 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full bg-primary" :style="{ width: project.progress + '%' }"></div></div>
                        <div v-if="project.planned_progress !== null" class="text-sm text-muted-foreground">
                            {{ t('cons.planned_progress') }}: {{ project.planned_progress }}%
                            <span v-if="project.behind !== null" :class="project.behind > 5 ? 'text-red-600' : 'text-green-700'">· {{ project.behind > 5 ? t('cons.behind', { n: project.behind }) : t('cons.on_track') }}</span>
                        </div>
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('cons.period') }}</CardTitle></CardHeader>
                    <CardContent class="space-y-1 text-sm">
                        <div>{{ t('cons.planned') }}: {{ project.planned_start ?? '—' }} → {{ project.planned_end ?? '—' }}</div>
                        <div>{{ t('cons.actual') }}: {{ project.actual_start ?? '—' }} → {{ project.actual_end ?? '—' }}</div>
                        <div>{{ t('cons.budget') }}: {{ money(project.budget_total) }}</div>
                        <div>{{ t('cons.manager') }}: {{ project.manager ?? '—' }}</div>
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('cons.status_change') }}</CardTitle></CardHeader>
                    <CardContent>
                        <form v-if="can('construction.projects.change_status')" class="grid gap-2" @submit.prevent="changeStatus">
                            <FormSelect v-model="status.status"><option v-for="s in settable" :key="s" :value="s">{{ t(`cons.status.${s}`) }}</option></FormSelect>
                            <label v-if="canForce && status.status === 'active' && pending.length" class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="status.force" /> {{ t('cons.force') }}</label>
                            <p v-if="status.errors.status" class="text-sm text-red-600">{{ status.errors.status }}</p>
                            <Button type="submit" size="sm" :disabled="status.processing || status.status === project.status">{{ t('common.save') }}</Button>
                        </form>
                        <span v-else class="text-sm">{{ t(`cons.status.${project.status}`) }}</span>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('cons.land') }} & {{ t('cons.building_plan') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-x-6 gap-y-1 text-sm md:grid-cols-3">
                    <div>{{ t('cons.land_area') }}: {{ project.land_area ? `${project.land_area} ${t(`cons.unit.${project.land_unit}`)}` : '—' }}</div>
                    <div>{{ t('cons.mouza') }}: {{ project.mouza ?? '—' }}</div>
                    <div>{{ t('cons.plot_no') }} / {{ t('cons.dag_no') }}: {{ project.plot_no ?? '—' }} / {{ project.dag_no ?? '—' }}</div>
                    <div>{{ t('cons.floors_planned') }}: {{ project.floors_planned ?? '—' }} (+{{ project.basements }} {{ t('cons.basements') }})</div>
                    <div>{{ t('cons.units_planned') }}: {{ project.units_planned ?? '—' }}</div>
                    <div>{{ t('cons.area_planned') }}: {{ project.area_sqft_planned ? money(project.area_sqft_planned) : '—' }}</div>
                    <div v-if="project.notes" class="md:col-span-3 text-muted-foreground">{{ project.notes }}</div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader class="flex-row items-center justify-between">
                    <CardTitle class="text-base">{{ t('cons.approvals') }}</CardTitle>
                    <Button v-if="can('construction.projects.add_approval') && editing === null" size="sm" variant="outline" @click="openApproval(null)">{{ t('cons.add_approval') }}</Button>
                </CardHeader>
                <CardContent class="space-y-4">
                    <form v-if="editing !== null" class="grid gap-3 rounded-md border p-3 md:grid-cols-4" @submit.prevent="saveApproval">
                        <FormField :label="t('cons.approval_title')" for="a_title" :error="af.errors.title" class="md:col-span-2"><Input id="a_title" v-model="af.title" maxlength="200" required /></FormField>
                        <FormField :label="t('cons.authority')" for="a_auth" :error="af.errors.authority"><Input id="a_auth" v-model="af.authority" maxlength="100" /></FormField>
                        <FormField :label="t('common.status')" for="a_status" :error="af.errors.status">
                            <FormSelect id="a_status" v-model="af.status"><option v-for="s in approvalStatuses" :key="s" :value="s">{{ t(`cons.ap.${s}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('cons.stage_label')" for="a_stage" :error="af.errors.stage">
                            <FormSelect id="a_stage" v-model="af.stage"><option value="pre">{{ t('cons.stage.pre') }}</option><option value="post">{{ t('cons.stage.post') }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('cons.mandatory')" for="a_mand" :error="af.errors.mandatory"><label class="flex items-center gap-2 text-sm"><input id="a_mand" type="checkbox" v-model="af.mandatory" /> {{ t('cons.mandatory_hint') }}</label></FormField>
                        <FormField :label="t('cons.reference')" for="a_ref" :error="af.errors.reference_no"><Input id="a_ref" v-model="af.reference_no" maxlength="80" /></FormField>
                        <FormField :label="t('cons.fee')" for="a_fee" :error="af.errors.fee"><Input id="a_fee" type="number" min="0" step="0.01" v-model="af.fee" /></FormField>
                        <FormField :label="t('cons.applied_on')" for="a_app" :error="af.errors.applied_on"><Input id="a_app" type="date" v-model="af.applied_on" /></FormField>
                        <FormField :label="t('cons.approved_on')" for="a_appr" :error="af.errors.approved_on"><Input id="a_appr" type="date" v-model="af.approved_on" /></FormField>
                        <FormField :label="t('cons.expires_on')" for="a_exp" :error="af.errors.expires_on"><Input id="a_exp" type="date" v-model="af.expires_on" /></FormField>
                        <FormField v-if="canVault" :label="t('cons.vault_doc')" for="a_doc" :error="af.errors.vault_document_id">
                            <FormSelect id="a_doc" v-model="af.vault_document_id" :placeholder="t('common.select')"><option v-for="d in documents" :key="d.id" :value="d.id">{{ d.title }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('common.notes')" for="a_notes" :error="af.errors.notes" class="md:col-span-4"><Input id="a_notes" v-model="af.notes" maxlength="500" /></FormField>
                        <div class="flex gap-2 md:col-span-4">
                            <Button type="submit" size="sm" :disabled="af.processing">{{ t('common.save') }}</Button>
                            <Button type="button" size="sm" variant="outline" @click="editing = null">{{ t('common.cancel') }}</Button>
                        </div>
                    </form>

                    <div v-for="s in stages" :key="s.key">
                        <h3 class="mb-1 text-sm font-medium text-muted-foreground">{{ t(`cons.stage.${s.key}`) }}</h3>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <tbody>
                                    <tr v-for="a in s.rows" :key="a.id" class="border-b last:border-0">
                                        <td class="py-2 pr-3">
                                            <div class="font-medium">{{ a.title }}<span v-if="a.mandatory" class="ml-1 text-red-600" :title="t('cons.mandatory')">*</span></div>
                                            <div class="text-xs text-muted-foreground">{{ [a.authority, a.reference_no].filter(Boolean).join(' · ') }}</div>
                                        </td>
                                        <td class="px-3 py-2"><span class="rounded-full px-2 py-0.5 text-xs" :class="approvalBadge(a.status)">{{ t(`cons.ap.${a.status}`) }}</span></td>
                                        <td class="px-3 py-2 text-xs text-muted-foreground">
                                            <div v-if="a.approved_on">{{ t('cons.approved_on') }}: {{ a.approved_on }}</div>
                                            <div v-else-if="a.applied_on">{{ t('cons.applied_on') }}: {{ a.applied_on }}</div>
                                            <div v-if="a.expires_on">{{ t('cons.expires_on') }}: {{ a.expires_on }}</div>
                                        </td>
                                        <td class="whitespace-nowrap py-2 pl-3 text-right">
                                            <Button v-if="a.vault_document_id && canVault" as-child size="sm" variant="ghost"><Link :href="route('core.vault.show', a.vault_document_id)">{{ t('cons.paper') }}</Link></Button>
                                            <Button v-if="can('construction.projects.edit_approval')" size="sm" variant="outline" @click="openApproval(a)">{{ t('common.edit') }}</Button>
                                                <Button v-if="can('construction.projects.delete_approval')" size="sm" variant="ghost" class="text-red-600" @click="removeApproval(a)">{{ t('common.delete') }}</Button>
                                        </td>
                                    </tr>
                                    <tr v-if="s.rows.length === 0"><td class="py-2 text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </CardContent>
            </Card>

            <div class="grid gap-4 md:grid-cols-2">
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('cons.parties') }}</CardTitle></CardHeader>
                    <CardContent class="space-y-3">
                        <ul class="divide-y text-sm">
                            <li v-for="s in stakeholders" :key="s.id" class="flex items-start justify-between gap-2 py-2">
                                <div>
                                    <div class="font-medium">{{ s.name }}<span class="ml-2 text-xs font-normal text-muted-foreground">{{ t(`cons.role.${s.role}`) }}</span></div>
                                    <div class="text-xs text-muted-foreground">{{ [s.company, s.phone, s.email, s.note].filter(Boolean).join(' · ') }}</div>
                                </div>
                                <Button v-if="can('construction.projects.delete_party')" size="sm" variant="ghost" class="text-red-600" @click="removeParty(s.id)">{{ t('common.delete') }}</Button>
                            </li>
                            <li v-if="stakeholders.length === 0" class="py-2 text-muted-foreground">{{ t('common.no_data') }}</li>
                        </ul>
                        <form v-if="can('construction.projects.add_party')" class="grid gap-2 border-t pt-3 md:grid-cols-2" @submit.prevent="addParty">
                            <FormField :label="t('cons.role_label')" for="s_role" :error="sf.errors.role">
                                <FormSelect id="s_role" v-model="sf.role"><option v-for="r in roles" :key="r" :value="r">{{ t(`cons.role.${r}`) }}</option></FormSelect>
                            </FormField>
                            <FormField :label="t('common.name')" for="s_name" :error="sf.errors.name"><Input id="s_name" v-model="sf.name" maxlength="150" required /></FormField>
                            <FormField :label="t('cons.company')" for="s_co" :error="sf.errors.company"><Input id="s_co" v-model="sf.company" maxlength="150" /></FormField>
                            <FormField :label="t('common.phone')" for="s_ph" :error="sf.errors.phone"><Input id="s_ph" v-model="sf.phone" maxlength="30" /></FormField>
                            <FormField :label="t('common.email')" for="s_em" :error="sf.errors.email"><Input id="s_em" type="email" v-model="sf.email" maxlength="150" /></FormField>
                            <FormField :label="t('common.notes')" for="s_no" :error="sf.errors.note"><Input id="s_no" v-model="sf.note" maxlength="250" /></FormField>
                            <Button type="submit" size="sm" class="md:col-span-2" :disabled="sf.processing">{{ t('common.add') }}</Button>
                        </form>
                    </CardContent>
                </Card>

                <Card v-if="canVault">
                    <CardHeader class="flex-row items-center justify-between">
                        <CardTitle class="text-base">{{ t('cons.documents') }}</CardTitle>
                        <Button as-child size="sm" variant="outline"><Link :href="route('core.vault.index', { building_id: project.building_id })">{{ t('cons.open_vault') }}</Link></Button>
                    </CardHeader>
                    <CardContent>
                        <p class="mb-2 text-xs text-muted-foreground">{{ t('cons.documents_hint') }}</p>
                        <ul class="divide-y text-sm">
                            <li v-for="d in documents" :key="d.id" class="flex items-center justify-between gap-2 py-2">
                                <Link :href="route('core.vault.show', d.id)" class="hover:underline">{{ d.title }}</Link>
                                <span class="rounded-full px-2 py-0.5 text-xs" :class="docBadge(d.state)">{{ t(`vault.cat.${d.category}`) }}</span>
                            </li>
                            <li v-if="documents.length === 0" class="py-2 text-muted-foreground">{{ t('common.no_data') }}</li>
                        </ul>
                    </CardContent>
                </Card>
            </div>
        </div>
    </AppLayout>
</template>
