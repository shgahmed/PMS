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
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    project: { id: number; code: string; name: string; status: string; open: boolean };
    tab: string;
    snapshot: { equipment: number; vo_pending: number; rfi_open: number; risks_open: number; funding_gap: number; funding_received?: number };
    canManage: boolean;
    canDecide: boolean;
    today: string;
    types?: string[];
    ownerships?: string[];
    bases?: string[];
    statuses?: string[];
    phases?: { id: number; name: string }[];
    vendors?: { id: number; name: string }[];
    equipment?: any[];
    rent_cost?: number;
    rent_settlements?: any[];
    default_fuel_rate?: number;
    payment_methods?: string[];
    categories?: { id: number; name: string }[];
    workOrders?: { id: number; wo_no: string; title: string }[];
    vos?: any[];
    rfis?: any[];
    meetings?: any[];
    people?: { id: number; name: string }[];
    risks?: any[];
    sources?: any[];
    rows?: any[];
    evm?: { bac: number; pv: number; ev: number; ac: number; cpi: number | null; spi: number | null; eac: number | null; progress: number; planned: number | null };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('ctl.title'), href: '/construction/control' },
    { title: props.project.name, href: '#' },
]);
const tabs = ['equipment', 'vo', 'rfi', 'meetings', 'risks', 'funding', 'cashflow', 'match', 'wastage', 'evm'] as const;
const goTab = (tab: string) => router.get(route('construction.projects.control', props.project.id), { tab }, { preserveState: false });
const money = (v: number | string | null | undefined) => Number(v ?? 0).toLocaleString(undefined, { maximumFractionDigits: 0 });

const eqForm = useForm({ name: '', type: 'other', ownership: 'owned', rent_rate: 0, rent_basis: 'day', supplier_id: '', in_date: '', status: 'active' });
const saveEq = () => eqForm.post(route('construction.projects.control.equipment.store', props.project.id), { preserveScroll: true, onSuccess: () => eqForm.reset() });
const usageForm = useForm({ date: props.today, hours: 8, fuel_litre: 0, operator: '', phase_id: '' as string | number });
const logUsage = (id: number) => usageForm.post(route('construction.projects.control.equipment.usage', [props.project.id, id]), { preserveScroll: true });

const settleForm = useForm({
    period_from: props.today.slice(0, 8) + '01',
    period_to: props.today,
    payment_method: 'cash',
    fuel_rate: (props.default_fuel_rate ?? '') as string | number,
    notes: '',
});
const settleRent = () => settleForm.post(route('construction.projects.control.equipment.settle', props.project.id), {
    preserveScroll: true,
    onSuccess: () => {
        settleForm.reset('notes');
        settleForm.fuel_rate = props.default_fuel_rate ?? '';
    },
});

const voForm = useForm({ description: '', cost_impact: 0, time_impact_days: 0, work_order_id: '', category_id: '' });
const saveVo = () => voForm.post(route('construction.projects.control.vo.store', props.project.id), { preserveScroll: true, onSuccess: () => voForm.reset() });
const decideVo = (id: number, approve: boolean) => router.post(route('construction.projects.control.vo.decide', [props.project.id, id]), { approve }, { preserveScroll: true });

const rfiForm = useForm({ subject: '', question: '', to_person: '', due_date: '' });
const saveRfi = () => rfiForm.post(route('construction.projects.control.rfi.store', props.project.id), { preserveScroll: true, onSuccess: () => rfiForm.reset() });
const replyForms = useForm({ reply: '', status: 'answered' });
const answerRfi = (id: number) => replyForms.post(route('construction.projects.control.rfi.answer', [props.project.id, id]), { preserveScroll: true, onSuccess: () => replyForms.reset() });

const meetForm = useForm({ date: props.today, title: '', attendees: '', minutes: '', action_items: '' });
const saveMeet = () => meetForm.post(route('construction.projects.control.meetings.store', props.project.id), { preserveScroll: true, onSuccess: () => meetForm.reset('title', 'attendees', 'minutes', 'action_items') });

