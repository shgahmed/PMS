<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import Pagination from '@/components/Pagination.vue';
import StaffTabs from '@/components/staff/StaffTabs.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    code: string;
    name: string;
    phone: string | null;
    designation: string;
    building: string | null;
    joined_on: string;
    left_on: string | null;
    is_active: boolean;
    salary: number | null;
    salary_type: string | null;
    advance_due: number | null;
}

const props = defineProps<{
    staff: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    buildings: { id: number; name: string }[];
    designations: string[];
    filters: { building_id?: string; status?: string; designation?: string; search?: string };
    canPay: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.staff'), href: '/staff' },
]);

const f = reactive({
    search: props.filters.search ?? '',
    building_id: props.filters.building_id ?? '',
    designation: props.filters.designation ?? '',
    status: props.filters.status ?? '',
});
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.staff.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
const remove = (id: number) => confirm(t('common.confirm_delete')) && router.delete(route('core.staff.destroy', id), { preserveScroll: true });
</script>

<template>
    <Head :title="t('nav.core.staff')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex items-center justify-between">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.staff') }} <span class="text-sm text-muted-foreground">({{ staff.total }})</span></h1>
                <Button v-if="can('core.staff.add')" as-child><Link :href="route('core.staff.create')">{{ t('staff.add') }}</Link></Button>
            </div>
            <StaffTabs active="staff" />

            <div class="grid gap-3 md:grid-cols-4">
                <Input v-model="f.search" :placeholder="t('staff.search')" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')"><option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option></FormSelect>
                <FormSelect v-model="f.designation" :placeholder="t('staff.all_designations')"><option v-for="d in designations" :key="d" :value="d">{{ t(`enums.designation.${d}`) }}</option></FormSelect>
                <FormSelect v-model="f.status" :placeholder="t('staff.current')"><option value="left">{{ t('staff.left') }}</option></FormSelect>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('common.name') }}</th>
                                <th class="px-4 py-2">{{ t('staff.designation') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('common.phone') }}</th>
                                <th class="px-4 py-2">{{ t('staff.joined_on') }}</th>
                                <th v-if="canPay" class="px-4 py-2 text-right">{{ t('staff.salary') }}</th>
                                <th v-if="canPay" class="px-4 py-2 text-right">{{ t('staff.advance_due') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in staff.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'text-muted-foreground': !r.is_active }">
                                <td class="px-4 py-2"><div class="font-medium">{{ r.name }}</div><div class="text-xs text-muted-foreground">{{ r.code }}</div></td>
                                <td class="px-4 py-2">{{ t(`enums.designation.${r.designation}`) }}</td>
                                <td class="px-4 py-2">{{ r.building ?? t('inventory.head_office') }}</td>
                                <td class="px-4 py-2">{{ r.phone }}</td>
                                <td class="px-4 py-2">{{ r.joined_on }}<div v-if="r.left_on" class="text-xs text-red-600">{{ t('staff.left') }}: {{ r.left_on }}</div></td>
                                <td v-if="canPay" class="px-4 py-2 text-right">{{ money(r.salary ?? 0) }}<span class="text-xs text-muted-foreground"> / {{ r.salary_type === 'daily' ? t('staff.per_day') : t('staff.per_month') }}</span></td>
                                <td v-if="canPay" class="px-4 py-2 text-right" :class="(r.advance_due ?? 0) > 0 ? 'text-amber-700' : 'text-muted-foreground'">{{ (r.advance_due ?? 0) > 0 ? money(r.advance_due ?? 0) : '' }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right">
                                    <Button v-if="can('core.staff.edit')" as-child size="sm" variant="outline"><Link :href="route('core.staff.edit', r.id)">{{ t('common.edit') }}</Link></Button>
                                    <Button v-if="can('core.staff.delete')" size="sm" variant="ghost" @click="remove(r.id)">{{ t('common.delete') }}</Button>
                                </td>
                            </tr>
                            <tr v-if="staff.data.length === 0"><td colspan="8" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="staff.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
