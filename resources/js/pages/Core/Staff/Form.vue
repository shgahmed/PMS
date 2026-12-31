<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { useI18n } from 'vue-i18n';

type SavedStaff = {
    id: number;
    code: string;
    name: string;
    department: string | null;
    department_en: string;
    department_bn: string;
    phone: string | null;
    nid: string | null;
    designation: string;
    designation_en: string;
    designation_bn: string;
    building: string | null;
    joined_on: string;
    left_on: string | null;
    is_active: boolean;
    salary: number | null;
};

const props = defineProps<{
    member: Record<string, any> | null;
    buildings: { id: number; name: string }[];
    users: { id: number; name: string }[];
    designations: string[];
    departments: { code: string; name: string; name_bn: string | null; label: string }[];
    salaryTypes: string[];
    methods: string[];
    canPay: boolean;
    canImport?: boolean;
    canExport?: boolean;
    canHeadOffice: boolean;
    today: string;
    nextStaffId: string;
    advance?: number | null;
    savedStaff?: SavedStaff[];
}>();

const { t, te, locale } = useI18n();
const editing = computed(() => props.member !== null);
const title = computed(() => (editing.value ? t('common.edit') : t('staff.add')));
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.staff'), href: '/staff' },
    { title: title.value, href: '#' },
]);

const m = props.member;
const form = useForm({
    code: m?.code ?? props.nextStaffId,
    name: m?.name ?? '',
    department: m?.department ?? '',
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
    pay_adjustment: (m?.pay_adjustment ?? '') as number | string,
    pay_deduction: (m?.pay_deduction ?? '') as number | string,
    pay_method: m?.pay_method ?? 'cash',
    pay_account: m?.pay_account ?? '',
    address: m?.address ?? '',
    emergency_contact: m?.emergency_contact ?? '',
    notes: m?.notes ?? '',
});

const submit = () => {
    form.transform((d) => (props.canPay ? d : { ...d, salary_type: undefined, base_salary: undefined, pay_adjustment: undefined, pay_deduction: undefined, pay_method: undefined, pay_account: undefined }));
    editing.value
        ? form.put(route('core.staff.update', props.member!.id))
        : form.post(route('core.staff.store'), {
              onSuccess: (page) => {
                  form.reset();
                  form.code = String((page.props as { nextStaffId?: string }).nextStaffId ?? props.nextStaffId);
              },
          });
};

const columnSearch = reactive({
    code: '',
    name: '',
    department: '',
    designation: '',
    building: '',
    phone: '',
    nid: '',
    joined_on: '',
    status: '',
    salary: '',
});

const designationLabel = (row: SavedStaff) => {
    const key = `enums.designation.${row.designation}`;
    if (te(key)) return t(key);
    return locale.value === 'bn' && row.designation_bn ? row.designation_bn : row.designation_en || row.designation;
};
const departmentLabel = (row: SavedStaff) => {
    if (!row.department) return '—';
    return locale.value === 'bn' && row.department_bn ? row.department_bn : row.department_en || row.department;
};
const departmentOptionLabel = (item: { name: string; name_bn: string | null; label: string }) =>
    locale.value === 'bn' && item.name_bn ? item.name_bn : item.label || item.name;
const buildingLabel = (row: SavedStaff) => row.building ?? t('inventory.head_office');
const statusLabel = (row: SavedStaff) => (row.is_active ? t('common.active') : t('staff.left'));
const salaryLabel = (row: SavedStaff) => (row.salary === null ? '' : row.salary.toLocaleString());

const matches = (value: string, needle: string) => !needle.trim() || value.toLowerCase().includes(needle.trim().toLowerCase());

