<script setup lang="ts">
import DocumentUploadFields from '@/components/DocumentUploadFields.vue';
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import SavedRecordsList from '@/components/SavedRecordsList.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Building {
    id: number;
    code: string;
    name: string;
    address: string | null;
    area: string | null;
    type: string;
    ownership_type: string;
    lifecycle_status: string;
    notes: string | null;
    is_active: boolean;
}

interface SavedDocument {
    id: number;
    document_type: string;
    original_name: string;
    url: string;
}

interface SavedBuilding extends Building {
    floors_count: number;
    units_total: number;
    documents: SavedDocument[];
}

const props = defineProps<{
    building: Building | null;
    options: { types: string[]; ownership: string[]; lifecycle: string[] };
    documentTypes?: { code: string; label: string }[];
    documents?: SavedDocument[];
    saved?: SavedBuilding[];
}>();

const { t } = useI18n();
// A building picked from the list under the add form is edited in that same form.
const picked = ref<SavedBuilding | null>(null);
const editing = computed(() => props.building !== null || picked.value !== null);
const formKey = ref(0);
const formTop = ref<HTMLElement | null>(null);

const fields = (b: Building | null) => ({
    code: b?.code ?? '',
    name: b?.name ?? '',
    address: b?.address ?? '',
    area: b?.area ?? '',
    type: b?.type ?? 'residential',
    floors_count: '' as string | number,
    ownership_type: b?.ownership_type ?? 'own',
    lifecycle_status: b?.lifecycle_status ?? 'operational',
    notes: b?.notes ?? '',
    is_active: Boolean(b?.is_active ?? true),
    documents: [{ type: '', file: null as File | null }],
});

const form = useForm(fields(props.building));

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.buildings'), href: '/rental/buildings' },
    { title: editing.value ? t('common.edit') : t('buildings.add'), href: '#' },
]);

const fill = (b: SavedBuilding | null) => {
    picked.value = b;
    form.clearErrors();
    Object.assign(form, fields(b));
    formKey.value++;
};

const pick = async (id: number) => {
    const b = props.saved?.find((row) => row.id === id);
    if (!b) return;
    fill(b);
    await nextTick();
    formTop.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    document.getElementById('name')?.focus({ preventScroll: true });
};

// The building being edited was deleted from the list.
watch(
    () => props.saved,
    (rows) => {
        if (picked.value && !rows?.some((row) => row.id === picked.value?.id)) fill(null);
    },
);

const savedColumns = computed(() => [
    { label: t('common.name') },
    { label: t('buildings.code') },
    { label: t('buildings.area') },
    { label: t('buildings.type') },
    { label: t('buildings.ownership') },
    { label: t('buildings.floors'), right: true },
    { label: t('buildings.units'), right: true },
    { label: t('common.status') },
]);
const savedRows = computed(() =>
    (props.saved ?? []).map((b) => {
        const status = t(`enums.lifecycle.${b.lifecycle_status}`, b.lifecycle_status);

        return {
            id: b.id,
            cells: [
                b.name,
                b.code,
                b.area,
                t(`enums.building_type.${b.type}`, b.type),
                t(`enums.ownership.${b.ownership_type}`, b.ownership_type),
                String(b.floors_count),
                String(b.units_total),
                b.is_active ? status : `${status} (${t('common.inactive')})`,
            ],
        };
    }),
);

const submit = () => {
    const options = { forceFormData: true };
    if (props.building) {
        // PHP does not read multipart PUT bodies, so the update is posted with a method override.
        form.transform((data) => ({ ...data, _method: 'put' })).post(route('rental.buildings.update', props.building.id), options);
    } else if (picked.value) {
        form.transform((data) => ({ ...data, _method: 'put', return_to: 'create' })).post(route('rental.buildings.update', picked.value.id), {
            ...options,
            onSuccess: () => fill(null),
        });
    } else {
        form.transform((data) => ({ ...data, return_to: 'create' })).post(route('rental.buildings.store'), { ...options, onSuccess: () => fill(null) });
    }
};
</script>

