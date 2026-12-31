<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import SavedRecordsList from '@/components/SavedRecordsList.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface UnitOpt {
    id: number;
    building_id: number;
    unit_no: string;
    floor: string | null;
    base_rent: string;
    service_charge: string;
}

interface SavedLease {
    id: number;
    lease_no: string;
    status: string;
    building_id: number;
    unit_id: number;
    tenant_id: number;
    start_date: string;
    end_date: string;
    rent: string;
    service_charge: string;
    advance_amount: string;
    advance_adjust_rule: string | null;
    increment_pct: string;
    increment_cycle_months: number;
    due_day: number;
    grace_days: number;
    notice_period_days: number;
    late_fee_rule: { type: string; value: number } | null;
    doc_url: string | null;
    tenant: string | null;
    phone: string | null;
    building: string | null;
    unit_no: string | null;
    editable: boolean;
    parties_editable: boolean;
}

const props = defineProps<{
    buildings: { id: number; name: string }[];
    units: UnitOpt[];
    tenants: { id: number; name: string; phone: string }[];
    renewing: Record<string, any> | null;
    options: { adjust_rules: string[]; late_fee_types: string[] };
    today: string;
    saved?: SavedLease[] | null;
}>();

const { t } = useI18n();
const { can } = usePermission();
const r = props.renewing;

// A lease picked from the list under the form is edited in that same form.
const picked = ref<SavedLease | null>(null);
const locked = computed(() => !!picked.value && !picked.value.parties_editable);
const formTop = ref<HTMLElement | null>(null);

const fields = (l: SavedLease | null = null) => {
    const s: Record<string, any> | null = l ?? r;
    return {
        parent_lease_id: (r?.id ?? '') as number | string,
        building_id: (l?.building_id ?? '') as number | string, // UI helper only (not validated server-side)
        unit_id: (l?.unit_id ?? '') as number | string,
        tenant_id: (l?.tenant_id ?? '') as number | string,
        start_date: s?.start_date ?? props.today,
        end_date: s?.end_date ?? '',
        rent: s?.rent ?? '',
        service_charge: s?.service_charge ?? '0',
        advance_amount: l?.advance_amount ?? '0',
        advance_received: false,
        advance_adjust_rule: l ? (l.advance_adjust_rule ?? '') : (r?.advance_adjust_rule ?? 'refund_on_exit'),
        increment_pct: s?.increment_pct ?? '0',
        increment_cycle_months: s?.increment_cycle_months ?? 12,
        due_day: s?.due_day ?? 5,
        grace_days: s?.grace_days ?? 0,
        notice_period_days: s?.notice_period_days ?? 60,
        late_fee_type: s?.late_fee_rule?.type ?? '',
        late_fee_value: s?.late_fee_rule?.value ?? '',
        status: l?.status ?? 'active',
        doc_url: l?.doc_url ?? '',
    };
};

const form = useForm(fields());

const unitsOfBuilding = computed(() => {
    const list = props.units.filter((u) => u.building_id === Number(form.building_id)).map((u) => ({ id: u.id, label: `${u.unit_no} (${u.floor})` }));
    const l = picked.value;
    // The unit this lease holds is not in the list of free units.
    if (l && l.building_id === Number(form.building_id) && !list.some((u) => u.id === l.unit_id)) {
        list.unshift({ id: l.unit_id, label: l.unit_no ?? '—' });
    }
    return list;
});
const tenantOptions = computed(() => {
    const l = picked.value;
    return l && !props.tenants.some((x) => x.id === l.tenant_id) ? [{ id: l.tenant_id, name: l.tenant ?? '—', phone: l.phone ?? '' }, ...props.tenants] : props.tenants;
});

let filling = false;

watch(
    () => form.building_id,
    () => {
        if (!filling) form.unit_id = '';
    },
    { flush: 'sync' },
);

// Pre-fill rent from the chosen unit.
watch(
    () => form.unit_id,
    (id) => {
        if (filling) return;
        const u = props.units.find((x) => x.id === Number(id));
        if (u && !r) {
            form.rent = u.base_rent;
            form.service_charge = u.service_charge;
        }
    },
    { flush: 'sync' },
);

const fill = (l: SavedLease | null) => {
    filling = true;
    picked.value = l;
    form.clearErrors();
    Object.assign(form, fields(l));
    filling = false;
};

const pick = async (id: number) => {
    const l = props.saved?.find((row) => row.id === id);
    if (!l) return;
    fill(l);
    await nextTick();
    formTop.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
};

// The lease being edited was deleted from the list.
watch(
    () => props.saved,
    (rows) => {
        if (picked.value && !rows?.some((row) => row.id === picked.value?.id)) fill(null);
    },
);

