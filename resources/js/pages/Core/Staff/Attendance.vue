<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import StaffTabs from '@/components/staff/StaffTabs.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    staff_id: number;
    code: string;
    name: string;
    designation: string;
    status: string;
    check_in: string;
    check_out: string;
    note: string;
    attendance_id: number | null;
    source: string | null;
    in_photo: boolean;
    out_photo: boolean;
    in_lat: number | null;
    in_lng: number | null;
}

const props = defineProps<{
    rows: Row[];
    buildings: { id: number; name: string }[];
    buildingId: number | null;
    date: string;
    statuses: string[];
    today: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.staff'), href: '/staff' },
    { title: t('staff.attendance'), href: '#' },
]);

const building = ref<number | string>(props.buildingId ?? '');
const date = ref(props.date);
const go = (query: Record<string, string | number>) => router.get(route('core.staff.attendance'), query, { preserveState: false });
watch([building, date], () => {
    if (building.value && date.value && (building.value !== props.buildingId || date.value !== props.date)) go({ building_id: building.value, date: date.value });
});

const shift = (days: number) => {
    const d = new Date(`${date.value}T00:00:00`);
    d.setDate(d.getDate() + days);
    const next = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    if (next <= props.today) date.value = next;
};

const form = useForm({ records: props.rows.map((r) => ({ ...r })) });

const markAll = (status: string) => form.records.forEach((r) => (r.status = status));
const submit = () =>
    form
        .transform((d) => ({ building_id: props.buildingId, date: props.date, records: d.records.map(({ staff_id, status, check_in, check_out, note }) => ({ staff_id, status, check_in, check_out, note })) }))
        .post(route('core.staff.attendance.save'), { preserveScroll: true });

const done = computed(() => form.records.filter((r) => r.status !== '').length);
const colour: Record<string, string> = {
    present: 'bg-green-50',
    late: 'bg-amber-50',
    half_day: 'bg-amber-50',
    absent: 'bg-red-50',
    leave: 'bg-blue-50',
    holiday: 'bg-blue-50',
};
</script>

<template>
    <Head :title="t('staff.attendance')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('nav.core.staff') }}</h1>
            <StaffTabs active="attendance" />

            <div class="grid items-end gap-3 md:grid-cols-4">
                <FormSelect v-model="building"><option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option></FormSelect>
                <div class="flex gap-1 md:col-span-2">
                    <Button type="button" variant="outline" @click="shift(-1)">‹</Button>
                    <Input type="date" v-model="date" :max="today" />
                    <Button type="button" variant="outline" :disabled="date >= today" @click="shift(1)">›</Button>
                </div>
                <div class="text-sm text-muted-foreground">{{ t('staff.marked_n', { n: done, total: form.records.length }) }}</div>
            </div>

            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div class="flex flex-wrap gap-2">
                    <Button type="button" size="sm" variant="outline" @click="markAll('present')">{{ t('staff.mark_all_present') }}</Button>
                    <Button type="button" size="sm" variant="ghost" @click="markAll('')">{{ t('staff.clear_all') }}</Button>
                </div>

                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left">
                                <tr>
                                    <th class="px-4 py-2">{{ t('common.name') }}</th>
                                    <th class="px-4 py-2">{{ t('common.status') }}</th>
                                    <th class="px-4 py-2">{{ t('staff.check_in') }}</th>
                                    <th class="px-4 py-2">{{ t('staff.check_out') }}</th>
                                    <th class="px-4 py-2">{{ t('common.notes') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(r, i) in form.records" :key="r.staff_id" class="border-b last:border-0" :class="colour[r.status]">
                                    <td class="px-4 py-2"><div class="font-medium">{{ r.name }}</div><div class="text-xs text-muted-foreground">{{ t(`enums.designation.${r.designation}`) }} · {{ r.code }}</div></td>
                                    <td class="px-4 py-2">
                                        <FormSelect v-model="r.status" :placeholder="t('staff.not_marked')">
                                            <option v-for="s in statuses" :key="s" :value="s">{{ t(`enums.attendance.${s}`) }}</option>
                                        </FormSelect>
                                        <div v-if="r.source === 'self'" class="mt-1 flex items-center gap-2 text-xs text-muted-foreground">
                                            <span>{{ t('staff.self_checkin') }}</span>
                                            <a v-if="r.in_photo && r.attendance_id" :href="route('core.staff.attendance.photo', [r.attendance_id, 'in'])" target="_blank" class="underline">📷</a>
                                            <a v-if="r.out_photo && r.attendance_id" :href="route('core.staff.attendance.photo', [r.attendance_id, 'out'])" target="_blank" class="underline">📷↩</a>
                                            <a v-if="r.in_lat !== null && r.in_lng !== null" :href="`https://www.google.com/maps?q=${r.in_lat},${r.in_lng}`" target="_blank" rel="noopener" class="underline">📍</a>
                                        </div>
                                        <p v-if="(form.errors as Record<string, string>)[`records.${i}.status`]" class="text-xs text-red-600">{{ (form.errors as Record<string, string>)[`records.${i}.status`] }}</p>
                                    </td>
                                    <td class="px-4 py-2"><Input type="time" v-model="r.check_in" class="w-32" /></td>
                                    <td class="px-4 py-2"><Input type="time" v-model="r.check_out" class="w-32" /></td>
                                    <td class="px-4 py-2"><Input v-model="r.note" /></td>
                                </tr>
                                <tr v-if="rows.length === 0"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('staff.no_staff_that_day') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>

                <div><Button v-if="can('core.staff.save_attendance')" type="submit" :disabled="form.processing || rows.length === 0">{{ t('common.save') }}</Button></div>
            </form>
        </div>
    </AppLayout>
</template>