const riskForm = useForm({ description: '', probability: 3, impact: 3, mitigation: '', owner_id: '', status: 'open' });
const saveRisk = () => riskForm.post(route('construction.projects.control.risks.store', props.project.id), { preserveScroll: true, onSuccess: () => riskForm.reset() });
const closeRisk = (id: number) => router.put(route('construction.projects.control.risks.update', [props.project.id, id]), {
    description: props.risks?.find((r) => r.id === id)?.description, probability: props.risks?.find((r) => r.id === id)?.probability,
    impact: props.risks?.find((r) => r.id === id)?.impact, mitigation: props.risks?.find((r) => r.id === id)?.mitigation,
    owner_id: props.risks?.find((r) => r.id === id)?.owner_id, status: 'closed',
}, { preserveScroll: true });

const fundForm = useForm({ source_type: 'own', name: '', amount: 0, received: 0, interest_rate: 0, date: props.today });
const saveFund = () => fundForm.post(route('construction.projects.control.funding.store', props.project.id), { preserveScroll: true, onSuccess: () => fundForm.reset() });

const cfForm = useForm({ month: props.today.slice(0, 7), planned_outflow: 0, planned_inflow: 0, actual_outflow: 0, actual_inflow: 0, refresh_actual: false });
const saveCf = () => { cfForm.refresh_actual = false; cfForm.post(route('construction.projects.control.cashflow.store', props.project.id), { preserveScroll: true }); };
const refreshCf = () => { cfForm.refresh_actual = true; cfForm.post(route('construction.projects.control.cashflow.store', props.project.id), { preserveScroll: true }); };
</script>

