<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import Pagination from '@/components/Pagination.vue';
import StaffTabs from '@/components/staff/StaffTabs.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    date: string;
    staff: string | null;
    code: string | null;
    building: string | null;
    amount: number;
    installment: number;
    reason: string | null;
    status: string;
    recovered: number;
    left: number;
}

const props = defineProps<{
    advances: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    staff: { id: number; name: string; code: string; building: string | null }[];
    methods: string[];
    today: string;
    filters: { staff_id?: string };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.staff'), href: '/staff' },
    { title: t('staff.advances'), href: '#' },
]);

const form = useForm({ staff_id: (props.filters.staff_id ?? '') as number | string, date: props.today, amount: '' as number | string, installment: '' as number | string, reason: '', method: 'cash' });
const submit = () => form.post(route('core.staff.advances.store'), { preserveScroll: true, onSuccess: () => form.reset('amount', 'installment', 'reason') });
const cancel = (id: number) => confirm(t('staff.confirm_cancel_advance')) && router.post(route('core.staff.advances.cancel', id), {}, { preserveScroll: true });

const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
</script>

<template>
    <Head :title="t('staff.advances')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('nav.core.staff') }}</h1>
            <StaffTabs active="advances" />

            <Card>
                <CardHeader><CardTitle>{{ t('staff.give_advance') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-4" @submit.prevent="submit">
                        <FormField :label="t('staff.person')" for="a_staff" :error="form.errors.staff_id">
                            <FormSelect id="a_staff" v-model="form.staff_id" :placeholder="t('common.select')">
                                <option v-for="s in staff" :key="s.id" :value="s.id">{{ s.name }} ({{ s.code }}){{ s.building ? ` - ${s.building}` : '' }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('staff.amount')" for="a_amount" :error="form.errors.amount"><Input id="a_amount" type="number" min="1" step="0.01" v-model="form.amount" required /></FormField>
                        <FormField :label="t('staff.installment')" for="a_inst" :error="form.errors.installment"><Input id="a_inst" type="number" min="0" step="0.01" v-model="form.installment" :placeholder="t('staff.installment_hint')" /></FormField>
                        <FormField :label="t('inventory.date')" for="a_date" :error="form.errors.date"><Input id="a_date" type="date" v-model="form.date" :max="today" required /></FormField>
                        <FormField :label="t('staff.pay_method')" for="a_method" :error="form.errors.method">
                            <FormSelect id="a_method" v-model="form.method"><option v-for="x in methods" :key="x" :value="x">{{ t(`enums.expense_method.${x}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('staff.reason')" for="a_reason" :error="form.errors.reason" class="md:col-span-2"><Input id="a_reason" v-model="form.reason" /></FormField>
                        <div class="flex items-end"><Button v-if="can('core.payroll.add_advance')" type="submit" :disabled="form.processing">{{ t('common.save') }}</Button></div>
                        <p v-if="(form.errors as Record<string, string>).status" class="text-sm text-red-600 md:col-span-4">{{ (form.errors as Record<string, string>).status }}</p>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('inventory.date') }}</th>
                                <th class="px-4 py-2">{{ t('staff.person') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('staff.amount') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('staff.installment') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('staff.recovered') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('staff.still_owed') }}</th>
                                <th class="px-4 py-2">{{ t('staff.reason') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in advances.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'text-muted-foreground line-through': r.status === 'cancelled' }">
                                <td class="px-4 py-2">{{ r.date }}</td>
                                <td class="px-4 py-2"><div class="font-medium">{{ r.staff }}</div><div class="text-xs text-muted-foreground">{{ r.code }} {{ r.building }}</div></td>
                                <td class="px-4 py-2 text-right">{{ money(r.amount) }}</td>
                                <td class="px-4 py-2 text-right">{{ r.installment ? money(r.installment) : t('staff.at_once') }}</td>
                                <td class="px-4 py-2 text-right">{{ r.status === 'active' ? money(r.recovered) : '' }}</td>
                                <td class="px-4 py-2 text-right font-medium" :class="r.left > 0 ? 'text-amber-700' : ''">{{ r.status === 'active' ? money(r.left) : '' }}</td>
                                <td class="px-4 py-2">{{ r.reason }}</td>
                                <td class="px-4 py-2 text-right"><Button v-if="r.status === 'active' && r.recovered === 0 && can('core.payroll.cancel_advance')" size="sm" variant="ghost" @click="cancel(r.id)">{{ t('common.cancel') }}</Button></td>
                            </tr>
                            <tr v-if="advances.data.length === 0"><td colspan="8" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="advances.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
