<script setup lang="ts">
import CategoryPicker from '@/components/CategoryPicker.vue';
import DocumentUploadFields from '@/components/DocumentUploadFields.vue';
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import SavedRecordsList from '@/components/SavedRecordsList.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Member {
    name: string;
    relation: string | null;
    age: number | string | null;
    nid: string | null;
}

type Tenant = Record<string, any> & { id: number; family_members: Member[] };

const props = defineProps<{
    tenant: Tenant | null;
    options: { categories: string[]; typesByCategory: Record<string, string[]>; types: string[]; police: string[] };
    documentTypes?: { code: string; label: string }[];
    documents?: { id: number; document_type: string; original_name: string; url: string }[];
    saved?: { id: number; name: string; business_name: string | null; phone: string; nid: string | null; category: string; type: string; police_verification_status: string }[] | null;
    returnTo?: string | null;
}>();

const { t } = useI18n();
const editing = computed(() => props.tenant !== null);
const v = (key: string, fallback: any = '') => props.tenant?.[key] ?? fallback;

const form = useForm({
    name: v('name'),
    category: v('category', 'residential'),
    business_name: v('business_name'),
    business_type: v('business_type'),
    authorized_person: v('authorized_person'),
    designation: v('designation'),
    father_name: v('father_name'),
    spouse_name: v('spouse_name'),
    nid: v('nid'),
    passport_no: v('passport_no'),
    phone: v('phone'),
    alt_phone: v('alt_phone'),
    whatsapp: v('whatsapp'),
    email: v('email'),
    permanent_address: v('permanent_address'),
    present_address: v('present_address'),
    occupation: v('occupation'),
    workplace: v('workplace'),
    type: v('type', 'family'),
    trade_license: v('trade_license'),
    tin: v('tin'),
    bin: v('bin'),
    vehicle_info: v('vehicle_info'),
    emergency_contact: v('emergency_contact'),
    reference_person: v('reference_person'),
    police_verification_status: v('police_verification_status', 'pending'),
    blacklisted: v('blacklisted', false) as boolean,
    sms_opt_out: v('sms_opt_out', false) as boolean,
    notes: v('notes'),
    family_members: (props.tenant?.family_members ?? []).map((m) => ({ ...m })) as Member[],
    documents: [{ type: '', file: null as File | null }],
});

const types = computed(() => props.options.typesByCategory[form.category] ?? props.options.types);
const showResidential = computed(() => form.category !== 'commercial');
const showCommercial = computed(() => form.category !== 'residential');

// Keep the tenant type in line with the category.
watch(
    () => form.category,
    () => {
        if (!types.value.includes(form.type)) form.type = types.value[0];
    },
);

const addMember = () => form.family_members.push({ name: '', relation: '', age: '', nid: '' });
const removeMember = (i: number) => form.family_members.splice(i, 1);

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.tenants'), href: '/rental/tenants' },
    { title: editing.value ? t('common.edit') : t('tenants.add'), href: '#' },
]);

const savedCount = ref(0);
const savedColumns = computed(() => [
    { label: t('common.name') },
    { label: t('common.phone') },
    { label: t('tenants.nid') },
    { label: t('category.label') },
    { label: t('tenants.type') },
    { label: t('tenants.police') },
]);
const savedRows = computed(() =>
    (props.saved ?? []).map((r) => ({
        id: r.id,
        cells: [
            r.business_name ? `${r.name} (${r.business_name})` : r.name,
            r.phone,
            r.nid,
            t(`enums.building_type.${r.category}`),
            t(`enums.tenant_type.${r.type}`),
            t(`enums.police.${r.police_verification_status}`),
        ],
    })),
);

const submit = () => {
    const options = { forceFormData: true };
    if (props.tenant) {
        form.transform((data) => ({ ...data, _method: 'put', ...(props.returnTo ? { return_to: props.returnTo } : {}) })).post(route('rental.tenants.update', props.tenant.id), { ...options, preserveState: 'errors' });
    } else if (props.saved) {
        form.transform((data) => ({ ...data, return_to: 'create' })).post(route('rental.tenants.store'), {
            ...options,
            onSuccess: () => {
                form.reset();
                form.family_members = [];
                form.documents = [{ type: '', file: null }];
                savedCount.value++;
            },
        });
    } else form.post(route('rental.tenants.store'), options);
};

