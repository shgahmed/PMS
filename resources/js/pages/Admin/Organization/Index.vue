<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

interface PersonSlot {
    slot: number;
    user_id: number | null;
}

interface MatrixRow {
    type: string;
    group: string;
    enabled: boolean;
    persons: PersonSlot[];
}

interface UserOpt {
    id: number;
    name: string;
    email: string;
    has_signature: boolean;
    signature_url: string | null;
}

const props = defineProps<{
    organization: { name: string; phone: string | null; email: string | null; address: string | null; tax_id: string | null };
    matrix: MatrixRow[];
    users: UserOpt[];
    max_persons: number;
    min_persons: number;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.admin.organization'), href: '/admin/organization' },
]);

const q = ref('');
const form = useForm({
    name: props.organization.name,
    phone: props.organization.phone ?? '',
    email: props.organization.email ?? '',
    address: props.organization.address ?? '',
    tax_id: props.organization.tax_id ?? '',
    matrix: props.matrix.map((m) => ({
        type: m.type,
        enabled: m.enabled,
        persons: m.persons.map((p) => ({ user_id: p.user_id ? String(p.user_id) : '' })),
    })),
    signatures: {} as Record<string, File | null>,
});

const usersById = computed(() => Object.fromEntries(props.users.map((u) => [String(u.id), u])));

const filtered = computed(() => {
    const needle = q.value.trim().toLowerCase();
    return form.matrix
        .map((row, index) => ({ row, index }))
        .filter(({ row }) => {
            if (!needle) return true;
            const label = t(`enums.approval_type.${row.type}`).toLowerCase();
            const group = t(`org.group.${row.group}`, row.group).toLowerCase();
            return label.includes(needle) || group.includes(needle) || row.type.includes(needle);
        });
});

const filledCount = (row: (typeof form.matrix)[0]) => row.persons.filter((p) => p.user_id).length;

const onSig = (userId: string, ev: Event) => {
    const file = (ev.target as HTMLInputElement).files?.[0] ?? null;
    form.signatures[userId] = file;
};

const submit = () => {
    form
        .transform((data) => ({
            _method: 'put',
            name: data.name,
            phone: data.phone,
            email: data.email,
            address: data.address,
            tax_id: data.tax_id,
            matrix: data.matrix.map((m) => ({
                type: m.type,
                enabled: !!m.enabled,
                persons: m.persons.map((p) => ({ user_id: p.user_id ? Number(p.user_id) : null })),
            })),
            signatures: Object.fromEntries(Object.entries(data.signatures).filter(([, f]) => !!f)),
        }))
        .post(route('admin.organization.update'), { forceFormData: true, preserveScroll: true });
};
</script>

<template>
    <Head :title="t('nav.admin.organization')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" enctype="multipart/form-data" @submit.prevent="submit">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('nav.admin.organization') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('org.hint') }}</p>
                </div>
                <Button v-if="can('core.settings.save_organization')" type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
            </div>

            <Card>
                <CardHeader>
                    <CardTitle class="text-base">{{ t('org.profile') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-3 md:grid-cols-2">
                    <label class="text-sm">{{ t('org.name') }}<Input v-model="form.name" class="mt-1" /></label>
                    <label class="text-sm">{{ t('org.phone') }}<Input v-model="form.phone" class="mt-1" /></label>
                    <label class="text-sm">{{ t('org.email') }}<Input v-model="form.email" class="mt-1" /></label>
                    <label class="text-sm">{{ t('org.tax_id') }}<Input v-model="form.tax_id" class="mt-1" /></label>
                    <label class="text-sm md:col-span-2">{{ t('org.address') }}<Input v-model="form.address" class="mt-1" /></label>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle class="text-base">{{ t('org.approval_matrix') }}</CardTitle>
                    <p class="text-sm text-muted-foreground">{{ t('org.approval_matrix_hint', { min: min_persons }) }}</p>
                    <p class="mt-2 text-sm text-muted-foreground">{{ t('org.approval_matrix_wo_note') }}</p>
                </CardHeader>
                <CardContent class="flex flex-col gap-4">
                    <Input v-model="q" class="max-w-md" :placeholder="t('org.search_operations')" />

                    <div v-for="{ row, index } in filtered" :key="row.type" class="rounded-md border p-4">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <div class="font-medium">{{ t(`enums.approval_type.${row.type}`) }}</div>
                                <div class="text-xs text-muted-foreground">{{ t(`org.group.${row.group}`, row.group) }} · {{ row.type }}</div>
                            </div>
                            <label class="flex items-center gap-2 text-sm">
                                <input v-model="form.matrix[index].enabled" type="checkbox" class="h-4 w-4 rounded border" />
                                {{ t('org.enable_matrix') }}
                            </label>
                        </div>

                        <p v-if="form.errors[`matrix.${row.type}`]" class="mt-2 text-xs text-red-600">{{ form.errors[`matrix.${row.type}`] }}</p>
                        <p v-else-if="form.matrix[index].enabled && filledCount(form.matrix[index]) < min_persons" class="mt-2 text-xs text-amber-700">
                            {{ t('org.min_persons', { min: min_persons }) }}
                        </p>

                        <div v-if="form.matrix[index].enabled" class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <div v-for="(slot, si) in form.matrix[index].persons" :key="si" class="rounded border bg-muted/20 p-3">
                                <label class="mb-1 block text-xs font-medium text-muted-foreground">
                                    {{ t('org.approval_person', { n: si + 1 }) }}
                                    <span v-if="si < min_persons" class="text-red-600">*</span>
                                </label>
                                <FormSelect v-model="slot.user_id" :placeholder="t('org.none')">
                                    <option value="">{{ t('org.none') }}</option>
                                    <option v-for="u in users" :key="u.id" :value="String(u.id)">{{ u.name }}</option>
                                </FormSelect>

                                <div v-if="slot.user_id" class="mt-2 space-y-1">
                                    <div class="flex h-12 items-center justify-center rounded border border-dashed bg-white">
                                        <img
                                            v-if="usersById[slot.user_id]?.signature_url && !form.signatures[slot.user_id]"
                                            :src="usersById[slot.user_id].signature_url!"
                                            alt=""
                                            class="max-h-10 max-w-28 object-contain"
                                        />
                                        <span v-else-if="form.signatures[slot.user_id]" class="text-xs text-green-700">{{ t('org.signature_ready') }}</span>
                                        <span v-else class="text-xs text-amber-700">{{ t('org.signature_required') }}</span>
                                    </div>
                                    <input type="file" accept="image/png,image/jpeg,image/webp" class="block w-full text-xs" @change="onSig(slot.user_id, $event)" />
                                </div>
                            </div>
                        </div>
                    </div>

                    <p v-if="filtered.length === 0" class="py-6 text-center text-sm text-muted-foreground">{{ t('org.no_operations') }}</p>
                </CardContent>
            </Card>
        </form>
    </AppLayout>
</template>
