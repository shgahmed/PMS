<script setup lang="ts">
import FormSelect from '@/components/FormSelect.vue';
import { usePermission } from '@/composables/usePermission';
import ImportExportButtons from '@/components/ImportExportButtons.vue';
import Pagination from '@/components/Pagination.vue';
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
    unit_no: string;
    building: string | null;
    floor: string | null;
    category: string;
    type: string;
    business_use: string | null;
    size_sqft: string | null;
    base_rent: string;
    status: string;
}

const props = defineProps<{
    units: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: { building_id?: string; status?: string; search?: string; category?: string };
    categories: string[];
    buildings: { id: number; code: string; name: string }[];
    statuses: string[];
    canManage: boolean;
    canImport?: boolean;
    canExport?: boolean;
}>();

const { t } = useI18n();
const { can } = usePermission();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.units'), href: '/rental/units' },
]);

const f = reactive({
    building_id: props.filters.building_id ?? '',
    status: props.filters.status ?? '',
    category: props.filters.category ?? '',
    search: props.filters.search ?? '',
});

let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('rental.units.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: string) => Number(v).toLocaleString();
const remove = (id: number) => {
    if (confirm(t('common.confirm_delete'))) router.delete(route('rental.units.destroy', id), { preserveScroll: true });
};
</script>

<template>
    <Head :title="t('nav.rental.units')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex items-center justify-between">
                <h1 class="text-2xl font-semibold">{{ t('nav.rental.units') }} <span class="text-sm text-muted-foreground">({{ units.total }})</span></h1>
                <div class="flex flex-wrap gap-2">
                    <ImportExportButtons type="units" :can-import="canImport" :can-export="canExport" />
                    <Button v-if="can('rental.units.add')" as-child>
                        <Link :href="route('rental.units.create', f.building_id ? { building_id: f.building_id } : {})">{{ t('units.add') }}</Link>
                    </Button>
                </div>
            </div>

            <div class="flex flex-wrap gap-1 border-b">
                <button
                    v-for="c in ['', ...categories]"
                    :key="c"
                    type="button"
                    class="-mb-px border-b-2 px-3 py-2 text-sm"
                    :class="f.category === c ? 'border-primary font-medium' : 'border-transparent text-muted-foreground hover:text-foreground'"
                    @click="f.category = c"
                >
                    {{ c === '' ? t('category.all') : t(`enums.building_type.${c}`) }}
                </button>
            </div>

            <div class="grid gap-3 md:grid-cols-3">
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.status" :placeholder="t('common.all_statuses')">
                    <option v-for="s in statuses" :key="s" :value="s">{{ t(`enums.unit_status.${s}`) }}</option>
                </FormSelect>
                <Input v-model="f.search" :placeholder="t('units.search')" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('units.unit_no') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('units.floor') }}</th>
                                <th class="px-4 py-2">{{ t('category.label') }}</th>
                                <th class="px-4 py-2">{{ t('units.type') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('units.size') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('units.base_rent') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="u in units.data" :key="u.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-medium"><Link :href="route('rental.units.show', u.id)" class="hover:underline">{{ u.unit_no }}</Link></td>
                                <td class="px-4 py-2">{{ u.building }}</td>
                                <td class="px-4 py-2">{{ u.floor }}</td>
                                <td class="px-4 py-2">
                                    <span class="rounded px-1.5 py-0.5 text-xs" :class="{ 'bg-sky-100 text-sky-800': u.category === 'residential', 'bg-violet-100 text-violet-800': u.category === 'commercial', 'bg-teal-100 text-teal-800': u.category === 'mixed' }">{{ t(`enums.building_type.${u.category}`) }}</span>
                                </td>
                                <td class="px-4 py-2">{{ t(`enums.unit_type.${u.type}`) }}<span v-if="u.business_use" class="block text-xs text-muted-foreground">{{ u.business_use }}</span></td>
                                <td class="px-4 py-2 text-right">{{ u.size_sqft ?? '—' }}</td>
                                <td class="px-4 py-2 text-right">{{ money(u.base_rent) }}</td>
                                <td class="px-4 py-2">
                                    <span
                                        class="rounded-full px-2 py-0.5 text-xs"
                                        :class="{
                                            'bg-green-100 text-green-800': u.status === 'occupied',
                                            'bg-amber-100 text-amber-800': u.status === 'vacant',
                                            'bg-muted': !['occupied', 'vacant'].includes(u.status),
                                        }"
                                    >
                                        {{ t(`enums.unit_status.${u.status}`) }}
                                    </span>
                                </td>
                                <td class="px-4 py-2">
                                  <div class="flex justify-end gap-1">
                                    <Button v-if="can('rental.units.documents')" as-child size="sm" variant="outline">
                                        <Link :href="route('rental.units.show', u.id) + '#documents'">{{ t('props.documents') }}</Link>
                                    </Button>
                                    <Button v-if="can('rental.units.edit')" as-child size="sm" variant="outline">
                                        <Link :href="route('rental.units.edit', u.id)">{{ t('common.edit') }}</Link>
                                    </Button>
                                    <Button v-if="can('rental.units.delete')" size="sm" variant="ghost" @click="remove(u.id)">{{ t('common.delete') }}</Button>
                                  </div>
                                </td>
                            </tr>
                            <tr v-if="units.data.length === 0">
                                <td colspan="9" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <Pagination :links="units.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