const err = (key: string) => (form.errors as Record<string, string>)[key];
</script>

<template>
    <Head :title="editing ? t('common.edit') : t('tenants.add')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ editing ? t('common.edit') : t('tenants.add') }}</h1>

            <Card>
                <CardHeader><CardTitle>{{ t('category.label') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-2">
                    <CategoryPicker v-model="form.category" :categories="options.categories" kind="tenant" />
                    <p v-if="form.errors.category" class="text-sm text-destructive">{{ form.errors.category }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle>{{ t('tenants.section_basic') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <FormField :label="t('common.name')" for="name" :error="form.errors.name"><Input id="name" v-model="form.name" required /></FormField>
                    <FormField :label="t('common.phone')" for="phone" :error="form.errors.phone"><Input id="phone" v-model="form.phone" required /></FormField>
                    <FormField :label="t('tenants.type')" for="type" :error="form.errors.type">
                        <FormSelect id="type" v-model="form.type">
                            <option v-for="o in types" :key="o" :value="o">{{ t(`enums.tenant_type.${o}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('tenants.nid')" for="nid" :error="form.errors.nid"><Input id="nid" v-model="form.nid" /></FormField>
                    <FormField :label="t('tenants.passport')" for="passport_no" :error="form.errors.passport_no"><Input id="passport_no" v-model="form.passport_no" /></FormField>
                    <FormField :label="t('tenants.alt_phone')" for="alt_phone" :error="form.errors.alt_phone"><Input id="alt_phone" v-model="form.alt_phone" /></FormField>
                    <FormField :label="t('tenants.whatsapp')" for="whatsapp" :error="form.errors.whatsapp"><Input id="whatsapp" v-model="form.whatsapp" /></FormField>
                    <FormField :label="t('common.email')" for="email" :error="form.errors.email"><Input id="email" type="email" v-model="form.email" /></FormField>
                    <FormField :label="t('tenants.permanent_address')" for="permanent_address" :error="form.errors.permanent_address" class="md:col-span-3"><Input id="permanent_address" v-model="form.permanent_address" /></FormField>
                    <FormField :label="t('tenants.present_address')" for="present_address" :error="form.errors.present_address" class="md:col-span-3"><Input id="present_address" v-model="form.present_address" /></FormField>
                </CardContent>
            </Card>

            <Card v-if="showResidential">
                <CardHeader><CardTitle>{{ t('tenants.section_residential') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <FormField :label="t('tenants.father_name')" for="father_name" :error="form.errors.father_name"><Input id="father_name" v-model="form.father_name" /></FormField>
                    <FormField :label="t('tenants.spouse_name')" for="spouse_name" :error="form.errors.spouse_name"><Input id="spouse_name" v-model="form.spouse_name" /></FormField>
                    <FormField :label="t('tenants.occupation')" for="occupation" :error="form.errors.occupation"><Input id="occupation" v-model="form.occupation" /></FormField>
                    <FormField :label="t('tenants.workplace')" for="workplace" :error="form.errors.workplace"><Input id="workplace" v-model="form.workplace" /></FormField>
                </CardContent>
            </Card>

            <Card v-if="showCommercial">
                <CardHeader><CardTitle>{{ t('tenants.section_business') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <FormField :label="t('tenants.business_name')" for="business_name" :error="form.errors.business_name"><Input id="business_name" v-model="form.business_name" /></FormField>
                    <FormField :label="t('tenants.business_type')" for="business_type" :error="form.errors.business_type"><Input id="business_type" v-model="form.business_type" :placeholder="t('tenants.business_type_hint')" /></FormField>
                    <FormField :label="t('tenants.authorized_person')" for="authorized_person" :error="form.errors.authorized_person"><Input id="authorized_person" v-model="form.authorized_person" /></FormField>
                    <FormField :label="t('tenants.designation')" for="designation" :error="form.errors.designation"><Input id="designation" v-model="form.designation" /></FormField>
                    <FormField :label="t('tenants.trade_license')" for="trade_license" :error="form.errors.trade_license"><Input id="trade_license" v-model="form.trade_license" /></FormField>
                    <FormField label="TIN" for="tin" :error="form.errors.tin"><Input id="tin" v-model="form.tin" /></FormField>
                    <FormField label="BIN" for="bin" :error="form.errors.bin"><Input id="bin" v-model="form.bin" /></FormField>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle>{{ t('tenants.section_other') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <FormField :label="t('tenants.vehicle')" for="vehicle_info" :error="form.errors.vehicle_info"><Input id="vehicle_info" v-model="form.vehicle_info" /></FormField>
                    <FormField :label="t('tenants.emergency')" for="emergency_contact" :error="form.errors.emergency_contact"><Input id="emergency_contact" v-model="form.emergency_contact" /></FormField>
                    <FormField :label="t('tenants.reference')" for="reference_person" :error="form.errors.reference_person"><Input id="reference_person" v-model="form.reference_person" /></FormField>
                    <FormField :label="t('tenants.police')" for="police" :error="form.errors.police_verification_status">
                        <FormSelect id="police" v-model="form.police_verification_status">
                            <option v-for="o in options.police" :key="o" :value="o">{{ t(`enums.police.${o}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('common.notes')" for="notes" :error="form.errors.notes"><Input id="notes" v-model="form.notes" /></FormField>
                    <label class="flex items-center gap-2 self-end pb-2 text-sm">
                        <input type="checkbox" v-model="form.blacklisted" />
                        {{ t('tenants.blacklisted') }}
                    </label>
                    <label class="flex items-center gap-2 self-end pb-2 text-sm">
                        <input type="checkbox" v-model="form.sms_opt_out" />
                        {{ t('tenants.sms_opt_out') }}
                    </label>
                </CardContent>
            </Card>

            <Card v-if="showResidential">
                <CardHeader class="flex-row items-center justify-between space-y-0">
                    <CardTitle>{{ t('tenants.family') }}</CardTitle>
                    <Button type="button" size="sm" variant="outline" @click="addMember">{{ t('tenants.add_member') }}</Button>
                </CardHeader>
                <CardContent class="flex flex-col gap-3">
                    <div v-for="(m, i) in form.family_members" :key="i" class="grid items-start gap-3 md:grid-cols-[2fr_1fr_6rem_1fr_auto]">
                        <FormField :label="t('common.name')" :error="err(`family_members.${i}.name`)"><Input v-model="m.name" required /></FormField>
                        <FormField :label="t('tenants.relation')" :error="err(`family_members.${i}.relation`)"><Input v-model="m.relation" /></FormField>
                        <FormField :label="t('tenants.age')" :error="err(`family_members.${i}.age`)"><Input type="number" min="0" v-model="m.age" /></FormField>
                        <FormField :label="t('tenants.nid')" :error="err(`family_members.${i}.nid`)"><Input v-model="m.nid" /></FormField>
                        <Button type="button" variant="ghost" size="sm" class="mt-6" @click="removeMember(i)">{{ t('common.delete') }}</Button>
                    </div>
                    <p v-if="form.family_members.length === 0" class="text-sm text-muted-foreground">{{ t('common.no_data') }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="pt-6">
                    <DocumentUploadFields
                        :key="savedCount"
                        v-model="form.documents"
                        :types="documentTypes"
                        :saved="documents"
                        :errors="form.errors as Record<string, string | undefined>"
                    />
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button as-child variant="outline"><Link :href="route(returnTo === 'create' ? 'rental.tenants.create' : 'rental.tenants.index')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>

        <SavedRecordsList
            v-if="saved"
            resource="rental.tenants"
            :title="t('saved_list.tenants')"
            :placeholder="t('tenants.search')"
            :columns="savedColumns"
            :rows="savedRows"
        />
    </AppLayout>
</template>