const visibleStaff = computed(() =>
    (props.savedStaff ?? []).filter((row) =>
        matches(row.code, columnSearch.code)
        && matches(row.name, columnSearch.name)
        && matches(`${departmentLabel(row)} ${row.department ?? ''} ${row.department_en} ${row.department_bn}`, columnSearch.department)
        && matches(`${designationLabel(row)} ${row.designation} ${row.designation_en} ${row.designation_bn}`, columnSearch.designation)
        && matches(buildingLabel(row), columnSearch.building)
        && matches(row.phone ?? '', columnSearch.phone)
        && matches(row.nid ?? '', columnSearch.nid)
        && matches(row.joined_on, columnSearch.joined_on)
        && matches(`${statusLabel(row)} ${row.is_active ? 'active' : 'left'}`, columnSearch.status)
        && matches(salaryLabel(row), columnSearch.salary),
    ),
);

const clearColumnSearch = () => {
    columnSearch.code = '';
    columnSearch.name = '';
    columnSearch.department = '';
    columnSearch.designation = '';
    columnSearch.building = '';
    columnSearch.phone = '';
    columnSearch.nid = '';
    columnSearch.joined_on = '';
    columnSearch.status = '';
    columnSearch.salary = '';
};

const staffListQuery = () => {
    const query = new URLSearchParams();
    Object.entries(columnSearch).forEach(([key, value]) => {
        if (value.trim()) query.set(key, value.trim());
    });
    const suffix = query.toString();
    return suffix ? `?${suffix}` : '';
};

const printStaff = () => {
    window.open(`${route('core.staff.list.pdf')}${staffListQuery()}`, '_blank');
};

const exportStaff = () => {
    window.location.href = `${route('core.staff.export')}${staffListQuery()}`;
};
</script>

