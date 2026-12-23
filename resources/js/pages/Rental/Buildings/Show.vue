<script setup lang="ts">
import AttachedDocuments from '@/components/AttachedDocuments.vue';
import FormField from '@/components/FormField.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    building: {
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
    };
    floors: { id: number; name: string; level_no: number; units_count: number; occupied_count: number }[];
    canManage: boolean;
    documents?: SavedDocument[];
    documentTypes?: { code: string; label: string }[];
    canUploadDocuments?: boolean;
}>();

interface SavedDocument {
    id: number;
    document_type: string;
    original_name: string;
    url: string;
}

const { t } = useI18n();
const { can } = usePermission();

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.buildings'), href: '/rental/buildings' },
    { title: props.building.name, href: '#' },
]);

const floorForm = useForm({ level_no: '' as string | number, name: '' });

const addFloor = () =>
    floorForm.post(route('rental.buildings.floors.store', props.building.id), {
        preserveScroll: true,
        onSuccess: () => floorForm.reset(),
    });

const removeFloor = (id: number) => {
    if (confirm(t('common.confirm_delete'))) {
        router.delete(route('rental.buildings.floors.destroy', [props.building.id, id]), { preserveScroll: true });
    }
};

const removeBuilding = () => {
    if (confirm(t('common.confirm_delete'))) router.delete(route('rental.buildings.destroy', props.building.id));
};
</script>

<template>
    <Head :title="building.name" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ building.name }} <span class="font-mono text-sm text-muted-foreground">{{ building.code }}</span></h1>
                    <p class="text-sm text-muted-foreground">
                        {{ t(`enums.building_type.${building.type}`) }} · {{ t(`enums.ownership.${building.ownership_type}`) }} ·
                        {{ t(`enums.lifecycle.${building.lifecycle_status}`) }}
                    </p>
                    <p v-if="building.address || building.area" class="text-sm">{{ [building.address, building.area].filter(Boolean).join(', ') }}</p>
                </div>
                <div class="flex gap-2">
                    <Button v-if="can('rental.buildings.units')" as-child variant="outline">
                        <Link :href="route('rental.units.index', { building_id: building.id })">{{ t('nav.rental.units') }}</Link>
                    </Button>
                    <Button v-if="can('rental.buildings.edit')" as-child variant="outline">
                        <Link :href="route('rental.buildings.edit', building.id)">{{ t('common.edit') }}</Link>
                    </Button>
                    <Button v-if="can('rental.buildings.delete')" variant="destructive" @click="removeBuilding">{{ t('common.delete') }}</Button>
                </div>
            </div>

            <Card>
                <CardHeader>
                    <CardTitle>{{ t('buildings.floors') }}</CardTitle>
                </CardHeader>
                <CardContent class="p-0">
                    <table class="w-full text-sm">
                        <thead class="border-y bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('buildings.level_no') }}</th>
                                <th class="px-4 py-2">{{ t('common.name') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('buildings.units') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('buildings.occupied') }}</th>
                                <th v-if="can('rental.buildings.delete_floor')" class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="f in floors" :key="f.id" class="border-b last:border-0">
                                <td class="px-4 py-2">{{ f.level_no }}</td>
                                <td class="px-4 py-2 font-medium">{{ f.name }}</td>
                                <td class="px-4 py-2 text-right">{{ f.units_count }}</td>
                                <td class="px-4 py-2 text-right">{{ f.occupied_count }}</td>
                                <td v-if="can('rental.buildings.delete_floor')" class="px-4 py-2 text-right">
                                    <Button size="sm" variant="ghost" :disabled="f.units_count > 0" @click="removeFloor(f.id)">{{ t('common.delete') }}</Button>
                                </td>
                            </tr>
                            <tr v-if="floors.length === 0">
                                <td colspan="5" class="px-4 py-6 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>

                    <form v-if="can('rental.buildings.add_floor')" class="flex flex-wrap items-end gap-3 border-t p-4" @submit.prevent="addFloor">
                        <FormField :label="t('buildings.level_no')" for="level_no" :error="floorForm.errors.level_no">
                            <Input id="level_no" type="number" v-model="floorForm.level_no" required class="w-32" />
                        </FormField>
                        <FormField :label="t('buildings.floor_name')" for="floor_name" :error="floorForm.errors.name">
                            <Input id="floor_name" v-model="floorForm.name" class="w-48" />
                        </FormField>
                        <Button type="submit" :disabled="floorForm.processing">{{ t('buildings.add_floor') }}</Button>
                    </form>
                </CardContent>
            </Card>

            <AttachedDocuments
                owner="building"
                :owner-id="building.id"
                :documents="documents"
                :document-types="documentTypes"
                :can-upload="canUploadDocuments"
            />
        </div>
    </AppLayout>
</template>
