<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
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

const props = defineProps<{
    rates: Record<string, any>[];
    buildings: { id: number; name: string }[];
    seesAll: boolean;
    types: string[];
    modes: string[];
    today: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.meters'), href: '/rental/meters' },
    { title: t('meters.rates'), href: '#' },
]);

type Slab = { up_to: number | string | null; rate: number | string };
const editingId = ref<number | null>(null);

const blank = () => ({
    building_id: (props.seesAll || props.buildings.length !== 1 ? '' : props.buildings[0].id) as number | string,
    type: 'electricity',
    mode: 'flat',
    rate: '' as number | string,
    slabs: [{ up_to: 75, rate: '' }, { up_to: 200, rate: '' }, { up_to: '', rate: '' }] as Slab[],
    service_charge: 0 as number | string,
    min_charge: 0 as number | string,
    vat_pct: 0 as number | string,
    effective_from: props.today,
    is_active: true,
});
const form = useForm(blank());

const edit = (r: Record<string, any>) => {
    editingId.value = r.id;
    form.defaults({
        building_id: r.building_id ?? '',
        type: r.type,
        mode: r.mode,
        rate: r.mode === 'flat' ? Number(r.rate) : '',
        slabs: r.slabs?.length ? r.slabs.map((s: Slab) => ({ up_to: s.up_to ?? '', rate: s.rate })) : blank().slabs,
        service_charge: Number(r.service_charge),
        min_charge: Number(r.min_charge),
        vat_pct: Number(r.vat_pct),
        effective_from: r.effective_from,
        is_active: r.is_active,
    }).reset();
    window.scrollTo({ top: 0, behavior: 'smooth' });
};
const reset = () => {
    editingId.value = null;
    form.defaults(blank()).reset();
};

const addSlab = () => form.slabs.push({ up_to: '', rate: '' });
const removeSlab = (i: number) => form.slabs.splice(i, 1);

const submit = () => {
    const opts = { preserveScroll: true, onSuccess: reset };
    editingId.value ? form.put(route('rental.meters.rates.update', editingId.value), opts) : form.post(route('rental.meters.rates.store'), opts);
};
const remove = (id: number) => confirm(t('common.confirm_delete')) && router.delete(route('rental.meters.rates.destroy', id), { preserveScroll: true });

const money = (v: string | number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 4 });
const describe = (r: Record<string, any>) =>
    r.mode === 'slab'
        ? (r.slabs ?? []).map((s: Slab) => `${s.up_to === null ? t('meters.above') : '≤ ' + s.up_to}: ${money(s.rate)}`).join(' · ')
        : `${money(r.rate)} / ${t('meters.per_unit')}`;
const slabError = computed(() => Object.entries(form.errors).find(([k]) => k.startsWith('slabs'))?.[1]);
</script>

