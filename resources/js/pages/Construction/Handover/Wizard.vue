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
import { computed, reactive } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    project: { id: number; code: string; name: string; status: string; floors_planned?: number; basements?: number; units_planned?: number };
    ready: {
        ready: boolean;
        checks: { key: string; ok: boolean; label: string }[];
        snag: {
            total: number;
            closed: number;
            percent: number;
            open?: { id: number; unit: string; area: string | null; description: string; status: string; due: string | null }[];
            by_unit?: { unit: string; total: number; closed: number; percent: number }[];
        };
        construction_cost: number;
        wip_balance: number;
        floors_planned: number;
        units_planned: number;
        floors_exist: number;
        units_exist: number;
        dlp_months_default: number;
        asset_categories: string[];
        vendors: { id: number; name: string }[];
    };
    log: null | {
        handed_over_at: string; construction_cost: number; dlp_ends_on: string;
        floors_created: number; units_created: number; assets_created: number;
        meters_created: boolean; checklist_applied: boolean; journal_entry_id: number | null;
    };
    roi: null | { investment: number; income_ytd: number; avg_monthly: number; payback_months: number | null; dlp_ends_on: string | null };
    canPerform: boolean;
    today: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('ho.title'), href: '/construction/handover' },
    { title: props.project.name, href: '#' },
]);
const money = (v: number | string | null | undefined) => Number(v ?? 0).toLocaleString(undefined, { maximumFractionDigits: 0 });

const assetRows = reactive<{ name: string; category: string; warranty_until: string; location: string }[]>([
    { name: 'Lift', category: 'lift', warranty_until: '', location: 'Lobby' },
    { name: 'Generator', category: 'generator', warranty_until: '', location: 'Basement' },
    { name: 'Water pump', category: 'pump', warranty_until: '', location: 'Pump room' },
]);
const addAsset = () => assetRows.push({ name: '', category: 'other', warranty_until: '', location: '' });

const form = useForm({
    confirm: false,
    dlp_months: props.ready.dlp_months_default || 12,
    dlp_vendor_id: '' as string | number,
    create_floors_units: true,
    create_meters: true,
    apply_checklist: true,
    notes: '',
    assets: [] as typeof assetRows,
});

const submit = () => {
    form.assets = assetRows.filter((a) => a.name.trim());
    form.post(route('construction.projects.handover.store', props.project.id), { preserveScroll: true });
};
</script>