<template>
    <Head :title="title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <h1 class="text-2xl font-semibold">{{ title }} <span v-if="member" class="text-base font-normal text-muted-foreground">{{ member.code }}</span></h1>

                <Card>
                    <CardHeader><CardTitle>{{ t('staff.person') }}</CardTitle></CardHeader>
                    <CardContent class="grid gap-4 md:grid-cols-3">
                        <FormField :label="t('staff.code')" for="code" :error="form.errors.code"><Input id="code" v-model="form.code" required maxlength="20" /></FormField>
                        <FormField :label="t('common.name')" for="name" :error="form.errors.name"><Input id="name" v-model="form.name" required /></FormField>
                        <FormField :label="t('staff.department')" for="department" :error="form.errors.department">
                            <FormSelect id="department" v-model="form.department" :placeholder="t('common.select')" required>
                                <option v-for="d in departments" :key="d.code" :value="d.code">{{ departmentOptionLabel(d) }}</option>
                            </FormSelect>
                        </FormField>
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
                        <FormField :label="t('staff.adjustment')" for="pay_adjustment" :error="form.errors.pay_adjustment">
                            <Input id="pay_adjustment" type="number" step="0.01" min="0" v-model="form.pay_adjustment" />
                        </FormField>
                        <FormField :label="t('staff.deduction')" for="pay_deduction" :error="form.errors.pay_deduction">
                            <Input id="pay_deduction" type="number" step="0.01" min="0" v-model="form.pay_deduction" />
                        </FormField>
                        <p v-if="advance && advance > 0" class="text-sm text-amber-700 md:col-span-4">{{ t('staff.advance_owed', { n: advance.toLocaleString() }) }}</p>
                    </CardContent>
                </Card>

                <div class="flex gap-2">
                    <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                    <Button as-child variant="outline"><Link :href="route('core.staff.index')">{{ t('common.cancel') }}</Link></Button>
                </div>
            </form>

            <Card v-if="!editing">
                <CardHeader>
                    <CardTitle>{{ t('staff.saved_list') }}</CardTitle>
                    <p class="text-sm text-muted-foreground">{{ t('staff.saved_hint') }}</p>
                </CardHeader>
                <CardContent class="overflow-x-auto">
                    <div class="mb-3 flex flex-wrap items-center gap-2">
                        <p class="text-sm text-muted-foreground">{{ t('staff.list_count', { n: visibleStaff.length }) }}</p>
                        <div class="ml-auto flex flex-wrap items-center gap-2">
                            <Button v-if="canImport" as-child variant="outline"><Link :href="route('core.staff.import.show')">{{ t('staff.import') }}</Link></Button>
                            <Button v-if="canExport" type="button" variant="outline" @click="exportStaff">{{ t('staff.export') }}</Button>
                            <Button type="button" variant="outline" @click="printStaff">{{ t('staff.print_pdf') }}</Button>
                        </div>
                        <Button type="button" variant="ghost" @click="clearColumnSearch">{{ t('common.clear') }}</Button>
                    </div>
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-2 py-2">{{ t('staff.code') }}</th>
                                <th class="px-2 py-2">{{ t('common.name') }}</th>
                                <th class="px-2 py-2">{{ t('staff.department') }}</th>
                                <th class="px-2 py-2">{{ t('staff.designation') }}</th>
                                <th class="px-2 py-2">{{ t('units.building') }}</th>
                                <th class="px-2 py-2">{{ t('common.phone') }}</th>
                                <th class="px-2 py-2">{{ t('staff.nid') }}</th>
                                <th class="px-2 py-2">{{ t('staff.joined_on') }}</th>
                                <th class="px-2 py-2">{{ t('common.status') }}</th>
                                <th v-if="canPay" class="px-2 py-2">{{ t('staff.salary') }}</th>
                            </tr>
                            <tr>
                                <th class="px-2 pb-2"><Input v-model="columnSearch.code" :placeholder="t('staff.search_column')" :aria-label="t('staff.code')" /></th>
                                <th class="px-2 pb-2"><Input v-model="columnSearch.name" :placeholder="t('staff.search_column')" :aria-label="t('common.name')" /></th>
                                <th class="px-2 pb-2"><Input v-model="columnSearch.department" :placeholder="t('staff.search_column')" :aria-label="t('staff.department')" /></th>
                                <th class="px-2 pb-2"><Input v-model="columnSearch.designation" :placeholder="t('staff.search_column')" :aria-label="t('staff.designation')" /></th>
                                <th class="px-2 pb-2"><Input v-model="columnSearch.building" :placeholder="t('staff.search_column')" :aria-label="t('units.building')" /></th>
                                <th class="px-2 pb-2"><Input v-model="columnSearch.phone" :placeholder="t('staff.search_column')" :aria-label="t('common.phone')" /></th>
                                <th class="px-2 pb-2"><Input v-model="columnSearch.nid" :placeholder="t('staff.search_column')" :aria-label="t('staff.nid')" /></th>
                                <th class="px-2 pb-2"><Input v-model="columnSearch.joined_on" :placeholder="t('staff.search_column')" :aria-label="t('staff.joined_on')" /></th>
                                <th class="px-2 pb-2"><Input v-model="columnSearch.status" :placeholder="t('staff.search_column')" :aria-label="t('common.status')" /></th>
                                <th v-if="canPay" class="px-2 pb-2"><Input v-model="columnSearch.salary" :placeholder="t('staff.search_column')" :aria-label="t('staff.salary')" /></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in visibleStaff" :key="row.id" class="border-b last:border-0" :class="{ 'text-muted-foreground': !row.is_active }">
                                <td class="px-2 py-2">{{ row.code }}</td>
                                <td class="px-2 py-2 font-medium">
                                    <Link :href="route('core.staff.edit', row.id)" class="hover:underline">{{ row.name }}</Link>
                                </td>
                                <td class="px-2 py-2">{{ departmentLabel(row) }}</td>
                                <td class="px-2 py-2">{{ designationLabel(row) }}</td>
                                <td class="px-2 py-2">{{ buildingLabel(row) }}</td>
                                <td class="px-2 py-2">{{ row.phone || '—' }}</td>
                                <td class="px-2 py-2">{{ row.nid || '—' }}</td>
                                <td class="px-2 py-2">{{ row.joined_on }}</td>
                                <td class="px-2 py-2">{{ statusLabel(row) }}</td>
                                <td v-if="canPay" class="px-2 py-2">{{ salaryLabel(row) }}</td>
                            </tr>
                            <tr v-if="visibleStaff.length === 0">
                                <td :colspan="canPay ? 10 : 9" class="px-3 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
