<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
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
    name: string;
    type: string;
    contact_person: string | null;
    phone: string | null;
    is_active: boolean;
    expense_count: number;
    expense_total: string;
}

const props = defineProps<{
    vendors: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: { search?: string; type?: string };
    types: string[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.vendors'), href: '/vendors' },
]);

const f = reactive({ search: props.filters.search ?? '', type: props.filters.type ?? '' });
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.vendors.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const remove = (id: number) => confirm(t('common.confirm_delete')) && router.delete(route('core.vendors.destroy', id), { preserveScroll: true });
</script>

<template>
    <Head :title="t('nav.core.vendors')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex items-center justify-between">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.vendors') }} <span class="text-sm text-muted-foreground">({{ vendors.total }})</span></h1>
                <div class="flex gap-2">
<Button v-if="can('core.vendors.open_contracts')" as-child variant="outline"><Link :href="route('core.contracts.index')">{{ t('contracts.title') }}</Link></Button>
            <Button v-if="can('core.vendors.add')" as-child><Link :href="route('core.vendors.create')">{{ t('vendors.add') }}</Link></Button>
                </div>
            </div>

            <div class="grid gap-3 md:grid-cols-3">
                <Input v-model="f.search" :placeholder="t('vendors.search')" class="md:col-span-2" />
                <FormSelect v-model="f.type" :placeholder="t('common.all_types')">
                    <option v-for="o in types" :key="o" :value="o">{{ t(`enums.vendor_type.${o}`) }}</option>
                </FormSelect>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('common.name') }}</th>
                                <th class="px-4 py-2">{{ t('vendors.type') }}</th>
                                <th class="px-4 py-2">{{ t('vendors.contact_person') }}</th>
                                <th class="px-4 py-2">{{ t('common.phone') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('vendors.expenses') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('vendors.total_paid') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in vendors.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'text-muted-foreground': !r.is_active }">
                                <td class="px-4 py-2 font-medium">
                                    {{ r.name }}
                                    <span v-if="!r.is_active" class="ml-1 rounded bg-muted px-1.5 py-0.5 text-xs">{{ t('common.inactive') }}</span>
                                </td>
                                <td class="px-4 py-2">{{ t(`enums.vendor_type.${r.type}`) }}</td>
                                <td class="px-4 py-2">{{ r.contact_person }}</td>
                                <td class="px-4 py-2">{{ r.phone }}</td>
                                <td class="px-4 py-2 text-right">{{ r.expense_count }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.expense_total) }}</td>
                                <td class="flex justify-end gap-1 px-4 py-2">
                                    <Button v-if="can('core.vendors.ledger')" as-child size="sm" variant="outline"><Link :href="route('core.vendors.ledger', r.id)">{{ t('payables.ledger') }}</Link></Button>
                                    <Button v-if="can('core.vendors.edit')" as-child size="sm" variant="outline"><Link :href="route('core.vendors.edit', r.id)">{{ t('common.edit') }}</Link></Button>
                                    <Button v-if="can('core.vendors.delete')" size="sm" variant="ghost" @click="remove(r.id)">{{ t('common.delete') }}</Button>
                                </td>
                            </tr>
                            <tr v-if="vendors.data.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="vendors.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