<template>
    <Head :title="`${t('ctl.title')} - ${project.name}`" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ project.name }}</h1>
                    <p class="text-sm text-muted-foreground">{{ project.code }} · {{ t('ctl.title') }}</p>
                </div>
                <div class="flex flex-wrap gap-3 text-sm">
                    <div>{{ t('ctl.vo_pending') }}: <span class="font-medium" :class="snapshot.vo_pending ? 'text-amber-600' : ''">{{ snapshot.vo_pending }}</span></div>
                    <div>{{ t('ctl.rfi_open') }}: <span class="font-medium">{{ snapshot.rfi_open }}</span></div>
                </div>
            </div>

            <div class="flex flex-wrap gap-1 border-b">
                <button v-for="tb in tabs" :key="tb" type="button" class="px-3 py-2 text-sm" :class="tab === tb ? 'border-b-2 border-primary font-medium' : 'text-muted-foreground'" @click="goTab(tb)">{{ t(`ctl.tabs.${tb}`) }}</button>
            </div>

            <!-- Equipment -->
            <template v-if="tab === 'equipment'">
                <Card v-if="project.open && can('construction.planning.add_equipment')">
                    <CardContent class="grid gap-3 pt-6 sm:grid-cols-3">
                        <FormField :label="t('ctl.name')"><Input v-model="eqForm.name" /></FormField>
                        <FormField :label="t('ctl.type')"><FormSelect v-model="eqForm.type"><option v-for="x in types" :key="x" :value="x">{{ t(`ctl.eq_types.${x}`) }}</option></FormSelect></FormField>
                        <FormField :label="t('ctl.ownership')"><FormSelect v-model="eqForm.ownership"><option v-for="x in ownerships" :key="x" :value="x">{{ t(`ctl.ownerships.${x}`) }}</option></FormSelect></FormField>
                        <FormField v-if="eqForm.ownership === 'rented'" :label="t('ctl.rent_rate')"><Input type="number" v-model="eqForm.rent_rate" /></FormField>
                        <FormField v-if="eqForm.ownership === 'rented'" :label="t('ctl.rent_basis')"><FormSelect v-model="eqForm.rent_basis"><option v-for="x in bases" :key="x" :value="x">{{ x }}</option></FormSelect></FormField>
                        <div class="flex items-end"><Button v-if="can('construction.planning.add_equipment')" :disabled="eqForm.processing" @click="saveEq">{{ t('ctl.add_equipment') }}</Button></div>
                    </CardContent>
                </Card>
                <p v-if="rent_cost" class="text-sm text-muted-foreground">{{ t('ctl.rent_cost') }}: {{ money(rent_cost) }}</p>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('ctl.name') }}</th><th class="px-4 py-2">{{ t('ctl.type') }}</th>
                                <th class="px-4 py-2">{{ t('ctl.ownership') }}</th><th class="px-4 py-2 text-right">{{ t('ctl.hours') }}</th><th class="px-4 py-2"></th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="e in equipment" :key="e.id" class="border-b align-top last:border-0">
                                    <td class="px-4 py-2">{{ e.name }}<div class="text-xs text-muted-foreground">{{ e.status }}</div></td>
                                    <td class="px-4 py-2">{{ t(`ctl.eq_types.${e.type}`) }}</td>
                                    <td class="px-4 py-2">{{ t(`ctl.ownerships.${e.ownership}`) }}</td>
                                    <td class="px-4 py-2 text-right">{{ e.hours }}</td>
                                    <td class="px-4 py-2" v-if="project.open && e.status === 'active' && can('construction.planning.log_usage')">
                                        <div class="flex flex-wrap gap-1">
                                            <Input type="number" class="w-20" v-model="usageForm.hours" />
                                            <Button v-if="can('construction.planning.log_usage')" size="sm" variant="outline" @click="logUsage(e.id)">{{ t('ctl.log_usage') }}</Button>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="!equipment?.length"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
                <Card v-if="project.open && can('construction.planning.settle_rent')">
                    <CardContent class="grid gap-3 pt-6 sm:grid-cols-3">
                        <FormField :label="t('ctl.period_from')"><Input type="date" v-model="settleForm.period_from" /></FormField>
                        <FormField :label="t('ctl.period_to')"><Input type="date" v-model="settleForm.period_to" /></FormField>
                        <FormField :label="t('ctl.payment_method')">
                            <FormSelect v-model="settleForm.payment_method">
                                <option v-for="m in payment_methods" :key="m" :value="m">{{ m }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('ctl.fuel_rate')"><Input type="number" v-model="settleForm.fuel_rate" :placeholder="t('ctl.fuel_rate_hint')" /></FormField>
                        <FormField :label="t('ctl.notes')"><Input v-model="settleForm.notes" /></FormField>
                        <div class="flex items-end"><Button v-if="can('construction.planning.settle_rent')" :disabled="settleForm.processing" @click="settleRent">{{ t('ctl.settle_rent') }}</Button></div>
                    </CardContent>
                </Card>
                <Card v-if="rent_settlements?.length">
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('ctl.period') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('ctl.rent') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('ctl.fuel') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('ctl.total') }}</th>
                                <th class="px-4 py-2">{{ t('ctl.settled_by') }}</th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="s in rent_settlements" :key="s.id" class="border-b last:border-0">
                                    <td class="px-4 py-2">{{ s.period_from }} – {{ s.period_to }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(s.rent_amount) }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(s.fuel_amount) }}</td>
                                    <td class="px-4 py-2 text-right font-medium">{{ money(s.total) }}</td>
                                    <td class="px-4 py-2">{{ s.by }}<div class="text-xs text-muted-foreground">{{ s.settled_at }}</div></td>
                                </tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <!-- VO -->
            <template v-else-if="tab === 'vo'">
                <Card v-if="project.open && can('construction.planning.add_vo')">
                    <CardContent class="grid gap-3 pt-6 sm:grid-cols-2">
                        <FormField :label="t('ctl.description')" class="sm:col-span-2"><textarea v-model="voForm.description" rows="2" class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm" /></FormField>
                        <FormField :label="t('ctl.cost_impact')"><Input type="number" v-model="voForm.cost_impact" /></FormField>
                        <FormField :label="t('ctl.time_impact')"><Input type="number" v-model="voForm.time_impact_days" /></FormField>
                        <FormField :label="t('ctl.category')"><FormSelect v-model="voForm.category_id"><option value="">{{ t('ctl.contingency') }}</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option></FormSelect></FormField>
                        <div class="flex items-end"><Button v-if="can('construction.planning.add_vo')" :disabled="voForm.processing" @click="saveVo">{{ t('ctl.new_vo') }}</Button></div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('ctl.vo_no') }}</th><th class="px-4 py-2">{{ t('ctl.description') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('ctl.cost_impact') }}</th><th class="px-4 py-2">{{ t('ctl.status') }}</th><th class="px-4 py-2"></th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="v in vos" :key="v.id" class="border-b last:border-0">
                                    <td class="px-4 py-2 font-medium">{{ v.vo_no }}</td>
                                    <td class="px-4 py-2 max-w-md">{{ v.description }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(v.cost_impact) }}</td>
                                    <td class="px-4 py-2">{{ t(`ctl.vo_status.${v.status}`) }}</td>
                                    <td class="px-4 py-2 text-right" v-if="project.open && v.status === 'pending' && can('construction.planning.decide_vo')">
