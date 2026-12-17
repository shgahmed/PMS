<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface UnitOpt {
    id: number;
    building_id: number;
    unit_no: string;
    floor: string | null;
    base_rent: string;
    service_charge: string;
}

const props = defineProps<{
    buildings: { id: number; name: string }[];
    units: UnitOpt[];
    tenants: { id: number; name: string; phone: string }[];
    renewing: Record<string, any> | null;
    options: { adjust_rules: string[]; late_fee_types: string[] };
    today: string;
}>();

const { t } = useI18n();
const r = props.renewing;

const form = useForm({
    parent_lease_id: (r?.id ?? '') as number | string,
    building_id: '' as number | string, // UI helper only (not validated server-side)
    unit_id: '' as number | string,
    tenant_id: '' as number | string,
    start_date: r?.start_date ?? props.today,
    end_date: r?.end_date ?? '',
    rent: r?.rent ?? '',
    service_charge: r?.service_charge ?? '0',
    advance_amount: '0',
    advance_received: false,
    advance_adjust_rule: r?.advance_adjust_rule ?? 'refund_on_exit',
    increment_pct: r?.increment_pct ?? '0',
    increment_cycle_months: r?.increment_cycle_months ?? 12,
    due_day: r?.due_day ?? 5,
    grace_days: r?.grace_days ?? 0,
    notice_period_days: r?.notice_period_days ?? 60,
    late_fee_type: r?.late_fee_rule?.type ?? '',
    late_fee_value: r?.late_fee_rule?.value ?? '',
    status: 'active',
});

const unitsOfBuilding = computed(() => props.units.filter((u) => u.building_id === Number(form.building_id)));

watch(
    () => form.building_id,
    () => (form.unit_id = ''),
);

// Pre-fill rent from the chosen unit.
watch(
    () => form.unit_id,
    (id) => {
        const u = props.units.find((x) => x.id === Number(id));
        if (u && !r) {
            form.rent = u.base_rent;
            form.service_charge = u.service_charge;
        }
    },
);

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.leases'), href: '/rental/leases' },
    { title: r ? t('leases.renew') : t('leases.add'), href: '#' },
]);

const submit = () =>
    form
        .transform((d) => {
            const { building_id, ...rest } = d;
            return { ...rest, parent_lease_id: rest.parent_lease_id || null, late_fee_type: rest.late_fee_type || null };
        })
        .post(route('rental.leases.store'));

const err = (key: string) => (form.errors as Record<string, string>)[key];
</script>

<template>
    <Head :title="r ? t('leases.renew') : t('leases.add')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ r ? t('leases.renew') + ' — ' + r.lease_no : t('leases.add') }}</h1>

            <Card>
                <CardHeader><CardTitle>{{ t('leases.section_parties') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <template v-if="r">
                        <p class="text-sm md:col-span-3">{{ t('leases.tenant') }}: <b>{{ r.tenant_name }}</b> · {{ t('units.unit_no') }}: <b>{{ r.unit_label }}</b></p>
                        <p v-if="err('parent_lease_id')" class="text-sm text-red-600 md:col-span-3">{{ err('parent_lease_id') }}</p>
                    </template>
                    <template v-else>
                        <FormField :label="t('units.building')" for="building_id">
                            <FormSelect id="building_id" v-model="form.building_id" :placeholder="t('common.select')">
                                <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('units.unit_no')" for="unit_id" :error="form.errors.unit_id">
                            <FormSelect id="unit_id" v-model="form.unit_id" :placeholder="t('common.select')" :disabled="!form.building_id">
                                <option v-for="u in unitsOfBuilding" :key="u.id" :value="u.id">{{ u.unit_no }} ({{ u.floor }})</option>
                            </FormSelect>
                            <p v-if="form.building_id && unitsOfBuilding.length === 0" class="text-xs text-muted-foreground">{{ t('leases.no_vacant') }}</p>
                        </FormField>
                        <FormField :label="t('leases.tenant')" for="tenant_id" :error="form.errors.tenant_id">
                            <FormSelect id="tenant_id" v-model="form.tenant_id" :placeholder="t('common.select')">
                                <option v-for="x in tenants" :key="x.id" :value="x.id">{{ x.name }} — {{ x.phone }}</option>
                            </FormSelect>
                        </FormField>
                    </template>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle>{{ t('leases.section_terms') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <FormField :label="t('leases.start_date')" for="start_date" :error="form.errors.start_date"><Input id="start_date" type="date" v-model="form.start_date" required /></FormField>
                    <FormField :label="t('leases.end_date')" for="end_date" :error="form.errors.end_date"><Input id="end_date" type="date" v-model="form.end_date" required /></FormField>
                    <FormField :label="t('leases.notice_days')" for="notice" :error="form.errors.notice_period_days"><Input id="notice" type="number" min="0" v-model="form.notice_period_days" required /></FormField>
                    <FormField :label="t('leases.rent')" for="rent" :error="form.errors.rent"><Input id="rent" type="number" step="0.01" min="0" v-model="form.rent" required /></FormField>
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
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle>{{ t('leases.section_advance') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <FormField :label="t('leases.advance_amount')" for="adv" :error="form.errors.advance_amount"><Input id="adv" type="number" step="0.01" min="0" v-model="form.advance_amount" required /></FormField>
                    <FormField :label="t('leases.advance_rule')" for="rule" :error="form.errors.advance_adjust_rule">
                        <FormSelect id="rule" v-model="form.advance_adjust_rule">
                            <option v-for="o in options.adjust_rules" :key="o" :value="o">{{ t(`enums.adjust_rule.${o}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <label class="flex items-center gap-2 self-end pb-2 text-sm">
                        <input type="checkbox" v-model="form.advance_received" />
                        {{ t('leases.advance_received') }}
                    </label>
                    <p v-if="r" class="text-xs text-muted-foreground md:col-span-3">{{ t('leases.carry_hint') }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-3">
                    <FormField :label="t('common.status')" for="status" :error="form.errors.status">
                        <FormSelect id="status" v-model="form.status">
                            <option value="active">{{ t('enums.lease_status.active') }}</option>
                            <option value="draft">{{ t('enums.lease_status.draft') }}</option>
                        </FormSelect>
                    </FormField>
                    <p v-if="form.status === 'draft'" class="self-end pb-2 text-xs text-muted-foreground md:col-span-2">{{ t('leases.draft_hint') }}</p>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button as-child variant="outline"><Link :href="route('rental.leases.index')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>