<template>
    <Head :title="t('meters.rates')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('meters.rates') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('meters.rates_hint') }}</p>
                </div>
                <Button as-child variant="outline"><Link :href="route('rental.meters.index')">{{ t('meters.sheet') }}</Link></Button>
            </div>

            <Card>
                <CardHeader><CardTitle>{{ editingId ? t('common.edit') : t('meters.add_rate') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-3" @submit.prevent="submit">
                        <FormField :label="t('units.building')" for="r_building" :error="form.errors.building_id">
                            <FormSelect id="r_building" v-model="form.building_id" :placeholder="seesAll ? t('common.all_buildings') : t('common.select')">
                                <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('meters.type')" for="r_type" :error="form.errors.type">
                            <FormSelect id="r_type" v-model="form.type"><option v-for="x in types" :key="x" :value="x">{{ t(`enums.meter_type.${x}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('meters.mode')" for="r_mode" :error="form.errors.mode">
                            <FormSelect id="r_mode" v-model="form.mode"><option v-for="x in modes" :key="x" :value="x">{{ t(`enums.tariff_mode.${x}`) }}</option></FormSelect>
                        </FormField>

                        <FormField v-if="form.mode === 'flat'" :label="t('meters.rate_per_unit')" for="r_rate" :error="form.errors.rate">
                            <Input id="r_rate" type="number" step="0.0001" min="0" v-model="form.rate" required />
                        </FormField>
                        <div v-else class="flex flex-col gap-2 md:col-span-3">
                            <div class="text-sm font-medium">{{ t('meters.bands') }}</div>
                            <div v-for="(s, i) in form.slabs" :key="i" class="flex flex-wrap items-end gap-2">
                                <label class="flex flex-col gap-1 text-sm">{{ t('meters.up_to') }}
                                    <Input type="number" step="any" min="0" v-model="s.up_to" :placeholder="t('meters.open_ended')" class="w-36" />
                                </label>
                                <label class="flex flex-col gap-1 text-sm">{{ t('meters.rate_per_unit') }}
                                    <Input type="number" step="0.0001" min="0" v-model="s.rate" required class="w-36" />
                                </label>
                                <Button v-if="form.slabs.length > 1" type="button" size="sm" variant="ghost" @click="removeSlab(i)">{{ t('common.delete') }}</Button>
                            </div>
                            <div><Button type="button" size="sm" variant="outline" @click="addSlab">{{ t('meters.add_band') }}</Button></div>
                            <p v-if="slabError" class="text-sm text-red-600">{{ slabError }}</p>
                        </div>

                        <FormField :label="t('meters.service_charge')" for="r_sc" :error="form.errors.service_charge"><Input id="r_sc" type="number" step="0.01" min="0" v-model="form.service_charge" required /></FormField>
                        <FormField :label="t('meters.min_charge')" for="r_min" :error="form.errors.min_charge"><Input id="r_min" type="number" step="0.01" min="0" v-model="form.min_charge" required /></FormField>
                        <FormField label="VAT %" for="r_vat" :error="form.errors.vat_pct"><Input id="r_vat" type="number" step="0.01" min="0" max="100" v-model="form.vat_pct" required /></FormField>
                        <FormField :label="t('meters.effective_from')" for="r_from" :error="form.errors.effective_from"><Input id="r_from" type="date" v-model="form.effective_from" required /></FormField>
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.is_active" /> {{ t('common.active') }}</label>

                        <div class="flex gap-2 md:col-span-3">
                            <Button v-if="editingId ? can('rental.meters.edit_rate') : can('rental.meters.add_rate')" type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                            <Button v-if="editingId" type="button" variant="ghost" @click="reset">{{ t('common.cancel') }}</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('meters.type') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('meters.tariff') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('meters.extras') }}</th>
                                <th class="px-4 py-2">{{ t('meters.effective_from') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in rates" :key="r.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'opacity-60': !r.is_active }">
                                <td class="px-4 py-2 font-medium">{{ t(`enums.meter_type.${r.type}`) }}</td>
                                <td class="px-4 py-2">{{ r.building ?? t('common.all_buildings') }}</td>
                                <td class="px-4 py-2">{{ describe(r) }}</td>
                                <td class="px-4 py-2 text-right text-xs text-muted-foreground">
                                    <div v-if="Number(r.service_charge)">{{ t('meters.service_charge') }}: {{ money(r.service_charge) }}</div>
                                    <div v-if="Number(r.min_charge)">{{ t('meters.min_charge') }}: {{ money(r.min_charge) }}</div>
                                    <div v-if="Number(r.vat_pct)">VAT {{ money(r.vat_pct) }}%</div>
                                </td>
                                <td class="px-4 py-2">{{ r.effective_from }}</td>
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs" :class="r.is_active ? 'bg-green-100 text-green-800' : 'bg-muted text-muted-foreground'">{{ r.is_active ? t('common.active') : t('common.inactive') }}</span></td>
                                <td class="whitespace-nowrap px-4 py-2 text-right">
                                    <Button v-if="can('rental.meters.edit_rate')" size="sm" variant="ghost" @click="edit(r)">{{ t('common.edit') }}</Button>
                                    <Button v-if="can('rental.meters.delete_rate')" size="sm" variant="ghost" @click="remove(r.id)">{{ t('common.delete') }}</Button>
                                </td>
                            </tr>
                            <tr v-if="rates.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