const savedColumns = computed(() => [
    { label: t('leases.lease_no') },
    { label: t('leases.tenant') },
    { label: `${t('units.building')} / ${t('units.unit_no')}` },
    { label: t('leases.period') },
    { label: t('leases.rent'), right: true },
    { label: t('common.status') },
]);
const savedRows = computed(() =>
    (props.saved ?? []).map((l) => ({
        id: l.id,
        cells: [
            l.lease_no,
            l.tenant,
            [l.building, l.unit_no].filter(Boolean).join(' · '),
            `${l.start_date} → ${l.end_date}`,
            Number(l.rent).toLocaleString(),
            t(`enums.lease_status.${l.status}`),
        ],
        editBlocked: l.editable ? undefined : t('saved_list.lease_finished'),
    })),
);

const title = computed(() => (picked.value ? t('saved_list.edit_lease') : r ? t('leases.renew') : t('leases.add')));
const heading = computed(() => (picked.value ? `${title.value} — ${picked.value.lease_no}` : r ? `${title.value} — ${r.lease_no}` : title.value));

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.leases'), href: '/rental/leases' },
    { title: title.value, href: '#' },
]);

const submit = () => {
    if (picked.value) {
        form.transform((d) => ({ ...d, parent_lease_id: null, late_fee_type: d.late_fee_type || null, return_to: 'create' })).put(route('rental.leases.update', picked.value.id), { onSuccess: () => fill(null) });
        return;
    }

    const stay = !!props.saved;
    form.transform((d) => ({ ...d, parent_lease_id: d.parent_lease_id || null, late_fee_type: d.late_fee_type || null, ...(stay ? { return_to: 'create' } : {}) })).post(route('rental.leases.store'), stay ? { onSuccess: () => fill(null) } : {});
};

const err = (key: string) => (form.errors as Record<string, string>)[key];
</script>

