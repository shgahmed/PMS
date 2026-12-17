<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    member: Record<string, any> | null;
    buildings: { id: number; name: string }[];
    users: { id: number; name: string }[];
    designations: string[];
    salaryTypes: string[];
    methods: string[];
    canPay: boolean;
    canHeadOffice: boolean;
    today: string;
    advance?: number | null;
}>();

const { t } = useI18n();
const editing = computed(() => props.member !== null);
const title = computed(() => (editing.value ? t('common.edit') : t('staff.add')));
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.staff'), href: '/staff' },
    { title: title.value, href: '#' },
]);

const m = props.member;
const form = useForm({
    name: m?.name ?? '',
    phone: m?.phone ?? '',
    nid: m?.nid ?? '',
    designation: m?.designation ?? 'caretaker',
    building_id: (m ? (m.building_id ?? '') : props.canHeadOffice || props.buildings.length !== 1 ? '' : props.buildings[0].id) as number | string,
    user_id: (m?.user_id ?? '') as number | string,
    joined_on: m?.joined_on ?? props.today,
    left_on: m?.left_on ?? '',
    is_active: m?.is_active ?? true,
    salary_type: m?.salary_type ?? 'monthly',
    base_salary: (m?.base_salary ?? '') as number | string,
    pay_method: m?.pay_method ?? 'cash',
    pay_account: m?.pay_account ?? '',
    address: m?.address ?? '',
    emergency_contact: m?.emergency_contact ?? '',
    notes: m?.notes ?? '',
});

const submit = () => {
    form.transform((d) => (props.canPay ? d : { ...d, salary_type: undefined, base_salary: undefined, pay_method: undefined, pay_account: undefined }));
    editing.value ? form.put(route('core.staff.update', props.member!.id)) : form.post(route('core.staff.store'));
};
</script>

<template>
    <Head :title="title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ title }} <span v-if="member" class="text-base font-normal text-muted-foreground">{{ member.code }}</span></h1>

            <Card>
                <CardHeader><CardTitle>{{ t('staff.person') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <FormField :label="t('common.name')" for="name" :error="form.errors.name"><Input id="name" v-model="form.name" required /></FormField>
                    <FormField :label="t('staff.designation')" for="designation" :error="form.errors.designation">
                        <FormSelect id="designation" v-model="form.designation"><option v-for="d in designations" :key="d" :value="d">{{ t(`enums.designation.${d}`) }}</option></FormSelect>
                    </FormField>
                    <FormField :label="t('units.building')" for="building_id" :error="form.errors.building_id">
                        <FormSelect id="building_id" v-model="form.building_id" :placeholder="canHeadOffice ? t('inventory.head_office') : t('common.select')">
                            <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('common.phone')" for="phone" :error="form.errors.phone"><Input id="phone" v-model="form.phone" /></FormField>
                    <FormField label="NID" for="nid" :error="form.errors.nid"><Input id="nid" v-model="form.nid" /></FormField>
                    <FormField :label="t('staff.login_user')" for="user_id" :error="form.errors.user_id">
                        <FormSelect id="user_id" v-model="form.user_id" :placeholder="t('staff.no_login')"><option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option></FormSelect>
                    </FormField>
                    <FormField :label="t('staff.joined_on')" for="joined_on" :error="form.errors.joined_on"><Input id="joined_on" type="date" v-model="form.joined_on" required /></FormField>
                    <FormField :label="t('staff.left_on')" for="left_on" :error="form.errors.left_on"><Input id="left_on" type="date" v-model="form.left_on" :min="form.joined_on" /></FormField>
                    <label class="flex items-center gap-2 self-end text-sm"><input type="checkbox" v-model="form.is_active" /> {{ t('common.active') }}</label>
                    <FormField :label="t('staff.address')" for="address" :error="form.errors.address" class="md:col-span-2"><Input id="address" v-model="form.address" /></FormField>
                    <FormField :label="t('staff.emergency')" for="emergency" :error="form.errors.emergency_contact"><Input id="emergency" v-model="form.emergency_contact" /></FormField>
                    <FormField :label="t('common.notes')" for="notes" :error="form.errors.notes" class="md:col-span-3"><Input id="notes" v-model="form.notes" /></FormField>
                </CardContent>
            </Card>

            <Card v-if="canPay">
                <CardHeader><CardTitle>{{ t('staff.pay') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-4">
                    <FormField :label="t('staff.salary_type')" for="salary_type" :error="form.errors.salary_type">
                        <FormSelect id="salary_type" v-model="form.salary_type"><option v-for="s in salaryTypes" :key="s" :value="s">{{ t(`enums.salary_type.${s}`) }}</option></FormSelect>
                    </FormField>
                    <FormField :label="form.salary_type === 'daily' ? t('staff.rate_per_day') : t('staff.salary_per_month')" for="base_salary" :error="form.errors.base_salary">
                        <Input id="base_salary" type="number" step="0.01" min="0" v-model="form.base_salary" required />
                    </FormField>
                    <FormField :label="t('staff.pay_method')" for="pay_method" :error="form.errors.pay_method">
                        <FormSelect id="pay_method" v-model="form.pay_method"><option v-for="x in methods" :key="x" :value="x">{{ t(`enums.expense_method.${x}`) }}</option></FormSelect>
                    </FormField>
                    <FormField :label="t('staff.pay_account')" for="pay_account" :error="form.errors.pay_account"><Input id="pay_account" v-model="form.pay_account" /></FormField>
                    <p v-if="advance && advance > 0" class="text-sm text-amber-700 md:col-span-4">{{ t('staff.advance_owed', { n: advance.toLocaleString() }) }}</p>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button as-child variant="outline"><Link :href="route('core.staff.index')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>
