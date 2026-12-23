<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    meters: Record<string, any>[];
    filters: Record<string, string>;
    buildings: { id: number; name: string }[];
    types: string[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.meters'), href: '/rental/meters' },
    { title: t('meters.setup'), href: '#' },
]);

const f = reactive({ building_id: props.filters.building_id ?? '', type: props.filters.type ?? '' });
watch(f, () => {
    const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    router.get(route('rental.meters.setup.index'), query, { preserveState: true, replace: true });
});

const remove = (m: Record<string, any>) => confirm(m.readings_count ? t('meters.confirm_deactivate') : t('common.confirm_delete')) && router.delete(route('rental.meters.setup.destroy', m.id), { preserveScroll: true });
</script>

<template>
    <Head :title="t('meters.setup')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('meters.setup') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('meters.setup_hint') }}</p>
                </div>
                <div class="flex gap-2">
                    <Button as-child variant="outline"><Link :href="route('rental.meters.index')">{{ t('meters.sheet') }}</Link></Button>
                    <Button v-if="can('rental.meters.add')" as-child><Link :href="route('rental.meters.setup.create')">{{ t('meters.add') }}</Link></Button>
                </div>
            </div>

            <div class="grid gap-3 sm:grid-cols-3">
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.type" :placeholder="t('common.all_types')">
                    <option v-for="x in types" :key="x" :value="x">{{ t(`enums.meter_type.${x}`) }}</option>
                </FormSelect>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('meters.type') }}</th>
                                <th class="px-4 py-2">{{ t('meters.meter_no') }}</th>
                                <th class="px-4 py-2">{{ t('meters.feeds') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="m in meters" :key="m.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'opacity-60': !m.is_active }">
                                <td class="px-4 py-2">{{ m.building }}</td>
                                <td class="px-4 py-2">{{ t(`enums.meter_type.${m.type}`) }}</td>
                                <td class="px-4 py-2 font-medium">{{ m.meter_no }}<span v-if="m.name" class="font-normal text-muted-foreground"> · {{ m.name }}</span></td>
                                <td class="px-4 py-2">
                                    <span v-if="m.is_main" class="rounded-full bg-blue-100 px-2 py-0.5 text-xs text-blue-800">{{ t('meters.main') }}</span>
                                    <template v-else-if="m.unit">{{ t('meters.flat') }} {{ m.unit }}</template>
                                    <span v-else class="text-muted-foreground">{{ t('meters.common') }}</span>
                                    <span v-if="m.multiplier != 1" class="ml-1 text-xs text-muted-foreground">× {{ Number(m.multiplier) }}</span>
                                </td>
                                <td class="px-4 py-2">
                                    <span class="rounded-full px-2 py-0.5 text-xs" :class="m.is_active ? 'bg-green-100 text-green-800' : 'bg-muted text-muted-foreground'">{{ m.is_active ? t('common.active') : t('common.inactive') }}</span>
                                </td>
                                <td class="whitespace-nowrap px-4 py-2 text-right">
                                    <Button v-if="can('rental.meters.edit')" as-child size="sm" variant="ghost"><Link :href="route('rental.meters.setup.edit', m.id)">{{ t('common.edit') }}</Link></Button>
                                    <Button v-if="(m.is_active || !m.readings_count) && can('rental.meters.delete')" size="sm" variant="ghost" @click="remove(m)">{{ m.readings_count ? t('meters.deactivate') : t('common.delete') }}</Button>
                                </td>
                            </tr>
                            <tr v-if="meters.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