<template>
    <Head :title="editing ? t('common.edit') : t('buildings.add')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div ref="formTop" class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">
                {{ picked ? `${t('saved_list.edit_building')} — ${picked.code}` : editing ? t('common.edit') : t('buildings.add') }}
            </h1>

            <Card>
                <CardContent class="pt-6">
                    <form class="grid gap-4 md:grid-cols-2" @submit.prevent="submit">
                        <FormField :label="t('buildings.code')" for="code" :error="form.errors.code">
                            <Input id="code" v-model="form.code" required />
                        </FormField>
                        <FormField :label="t('common.name')" for="name" :error="form.errors.name">
                            <Input id="name" v-model="form.name" required />
                        </FormField>
                        <FormField :label="t('buildings.address')" for="address" :error="form.errors.address">
                            <Input id="address" v-model="form.address" />
                        </FormField>
                        <FormField :label="t('buildings.area')" for="area" :error="form.errors.area">
                            <Input id="area" v-model="form.area" />
                        </FormField>
                        <FormField :label="t('buildings.type')" for="type" :error="form.errors.type">
                            <FormSelect id="type" v-model="form.type">
                                <option v-for="o in options.types" :key="o" :value="o">{{ t(`enums.building_type.${o}`) }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField v-if="!editing" :label="t('buildings.floors_count')" for="floors_count" :error="form.errors.floors_count">
                            <Input id="floors_count" type="number" min="0" max="100" v-model="form.floors_count" />
                            <p class="text-xs text-muted-foreground">{{ t('buildings.floors_hint') }}</p>
                        </FormField>
                        <FormField :label="t('buildings.ownership')" for="ownership" :error="form.errors.ownership_type">
                            <FormSelect id="ownership" v-model="form.ownership_type">
                                <option v-for="o in options.ownership" :key="o" :value="o">{{ t(`enums.ownership.${o}`) }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('buildings.lifecycle')" for="lifecycle" :error="form.errors.lifecycle_status">
                            <FormSelect id="lifecycle" v-model="form.lifecycle_status">
                                <option v-for="o in options.lifecycle" :key="o" :value="o">{{ t(`enums.lifecycle.${o}`) }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('common.notes')" for="notes" :error="form.errors.notes">
                            <Input id="notes" v-model="form.notes" />
                        </FormField>
                        <label class="flex items-center gap-2 self-end pb-2 text-sm">
                            <input type="checkbox" v-model="form.is_active" />
                            {{ t('common.active') }}
                        </label>

                        <div class="md:col-span-2 border-t pt-3">
                            <DocumentUploadFields
                                :key="formKey"
                                v-model="form.documents"
                                :types="documentTypes"
                                :saved="picked ? picked.documents : documents"
                                :errors="form.errors as Record<string, string | undefined>"
                            />
                        </div>

                        <div class="flex gap-2 md:col-span-2">
                            <Button type="submit" :disabled="form.processing">{{ editing ? t('common.update') : t('common.save') }}</Button>
                            <Button v-if="picked" type="button" variant="outline" @click="fill(null)">{{ t('common.cancel') }}</Button>
                            <Button v-else as-child variant="outline">
                                <Link :href="building ? route('rental.buildings.show', building.id) : route('rental.buildings.index')">{{ t('common.cancel') }}</Link>
                            </Button>
                        </div>
                    </form>
                </CardContent>
            </Card>
        </div>

        <SavedRecordsList
            v-if="saved"
            resource="rental.buildings"
            :title="t('saved_list.buildings')"
            :placeholder="t('saved_list.buildings_search')"
            :columns="savedColumns"
            :rows="savedRows"
            :active-id="picked?.id ?? null"
            inline-edit
            @edit="pick"
        />
    </AppLayout>
</template>