<Button v-if="can('construction.planning.decide_vo')" size="sm" @click="decideVo(v.id, true)">{{ t('ctl.approve') }}</Button>
                            <Button v-if="can('construction.planning.decide_vo')" size="sm" variant="outline" class="ml-1" @click="decideVo(v.id, false)">{{ t('ctl.reject') }}</Button>
                                    </td>
                                </tr>
                                <tr v-if="!vos?.length"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <!-- RFI -->
            <template v-else-if="tab === 'rfi'">
                <Card v-if="project.open && can('construction.planning.add_rfi')">
                    <CardContent class="grid gap-3 pt-6 sm:grid-cols-2">
                        <FormField :label="t('ctl.subject')"><Input v-model="rfiForm.subject" /></FormField>
                        <FormField :label="t('ctl.to_person')"><Input v-model="rfiForm.to_person" /></FormField>
                        <FormField :label="t('ctl.question')" class="sm:col-span-2"><textarea v-model="rfiForm.question" rows="2" class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm" /></FormField>
                        <div><Button v-if="can('construction.planning.add_rfi')" :disabled="rfiForm.processing" @click="saveRfi">{{ t('ctl.new_rfi') }}</Button></div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="space-y-3 p-4">
                        <div v-for="r in rfis" :key="r.id" class="rounded-md border p-3">
                            <div class="font-medium">{{ r.rfi_no }} — {{ r.subject }} <span class="text-xs text-muted-foreground">{{ t(`ctl.rfi_status.${r.status}`) }}</span></div>
                            <p class="mt-1 text-sm">{{ r.question }}</p>
                            <p v-if="r.reply" class="mt-1 text-sm text-muted-foreground">{{ r.reply }}</p>
                            <div v-if="project.open && r.status === 'open' && can('construction.planning.answer_rfi')" class="mt-2 flex gap-2">
                                <Input v-model="replyForms.reply" :placeholder="t('ctl.reply')" class="max-w-md" />
                                <Button v-if="can('construction.planning.answer_rfi')" size="sm" @click="answerRfi(r.id)">{{ t('ctl.answer') }}</Button>
                            </div>
                        </div>
                        <p v-if="!rfis?.length" class="py-6 text-center text-muted-foreground">{{ t('common.no_data') }}</p>
                    </CardContent>
                </Card>
            </template>

            <!-- Meetings -->
            <template v-else-if="tab === 'meetings'">
                <Card v-if="project.open && can('construction.planning.add_meeting')">
                    <CardContent class="grid gap-3 pt-6 sm:grid-cols-2">
                        <FormField :label="t('ctl.date')"><Input type="date" v-model="meetForm.date" /></FormField>
                        <FormField :label="t('ctl.meeting_title')"><Input v-model="meetForm.title" /></FormField>
                        <FormField :label="t('ctl.attendees')" class="sm:col-span-2"><Input v-model="meetForm.attendees" :placeholder="t('ctl.comma_list')" /></FormField>
                        <FormField :label="t('ctl.minutes')" class="sm:col-span-2"><textarea v-model="meetForm.minutes" rows="3" class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm" /></FormField>
                        <div><Button v-if="can('construction.planning.add_meeting')" :disabled="meetForm.processing" @click="saveMeet">{{ t('ctl.save_meeting') }}</Button></div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="space-y-3 p-4">
                        <div v-for="m in meetings" :key="m.id" class="rounded-md border p-3">
                            <div class="font-medium">{{ m.date }} — {{ m.title || t('ctl.meeting') }}</div>
                            <p class="mt-1 whitespace-pre-wrap text-sm">{{ m.minutes }}</p>
                        </div>
                        <p v-if="!meetings?.length" class="py-6 text-center text-muted-foreground">{{ t('common.no_data') }}</p>
                    </CardContent>
                </Card>
            </template>

            <!-- Risks -->
            <template v-else-if="tab === 'risks'">
                <Card v-if="project.open && can('construction.planning.add_risk')">
                    <CardContent class="grid gap-3 pt-6 sm:grid-cols-3">
                        <FormField :label="t('ctl.description')" class="sm:col-span-3"><Input v-model="riskForm.description" /></FormField>
                        <FormField :label="t('ctl.probability')"><Input type="number" min="1" max="5" v-model="riskForm.probability" /></FormField>
                        <FormField :label="t('ctl.impact')"><Input type="number" min="1" max="5" v-model="riskForm.impact" /></FormField>
                        <FormField :label="t('ctl.mitigation')"><Input v-model="riskForm.mitigation" /></FormField>
                        <div class="flex items-end"><Button v-if="can('construction.planning.add_risk')" :disabled="riskForm.processing" @click="saveRisk">{{ t('ctl.add_risk') }}</Button></div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('ctl.description') }}</th><th class="px-4 py-2 text-right">{{ t('ctl.score') }}</th>
                                <th class="px-4 py-2">{{ t('ctl.status') }}</th><th class="px-4 py-2"></th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="r in risks" :key="r.id" class="border-b last:border-0">
                                    <td class="px-4 py-2">{{ r.description }}<div class="text-xs text-muted-foreground">P{{ r.probability }} × I{{ r.impact }}</div></td>
                                    <td class="px-4 py-2 text-right font-medium" :class="r.score >= 15 ? 'text-red-600' : r.score >= 8 ? 'text-amber-600' : ''">{{ r.score }}</td>
                                    <td class="px-4 py-2">{{ t(`ctl.risk_status.${r.status}`) }}</td>
                                    <td class="px-4 py-2 text-right"><Button v-if="project.open && r.status === 'open' && can('construction.planning.update_risk')" size="sm" variant="outline" @click="closeRisk(r.id)">{{ t('ctl.close') }}</Button></td>
                                </tr>
                                <tr v-if="!risks?.length"><td colspan="4" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <!-- Funding -->
            <template v-else-if="tab === 'funding'">
                <Card v-if="project.open && can('construction.planning.add_funding')">
                    <CardContent class="grid gap-3 pt-6 sm:grid-cols-3">
                        <FormField :label="t('ctl.source_type')"><FormSelect v-model="fundForm.source_type"><option v-for="x in types" :key="x" :value="x">{{ t(`ctl.fund_types.${x}`) }}</option></FormSelect></FormField>
                        <FormField :label="t('ctl.name')"><Input v-model="fundForm.name" /></FormField>
                        <FormField :label="t('ctl.amount')"><Input type="number" v-model="fundForm.amount" /></FormField>
                        <FormField :label="t('ctl.received')"><Input type="number" v-model="fundForm.received" /></FormField>
                        <FormField v-if="fundForm.source_type === 'loan'" :label="t('ctl.interest')"><Input type="number" v-model="fundForm.interest_rate" /></FormField>
                        <div class="flex items-end"><Button v-if="can('construction.planning.add_funding')" :disabled="fundForm.processing" @click="saveFund">{{ t('ctl.add_funding') }}</Button></div>
                    </CardContent>
                </Card>
                <p class="text-sm">{{ t('ctl.funding_gap') }}: <span class="font-medium" :class="snapshot.funding_gap ? 'text-red-600' : ''">{{ money(snapshot.funding_gap) }}</span></p>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('ctl.source_type') }}</th><th class="px-4 py-2">{{ t('ctl.name') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('ctl.amount') }}</th><th class="px-4 py-2 text-right">{{ t('ctl.received') }}</th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="s in sources" :key="s.id" class="border-b last:border-0">
                                    <td class="px-4 py-2">{{ t(`ctl.fund_types.${s.source_type}`) }}</td>
                                    <td class="px-4 py-2">{{ s.name || '—' }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(s.amount) }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(s.received) }}</td>
                                </tr>
                                <tr v-if="!sources?.length"><td colspan="4" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <!-- Cashflow -->
            <template v-else-if="tab === 'cashflow'">
                <Card v-if="project.open && can('construction.planning.save_cashflow')">
                    <CardContent class="grid gap-3 pt-6 sm:grid-cols-3">
                        <FormField :label="t('ctl.month')"><Input type="month" v-model="cfForm.month" /></FormField>
                        <FormField :label="t('ctl.planned_out')"><Input type="number" v-model="cfForm.planned_outflow" /></FormField>
                        <FormField :label="t('ctl.planned_in')"><Input type="number" v-model="cfForm.planned_inflow" /></FormField>
                        <div class="flex gap-2"><Button v-if="can('construction.planning.save_cashflow')" :disabled="cfForm.processing" @click="saveCf">{{ t('common.save') }}</Button><Button variant="outline" :disabled="cfForm.processing" @click="refreshCf">{{ t('ctl.refresh_actual') }}</Button></div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('ctl.month') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('ctl.planned_out') }}</th><th class="px-4 py-2 text-right">{{ t('ctl.planned_in') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('ctl.actual_out') }}</th><th class="px-4 py-2 text-right">{{ t('ctl.net') }}</th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="r in rows" :key="r.id" class="border-b last:border-0">
                                    <td class="px-4 py-2">{{ r.month }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(r.planned_outflow) }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(r.planned_inflow) }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(r.actual_outflow) }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(r.net_planned) }}</td>
                                </tr>
                                <tr v-if="!rows?.length"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <!-- Match -->
            <template v-else-if="tab === 'match'">
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">PO</th><th class="px-4 py-2">{{ t('ctl.vendor') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('ctl.ordered') }}</th><th class="px-4 py-2 text-right">{{ t('ctl.received') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('ctl.billed') }}</th><th class="px-4 py-2">{{ t('ctl.match') }}</th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="r in rows" :key="r.po_id" class="border-b last:border-0">
                                    <td class="px-4 py-2">{{ r.po_no }}</td>
                                    <td class="px-4 py-2">{{ r.vendor }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(r.ordered) }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(r.received) }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(r.billed) }}</td>
                                    <td class="px-4 py-2" :class="r.ok ? 'text-green-700' : 'text-red-600'">{{ r.ok ? t('ctl.ok') : t('ctl.mismatch') }}</td>
                                </tr>
                                <tr v-if="!rows?.length"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <!-- Wastage -->
            <template v-else-if="tab === 'wastage'">
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('ctl.item') }}</th><th class="px-4 py-2 text-right">{{ t('ctl.boq_qty') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('ctl.issued') }}</th><th class="px-4 py-2 text-right">{{ t('ctl.waste') }}</th><th class="px-4 py-2 text-right">%</th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="(r, i) in rows" :key="i" class="border-b last:border-0">
                                    <td class="px-4 py-2">{{ r.item }}</td>
                                    <td class="px-4 py-2 text-right">{{ r.boq_qty }} {{ r.unit }}</td>
                                    <td class="px-4 py-2 text-right">{{ r.issued }}</td>
                                    <td class="px-4 py-2 text-right" :class="r.waste ? 'text-amber-600' : ''">{{ r.waste }}</td>
                                    <td class="px-4 py-2 text-right">{{ r.waste_pct }}%</td>
                                </tr>
                                <tr v-if="!rows?.length"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <!-- EVM -->
            <template v-else-if="tab === 'evm' && evm">
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">BAC</div><div class="text-2xl font-semibold">{{ money(evm.bac) }}</div></CardContent></Card>
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">EV</div><div class="text-2xl font-semibold">{{ money(evm.ev) }}</div></CardContent></Card>
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">AC</div><div class="text-2xl font-semibold">{{ money(evm.ac) }}</div></CardContent></Card>
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">PV</div><div class="text-2xl font-semibold">{{ money(evm.pv) }}</div></CardContent></Card>
                </div>
                <div class="grid gap-3 sm:grid-cols-3">
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">CPI</div><div class="text-2xl font-semibold" :class="evm.cpi != null && evm.cpi < 1 ? 'text-red-600' : 'text-green-700'">{{ evm.cpi ?? '—' }}</div></CardContent></Card>
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">SPI</div><div class="text-2xl font-semibold" :class="evm.spi != null && evm.spi < 1 ? 'text-amber-600' : ''">{{ evm.spi ?? '—' }}</div></CardContent></Card>
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">EAC</div><div class="text-2xl font-semibold">{{ evm.eac != null ? money(evm.eac) : '—' }}</div></CardContent></Card>
                </div>
                <p class="text-sm text-muted-foreground">{{ t('ctl.progress') }}: {{ evm.progress }}% · {{ t('ctl.planned') }}: {{ evm.planned != null ? evm.planned + '%' : '—' }}</p>
            </template>
        </div>
    </AppLayout>
</template>