<template>
    <Head :title="`${t('ho.title')} - ${project.name}`" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ project.name }}</h1>
                <p class="text-sm text-muted-foreground">{{ project.code }} · {{ t('ho.title') }}</p>
            </div>

            <Card v-if="log">
                <CardContent class="space-y-2 p-4 text-sm">
                    <p class="font-medium text-green-700">{{ t('ho.done_at') }}: {{ log.handed_over_at }}</p>
                    <div class="grid gap-2 sm:grid-cols-3">
                        <div>{{ t('ho.cost') }}: {{ money(log.construction_cost) }}</div>
                        <div>{{ t('ho.dlp') }}: {{ log.dlp_ends_on }}</div>
                        <div>{{ t('ho.created') }}: {{ log.floors_created }} {{ t('ho.floors') }}, {{ log.units_created }} {{ t('ho.units') }}, {{ log.assets_created }} {{ t('ho.assets') }}</div>
                    </div>
                    <div v-if="roi" class="mt-2 grid gap-2 border-t pt-3 sm:grid-cols-4">
                        <div>{{ t('ho.investment') }}: <span class="font-medium">{{ money(roi.investment) }}</span></div>
                        <div>{{ t('ho.income_ytd') }}: <span class="font-medium">{{ money(roi.income_ytd) }}</span></div>
                        <div>{{ t('ho.avg_monthly') }}: <span class="font-medium">{{ money(roi.avg_monthly) }}</span></div>
                        <div>{{ t('ho.payback') }}: <span class="font-medium">{{ roi.payback_months != null ? roi.payback_months + ' ' + t('ho.months') : '—' }}</span></div>
                    </div>
                </CardContent>
            </Card>

            <template v-else>
                <Card>
                    <CardContent class="space-y-2 p-4">
                        <p class="text-sm font-medium">{{ t('ho.checklist') }}</p>
                        <ul class="space-y-1 text-sm">
                            <li v-for="c in ready.checks" :key="c.key" :class="c.ok ? 'text-green-700' : 'text-amber-700'">
                                {{ c.ok ? '✓' : '○' }} {{ t(`ho.check.${c.key}`, c.label) }}
                            </li>
                        </ul>
                        <p class="text-sm text-muted-foreground">{{ t('ho.snags') }}: {{ ready.snag.closed }}/{{ ready.snag.total }} ({{ ready.snag.percent }}%)</p>
                        <p class="text-sm">{{ t('ho.cost') }}: {{ money(ready.construction_cost) }} · WIP: {{ money(ready.wip_balance) }}</p>
                        <p class="text-sm text-muted-foreground">{{ t('ho.plan') }}: {{ ready.floors_planned }} {{ t('ho.floors') }}, {{ ready.units_planned }} {{ t('ho.units') }}</p>
                    </CardContent>
                </Card>

                <Card v-if="(ready.snag.open?.length ?? 0) > 0">
                    <CardContent class="space-y-3 p-4">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p class="text-sm font-medium text-amber-800">{{ t('ho.snag_gate_title') }}</p>
                                <p class="text-sm text-muted-foreground">{{ t('ho.snag_gate_hint') }}</p>
                            </div>
                            <Button as-child size="sm" variant="outline">
                                <Link :href="route('construction.projects.quality', { project: project.id, tab: 'snags' })">{{ t('ho.open_snags') }}</Link>
                            </Button>
                        </div>
                        <ul class="space-y-1 text-sm">
                            <li v-for="s in ready.snag.open" :key="s.id" class="flex flex-wrap gap-x-2 border-b py-1 last:border-0">
                                <span class="font-medium">{{ s.unit }}</span>
                                <span class="text-muted-foreground">{{ s.status }}</span>
                                <span>{{ s.description }}</span>
                                <span v-if="s.due" class="text-xs text-muted-foreground">{{ s.due }}</span>
                            </li>
                        </ul>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent class="space-y-4 p-4">
                        <div class="grid gap-3 sm:grid-cols-3">
                            <FormField :label="t('ho.dlp_months')"><Input type="number" min="1" max="120" v-model="form.dlp_months" /></FormField>
                            <FormField :label="t('ho.dlp_vendor')">
                                <FormSelect v-model="form.dlp_vendor_id">
                                    <option value="">—</option>
                                    <option v-for="v in ready.vendors" :key="v.id" :value="v.id">{{ v.name }}</option>
                                </FormSelect>
                            </FormField>
                            <FormField :label="t('ho.notes')"><Input v-model="form.notes" /></FormField>
                        </div>
                        <div class="flex flex-wrap gap-4 text-sm">
                            <label class="flex items-center gap-2"><Checkbox v-model:checked="form.create_floors_units" /> {{ t('ho.create_units') }}</label>
                            <label class="flex items-center gap-2"><Checkbox v-model:checked="form.create_meters" /> {{ t('ho.create_meters') }}</label>
                            <label class="flex items-center gap-2"><Checkbox v-model:checked="form.apply_checklist" /> {{ t('ho.apply_checklist') }}</label>
                        </div>

                        <div>
                            <div class="mb-2 flex items-center justify-between">
                                <p class="text-sm font-medium">{{ t('ho.assets') }}</p>
                                <Button type="button" size="sm" variant="outline" @click="addAsset">{{ t('ho.add_asset') }}</Button>
                            </div>
                            <div v-for="(a, i) in assetRows" :key="i" class="mb-2 grid gap-2 sm:grid-cols-4">
                                <Input v-model="a.name" :placeholder="t('ho.asset_name')" />
                                <FormSelect v-model="a.category"><option v-for="c in ready.asset_categories" :key="c" :value="c">{{ c }}</option></FormSelect>
                                <Input type="date" v-model="a.warranty_until" :placeholder="t('ho.warranty')" />
                                <Input v-model="a.location" :placeholder="t('ho.location')" />
                            </div>
                        </div>

                        <label class="flex items-center gap-2 text-sm font-medium">
                            <Checkbox v-model:checked="form.confirm" /> {{ t('ho.confirm') }}
                        </label>
                        <div v-if="form.errors.confirm || form.errors.snags || form.errors.status || form.errors.project" class="text-sm text-red-600">
                            {{ form.errors.confirm || form.errors.snags || form.errors.status || form.errors.project }}
                        </div>
                        <Button :disabled="!canPerform || form.processing || !form.confirm || (ready.snag.open?.length ?? 0) > 0" @click="submit">{{ t('ho.perform') }}</Button>
                        <p v-if="!canPerform || (ready.snag.open?.length ?? 0) > 0" class="text-sm text-muted-foreground">{{ t('ho.not_ready') }}</p>
                    </CardContent>
                </Card>
            </template>
        </div>
    </AppLayout>
</template>
