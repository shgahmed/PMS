<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    project: { id: number; code: string; name: string };
    payment: {
        id: number; pay_no: string; status: string; from: string; to: string; total: string; paid_on: string | null; payment_method: string | null;
        notes: string | null; by: string | null; payer: string | null; has_signature: boolean; has_photo: boolean;
    };
    lines: { name: string; skill: string; team: string | null; days_present: number; days_half: number; overtime_hours: number; daily_rate: number; amount: string }[];
    methods: string[];
    canManage: boolean;
    today: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('lab.title'), href: '/construction/labour' },
    { title: props.project.name, href: route('construction.projects.labour', props.project.id) },
    { title: props.payment.pay_no, href: '#' },
]);
const money = (v: number | string) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 2 });
const form = useForm({
    paid_on: props.today,
    payment_method: 'cash',
    signature: null as File | null,
    photo: null as File | null,
});
const pay = () => confirm(t('lab.confirm_pay')) && form.post(route('construction.projects.labour.payments.pay', [props.project.id, props.payment.id]), { forceFormData: true });
const cancel = () => confirm(t('lab.confirm_cancel')) && router.post(route('construction.projects.labour.payments.cancel', [props.project.id, props.payment.id]));
</script>

<template>
    <Head :title="payment.pay_no" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ payment.pay_no }} <span class="text-base font-normal text-muted-foreground">{{ t(`lab.pay_status.${payment.status}`) }}</span></h1>
                    <p class="text-sm text-muted-foreground">{{ payment.from }} → {{ payment.to }} · {{ project.name }} · {{ money(payment.total) }}</p>
                </div>
                <div class="flex gap-2">
<Button v-if="can('construction.labour.pay') && payment.status === 'draft'" @click="pay">{{ t('lab.pay_now') }}</Button>
            <Button v-if="can('construction.labour.cancel_payment') && payment.status === 'draft'" variant="outline" @click="cancel">{{ t('lab.cancel_sheet') }}</Button>
                    <Button as-child variant="outline"><Link :href="route('construction.projects.labour', project.id)">{{ t('lab.back') }}</Link></Button>
                </div>
            </div>

            <Card v-if="can('construction.labour.pay') && payment.status === 'draft'">
                <CardContent class="grid gap-4 pt-6 md:grid-cols-4">
                    <FormField :label="t('lab.paid_on')" for="po" :error="form.errors.paid_on"><Input id="po" type="date" :max="today" v-model="form.paid_on" /></FormField>
                    <FormField :label="t('lab.method')" for="pm" :error="form.errors.payment_method">
                        <FormSelect id="pm" v-model="form.payment_method"><option v-for="m in methods" :key="m" :value="m">{{ t(`lab.methods.${m}`) }}</option></FormSelect>
                    </FormField>
                    <FormField :label="t('lab.signature')" for="sig" :error="form.errors.signature"><Input id="sig" type="file" accept="image/*,.pdf" @input="form.signature = ($event.target as HTMLInputElement).files?.[0] ?? null" /></FormField>
                    <FormField :label="t('lab.photo')" for="ph" :error="form.errors.photo"><Input id="ph" type="file" accept="image/*,.pdf" @input="form.photo = ($event.target as HTMLInputElement).files?.[0] ?? null" /></FormField>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('lab.name') }}</th><th class="px-4 py-2 text-right">{{ t('lab.days_present') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('lab.days_half') }}</th><th class="px-4 py-2 text-right">{{ t('lab.ot') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('lab.daily_rate') }}</th><th class="px-4 py-2 text-right">{{ t('lab.amount') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="(l, i) in lines" :key="i" class="border-b last:border-0">
                                <td class="px-4 py-2">{{ l.name }} <span class="text-xs text-muted-foreground">{{ t(`lab.skills.${l.skill}`) }}</span></td>
                                <td class="px-4 py-2 text-right">{{ l.days_present }}</td><td class="px-4 py-2 text-right">{{ l.days_half }}</td>
                                <td class="px-4 py-2 text-right">{{ l.overtime_hours }}</td><td class="px-4 py-2 text-right">{{ money(l.daily_rate) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(l.amount) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
            <p v-if="payment.has_signature || payment.has_photo" class="text-sm">
                <a v-if="payment.has_signature" :href="route('construction.projects.labour.payments.file', [project.id, payment.id, 'signature'])" target="_blank" class="mr-4 text-primary underline">{{ t('lab.signature') }}</a>
                <a v-if="payment.has_photo" :href="route('construction.projects.labour.payments.file', [project.id, payment.id, 'photo'])" target="_blank" class="text-primary underline">{{ t('lab.photo') }}</a>
            </p>
        </div>
    </AppLayout>
</template>
