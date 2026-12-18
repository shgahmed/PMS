<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    document: {
        id: number;
        building_id: number | null;
        category: string;
        title: string;
        reference_no: string | null;
        issued_on: string | null;
        expires_on: string | null;
        remind_days: number;
        renewal_fee: string;
        last_fee_paid_on: string | null;
        fee_notes: string | null;
        confidential: boolean;
        notes: string | null;
    } | null;
    categories: ({ code: string; label: string } | string)[];
    buildings: { id: number; name: string }[];
    headOffice: boolean;
    maxMb: number;
    mimes: string;
}>();

const { t } = useI18n();
const categoryOptions = computed(() =>
    props.categories.map((c) => (typeof c === 'string' ? { code: c, label: t(`vault.cat.${c}`, c) } : c)),
);
const editing = computed(() => props.document !== null);
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('docs.title'), href: '/documents' },
    { title: t('vault.title'), href: '/vault' },
    { title: editing.value ? t('vault.edit') : t('vault.add'), href: '#' },
]);

const d = props.document;
const form = useForm({
    building_id: d ? (d.building_id === null ? '' : String(d.building_id)) : props.headOffice ? '' : String(props.buildings[0]?.id ?? ''),
    category: d?.category ?? '',
    title: d?.title ?? '',
    reference_no: d?.reference_no ?? '',
    issued_on: d?.issued_on ?? '',
    expires_on: d?.expires_on ?? '',
    remind_days: d?.remind_days ?? 30,
    renewal_fee: d?.renewal_fee ?? '',
    last_fee_paid_on: d?.last_fee_paid_on ?? '',
    fee_notes: d?.fee_notes ?? '',
    confidential: d?.confidential ?? false,
    notes: d?.notes ?? '',
    file: null as File | null,
});

const pick = (e: Event) => (form.file = (e.target as HTMLInputElement).files?.[0] ?? null);
const submit = () => (d ? form.put(route('core.vault.update', d.id)) : form.post(route('core.vault.store'), { forceFormData: true }));
</script>

<template>
    <Head :title="editing ? t('vault.edit') : t('vault.add')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ editing ? t('vault.edit') : t('vault.add') }}</h1>

            <Card>
                <CardContent class="pt-6">
                    <form class="grid gap-4 md:grid-cols-2" @submit.prevent="submit">
                        <FormField :label="t('vault.category')" for="v_cat" :error="form.errors.category">
                            <FormSelect id="v_cat" v-model="form.category" :placeholder="t('common.select')" required>
                                <option v-for="c in categoryOptions" :key="c.code" :value="c.code">{{ c.label }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('units.building')" for="v_building" :error="form.errors.building_id">
                            <FormSelect id="v_building" v-model="form.building_id" :placeholder="headOffice ? t('inventory.head_office') : undefined" :required="!headOffice">
                                <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('vault.doc_title')" for="v_title" :error="form.errors.title"><Input id="v_title" v-model="form.title" maxlength="150" required /></FormField>
                        <FormField :label="t('vault.reference')" for="v_ref" :error="form.errors.reference_no"><Input id="v_ref" v-model="form.reference_no" maxlength="80" /></FormField>
                        <FormField :label="t('vault.issued')" for="v_issued" :error="form.errors.issued_on"><Input id="v_issued" type="date" v-model="form.issued_on" /></FormField>
                        <FormField :label="t('vault.expires')" for="v_expires" :error="form.errors.expires_on"><Input id="v_expires" type="date" v-model="form.expires_on" /></FormField>
                        <FormField :label="t('vault.remind_days')" for="v_remind" :error="form.errors.remind_days"><Input id="v_remind" type="number" min="0" max="365" v-model="form.remind_days" required /></FormField>
                        <FormField :label="t('vault.renewal_fee')" for="v_fee" :error="form.errors.renewal_fee"><Input id="v_fee" type="number" min="0" step="0.01" v-model="form.renewal_fee" /></FormField>
                        <FormField :label="t('vault.last_fee_paid_on')" for="v_fee_on" :error="form.errors.last_fee_paid_on"><Input id="v_fee_on" type="date" v-model="form.last_fee_paid_on" /></FormField>
                        <FormField :label="t('vault.fee_notes')" for="v_fee_notes" :error="form.errors.fee_notes"><Input id="v_fee_notes" v-model="form.fee_notes" maxlength="250" /></FormField>
                        <FormField v-if="headOffice" :label="t('vault.access')" for="v_conf" :error="form.errors.confidential">
                            <label class="flex items-center gap-2 text-sm"><input id="v_conf" type="checkbox" v-model="form.confidential" /> {{ t('vault.confidential_hint') }}</label>
                        </FormField>
                        <FormField :label="t('vault.notes')" for="v_notes" :error="form.errors.notes" class="md:col-span-2"><Input id="v_notes" v-model="form.notes" maxlength="500" /></FormField>
                        <FormField v-if="!editing" :label="`${t('vault.file')} (≤ ${maxMb} MB)`" for="v_file" :error="form.errors.file" class="md:col-span-2">
                            <input id="v_file" type="file" :accept="mimes.split(',').map((m) => '.' + m).join(',')" required class="w-full text-sm" @change="pick" />
                        </FormField>
                        <div class="flex gap-2 md:col-span-2">
                            <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                            <Button as-child variant="outline"><Link :href="editing ? route('core.vault.show', document!.id) : route('core.vault.index')">{{ t('common.cancel') }}</Link></Button>
                        </div>
                    </form>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