<template>
    <Head :title="title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form ref="formTop" class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <div>
                <h1 class="text-2xl font-semibold">{{ heading }}</h1>
                <p v-if="picked && picked.status !== 'draft'" class="text-sm text-muted-foreground">{{ t('saved_list.lease_edit_hint') }}</p>
            </div>

            <Card>
                <CardHeader><CardTitle>{{ t('leases.section_parties') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <template v-if="r">
                        <p class="text-sm md:col-span-3">{{ t('leases.tenant') }}: <b>{{ r.tenant_name }}</b> · {{ t('units.unit_no') }}: <b>{{ r.unit_label }}</b></p>
                        <p v-if="err('parent_lease_id')" class="text-sm text-red-600 md:col-span-3">{{ err('parent_lease_id') }}</p>
                    </template>
                    <template v-else-if="locked && picked">
                        <p class="text-sm md:col-span-3">{{ t('leases.tenant') }}: <b>{{ picked.tenant }}</b> · {{ t('units.unit_no') }}: <b>{{ picked.building }} · {{ picked.unit_no }}</b></p>
                        <p class="text-xs text-muted-foreground md:col-span-3">{{ t('saved_list.lease_locked') }}</p>
                        <p v-if="err('unit_id') || err('tenant_id')" class="text-sm text-red-600 md:col-span-3">{{ err('unit_id') || err('tenant_id') }}</p>
                    </template>
                    <template v-else>
                        <FormField :label="t('units.building')" for="building_id">
                            <FormSelect id="building_id" v-model="form.building_id" :placeholder="t('common.select')">
                                <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('units.unit_no')" for="unit_id" :error="form.errors.unit_id">
                            <FormSelect id="unit_id" v-model="form.unit_id" :placeholder="t('common.select')" :disabled="!form.building_id">
                                <option v-for="u in unitsOfBuilding" :key="u.id" :value="u.id">{{ u.label }}</option>
                            </FormSelect>
                            <p v-if="form.building_id && unitsOfBuilding.length === 0" class="text-xs text-muted-foreground">{{ t('leases.no_vacant') }}</p>
                        </FormField>
                        <FormField :label="t('leases.tenant')" for="tenant_id" :error="form.errors.tenant_id">
                            <FormSelect id="tenant_id" v-model="form.tenant_id" :placeholder="t('common.select')">
                                <option v-for="x in tenantOptions" :key="x.id" :value="x.id">{{ x.name }} — {{ x.phone }}</option>
                            </FormSelect>
                        </FormField>
                    </template>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle>{{ t('leases.section_terms') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <FormField :label="t('leases.start_date')" for="start_date" :error="form.errors.start_date"><Input id="start_date" type="date" v-model="form.start_date" :disabled="locked" required /></FormField>
                    <FormField :label="t('leases.end_date')" for="end_date" :error="form.errors.end_date"><Input id="end_date" type="date" v-model="form.end_date" required /></FormField>
                    <FormField :label="t('leases.notice_days')" for="notice" :error="form.errors.notice_period_days"><Input id="notice" type="number" min="0" v-model="form.notice_period_days" required /></FormField>
                    <FormField :label="t('leases.rent')" for="rent" :error="form.errors.rent"><Input id="rent" type="number" step="0.01" min="0" v-model="form.rent" :disabled="!!picked && !can('rental.leases.change_rent')" required /></FormField>
                    <FormField :label="t('units.service_charge')" for="sc" :error="form.errors.service_charge"><Input id="sc" type="number" step="0.01" min="0" v-model="form.service_charge" required /></FormField>
                    <FormField :label="t('leases.due_day')" for="due_day" :error="form.errors.due_day"><Input id="due_day" type="number" min="1" max="28" v-model="form.due_day" required /></FormField>
                    <FormField :label="t('leases.increment_pct')" for="inc" :error="form.errors.increment_pct"><Input id="inc" type="number" step="0.01" min="0" max="100" v-model="form.increment_pct" required /></FormField>
                    <FormField :label="t('leases.increment_cycle')" for="cycle" :error="form.errors.increment_cycle_months"><Input id="cycle" type="number" min="1" v-model="form.increment_cycle_months" required /></FormField>
                    <FormField :label="t('leases.grace_days')" for="grace" :error="form.errors.grace_days"><Input id="grace" type="number" min="0" v-model="form.grace_days" required /></FormField>
                    <FormField :label="t('leases.late_fee_type')" for="lft" :error="form.errors.late_fee_type">
                        <FormSelect id="lft" v-model="form.late_fee_type" :placeholder="t('leases.late_fee_none')">
                            <option v-for="o in options.late_fee_types" :key="o" :value="o">{{ t(`enums.late_fee.${o}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField v-if="form.late_fee_type" :label="t('leases.late_fee_value')" for="lfv" :error="form.errors.late_fee_value">
                        <Input id="lfv" type="number" step="0.01" min="0" v-model="form.late_fee_value" required />
                    </FormField>
                    <FormField v-if="picked" :label="t('leases.doc_url')" for="doc_url" :error="form.errors.doc_url"><Input id="doc_url" v-model="form.doc_url" maxlength="255" /></FormField>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle>{{ t('leases.section_advance') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <FormField :label="t('leases.advance_amount')" for="adv" :error="form.errors.advance_amount"><Input id="adv" type="number" step="0.01" min="0" v-model="form.advance_amount" required /></FormField>
                    <FormField :label="t('leases.advance_rule')" for="rule" :error="form.errors.advance_adjust_rule">
                        <FormSelect id="rule" v-model="form.advance_adjust_rule" :placeholder="picked && !picked.advance_adjust_rule ? t('common.select') : undefined">
                            <option v-for="o in options.adjust_rules" :key="o" :value="o">{{ t(`enums.adjust_rule.${o}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <label v-if="!picked" class="flex items-center gap-2 self-end pb-2 text-sm">
                        <input type="checkbox" v-model="form.advance_received" />
                        {{ t('leases.advance_received') }}
                    </label>
                    <p v-if="r" class="text-xs text-muted-foreground md:col-span-3">{{ t('leases.carry_hint') }}</p>
                    <p v-else class="text-xs text-muted-foreground md:col-span-3">{{ t('leases.advance_bill_hint') }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-3">
                    <FormField v-if="picked && picked.status !== 'draft'" :label="t('common.status')" for="status" :error="form.errors.status">
                        <Input id="status" :model-value="t(`enums.lease_status.${picked.status}`)" disabled />
                    </FormField>
                    <FormField v-else :label="t('common.status')" for="status" :error="form.errors.status">
                        <FormSelect id="status" v-model="form.status">
                            <option v-if="!picked || can('rental.leases.activate')" value="active">{{ t('enums.lease_status.active') }}</option>
                            <option value="draft">{{ t('enums.lease_status.draft') }}</option>
                        </FormSelect>
                    </FormField>
                    <p v-if="form.status === 'draft'" class="self-end pb-2 text-xs text-muted-foreground md:col-span-2">{{ t('leases.draft_hint') }}</p>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ picked ? t('common.update') : t('common.save') }}</Button>
                <Button v-if="picked" type="button" variant="outline" @click="fill(null)">{{ t('common.cancel') }}</Button>
                <Button v-else as-child variant="outline"><Link :href="route('rental.leases.index')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>

        <SavedRecordsList
            v-if="saved"
            resource="rental.leases"
            :title="t('saved_list.leases')"
            :placeholder="t('leases.search')"
            :columns="savedColumns"
            :rows="savedRows"
            :active-id="picked?.id ?? null"
            inline-edit
            @edit="pick"
        />
    </AppLayout>
</template>
