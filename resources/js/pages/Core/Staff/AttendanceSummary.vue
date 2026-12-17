<script setup lang="ts">
import FormSelect from '@/components/FormSelect.vue';
import MonthPicker from '@/components/MonthPicker.vue';
import StaffTabs from '@/components/staff/StaffTabs.vue';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    rows: Record<string, any>[];
    buildings: { id: number; name: string }[];
    buildingId: number | null;
    month: string;
    statuses: string[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.staff'), href: '/staff' },
    { title: t('staff.summary'), href: '#' },
]);

const building = ref<number | string>(props.buildingId ?? '');
const month = ref(props.month);
watch([building, month], () => {
    if (building.value && (building.value !== props.buildingId || month.value !== props.month)) {
        router.get(route('core.staff.attendance.summary'), { building_id: building.value, month: month.value }, { preserveState: false });
    }
});
</script>

<template>
    <Head :title="t('staff.summary')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('nav.core.staff') }}</h1>
            <StaffTabs active="summary" />

            <div class="grid gap-3 md:grid-cols-4">
                <FormSelect v-model="building"><option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option></FormSelect>
                <MonthPicker v-model="month" :max="new Date().toISOString().slice(0, 7)" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('common.name') }}</th>
                                <th v-for="s in statuses" :key="s" class="px-4 py-2 text-right">{{ t(`enums.attendance.${s}`) }}</th>
                                <th class="px-4 py-2 text-right">{{ t('staff.not_marked') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in rows" :key="r.staff_id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2"><span class="font-medium">{{ r.name }}</span> <span class="text-xs text-muted-foreground">{{ r.code }}</span></td>
                                <td v-for="s in statuses" :key="s" class="px-4 py-2 text-right" :class="s === 'absent' && r[s] > 0 ? 'font-semibold text-red-600' : ''">{{ r[s] || '' }}</td>
                                <td class="px-4 py-2 text-right text-muted-foreground">{{ r.unmarked || '' }}</td>
                            </tr>
                            <tr v-if="rows.length === 0"><td :colspan="statuses.length + 2" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
