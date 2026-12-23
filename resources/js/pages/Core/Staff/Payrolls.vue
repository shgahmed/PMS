<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import MonthPicker from '@/components/MonthPicker.vue';
import Pagination from '@/components/Pagination.vue';
import StaffTabs from '@/components/staff/StaffTabs.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    month: string;
    building: string | null;
    status: string;
    lines: number;
    net: number;
    paid: number;
}

const props = defineProps<{
    sheets: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    buildings: { id: number; name: string }[];
    canHeadOffice: boolean;
    month: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.staff'), href: '/staff' },
    { title: t('staff.payroll'), href: '#' },
]);

const form = useForm({
    month: props.month,
    building_id: (props.canHeadOffice || props.buildings.length !== 1 ? '' : props.buildings[0].id) as number | string,
});
const submit = () => form.post(route('core.staff.payroll.store'));

const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
const badge: Record<string, string> = { draft: 'bg-amber-100 text-amber-800', final: 'bg-blue-100 text-blue-800', paid: 'bg-green-100 text-green-800' };
</script>

<template>
    <Head :title="t('staff.payroll')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('nav.core.staff') }}</h1>
            <StaffTabs active="payroll" />

            <Card>
                <CardHeader><CardTitle>{{ t('staff.new_sheet') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid items-end gap-3 md:grid-cols-4" @submit.prevent="submit">
                        <FormField :label="t('staff.month')" for="p_month" :error="form.errors.month"><MonthPicker v-model="form.month" :max="month" /></FormField>
                        <FormField :label="t('units.building')" for="p_building" :error="form.errors.building_id">
                            <FormSelect id="p_building" v-model="form.building_id" :placeholder="canHeadOffice ? t('inventory.head_office') : t('common.select')">
                                <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </FormSelect>
                        </FormField>
                        <div><Button v-if="can('core.payroll.create')" type="submit" :disabled="form.processing">{{ t('staff.make_sheet') }}</Button></div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('staff.month') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('staff.people') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('staff.net') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('staff.paid') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in sheets.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-medium">{{ r.month }}</td>
                                <td class="px-4 py-2">{{ r.building ?? t('inventory.head_office') }}</td>
                                <td class="px-4 py-2 text-right">{{ r.lines }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.net) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.paid) }}</td>
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs" :class="badge[r.status]">{{ t(`enums.payroll_status.${r.status}`) }}</span></td>
                                <td class="px-4 py-2 text-right"><Button as-child size="sm" variant="ghost"><Link :href="route('core.staff.payroll.show', r.id)">{{ t('common.view') }}</Link></Button></td>
                            </tr>
                            <tr v-if="sheets.data.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="sheets.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
