<script setup lang="ts">
import FormSelect from '@/components/FormSelect.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    code: string | null;
    name: string;
    category: string;
    category_label: string | null;
    specification: string | null;
    building: string | null;
    vendor: string | null;
    status: string;
    warranty_until: string | null;
    in_warranty: boolean;
    next_due: string | null;
    overdue: boolean;
}

const props = defineProps<{
    assets: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    buildings: { id: number; name: string }[];
    categories: { code: string; name: string; name_bn: string | null }[];
    statuses: string[];
    filters: { building_id?: string; category?: string; status?: string; search?: string };
    canImport?: boolean;
    canExport?: boolean;
}>();

const { t, locale } = useI18n();
const catName = (c: { name: string; name_bn: string | null }) => (locale.value === 'bn' && c.name_bn ? c.name_bn : c.name);
const { can } = usePermission();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.assets'), href: '/rental/assets' },
]);

const f = reactive({
    search: props.filters.search ?? '',
    building_id: props.filters.building_id ?? '',
    category: props.filters.category ?? '',
    status: props.filters.status ?? '',
});
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('rental.assets.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const statusClass = (s: string) =>
    s === 'active' ? 'bg-green-100 text-green-800' : s === 'under_repair' ? 'bg-amber-100 text-amber-800' : 'bg-muted text-muted-foreground';
</script>

<template>
    <Head :title="t('assets.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('assets.title') }} <span class="text-sm text-muted-foreground">({{ assets.total }})</span></h1>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="canExport" as-child variant="outline"><a :href="route('rental.assets.export')">{{ t('import.export') }}</a></Button>
                    <Button v-if="canImport" as-child variant="outline"><Link :href="route('rental.assets.import.show')">{{ t('import.button') }}</Link></Button>
                    <Button v-if="can('rental.assets.board')" as-child variant="outline"><Link :href="route('rental.maintenance.index')">{{ t('assets.board') }}</Link></Button>
                    <Button v-if="can('rental.assets.add')" as-child><Link :href="route('rental.assets.create')">{{ t('assets.add') }}</Link></Button>
                </div>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <Input v-model="f.search" :placeholder="t('assets.search')" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')"><option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option></FormSelect>
                <FormSelect v-model="f.category" :placeholder="t('assets.all_categories')"><option v-for="c in categories" :key="c.code" :value="c.code">{{ catName(c) }}</option></FormSelect>
                <FormSelect v-model="f.status" :placeholder="t('enums.asset_status.active')">
                    <option v-for="s in statuses.filter((x) => x !== 'active')" :key="s" :value="s">{{ t(`enums.asset_status.${s}`) }}</option>
                    <option value="all">{{ t('assets.status_all') }}</option>
                </FormSelect>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('assets.department') }}</th>
                                <th class="px-4 py-2">{{ t('assets.category') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('assets.warranty_until') }}</th>
                                <th class="px-4 py-2">{{ t('assets.next_due') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in assets.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2">
                                    <Link :href="route('rental.assets.show', r.id)" class="font-medium hover:underline">{{ r.name }}</Link>
                                    <div class="text-xs text-muted-foreground">{{ [r.code, r.specification].filter(Boolean).join(' · ') }}</div>
                                </td>
                                <td class="px-4 py-2">{{ r.category_label || r.category }}</td>
                                <td class="px-4 py-2">{{ r.building }}</td>
                                <td class="px-4 py-2">
                                    <template v-if="r.warranty_until">
                                        {{ r.warranty_until }}
                                        <div class="text-xs" :class="r.in_warranty ? 'text-green-700' : 'text-muted-foreground'">{{ r.in_warranty ? t('assets.in_warranty') : t('assets.warranty_over') }}</div>
                                    </template>
                                </td>
                                <td class="px-4 py-2" :class="r.overdue ? 'font-medium text-red-600' : ''">{{ r.next_due }}</td>
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs" :class="statusClass(r.status)">{{ t(`enums.asset_status.${r.status}`) }}</span></td>
                                <td class="whitespace-nowrap px-4 py-2 text-right">
                                    <Button as-child size="sm" variant="outline"><Link :href="route('rental.assets.show', r.id)">{{ t('common.view') }}</Link></Button>
                                </td>
                            </tr>
                            <tr v-if="assets.data.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('assets.none') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="assets.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
