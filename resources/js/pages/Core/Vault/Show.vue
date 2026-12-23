<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { FileText, Lock } from 'lucide-vue-next';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

interface Version {
    id: number;
    version_no: number;
    original_name: string;
    mime: string;
    size: number;
    note: string | null;
    by: string | null;
    at: string;
    opens: boolean;
}

const props = defineProps<{
    document: {
        id: number;
        title: string;
        category: string;
        reference_no: string | null;
        building: string | null;
        issued_on: string | null;
        expires_on: string | null;
        days_left: number | null;
        state: 'none' | 'valid' | 'expiring' | 'expired';
        confidential: boolean;
        remind_days: number;
        renewal_fee: number | null;
        last_fee_paid_on: string | null;
        fee_notes: string | null;
        notes: string | null;
        created_by: string | null;
        created_at: string;
    };
    versions: Version[];
    maxMb: number;
    canManage: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('docs.title'), href: '/documents' },
    { title: t('vault.title'), href: '/vault' },
    { title: props.document.title, href: '#' },
]);

const form = useForm({
    file: null as File | null,
    note: '',
    issued_on: '',
    expires_on: '',
    renewal_fee: '',
    last_fee_paid_on: '',
    fee_notes: '',
});
const pick = (e: Event) => (form.file = (e.target as HTMLInputElement).files?.[0] ?? null);
const submit = () => form.post(route('core.vault.version', props.document.id), { forceFormData: true, preserveScroll: true, onSuccess: () => form.reset() });
const remove = () => confirm(t('vault.confirm_delete')) && router.delete(route('core.vault.destroy', props.document.id));

const kb = (n: number) => (n >= 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);
const badge = computed(() => ({ none: 'bg-muted text-muted-foreground', valid: 'bg-green-100 text-green-800', expiring: 'bg-amber-100 text-amber-800', expired: 'bg-red-100 text-red-800' })[props.document.state]);
const left = computed(() => {
    const n = props.document.days_left;
    return n === null ? '' : n < 0 ? t('vault.expired_ago', { n: -n }) : t('vault.days_left', { n });
});
</script>

<template>
    <Head :title="document.title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="flex items-center gap-2 text-2xl font-semibold">
                        <Lock v-if="document.confidential" class="size-5 text-muted-foreground" :title="t('vault.confidential')" />{{ document.title }}
                    </h1>
                    <p class="text-sm text-muted-foreground">{{ [t(`vault.cat.${document.category}`), document.reference_no].filter(Boolean).join(' · ') }}</p>
                </div>
                <div class="flex gap-2">
                    <Button as-child variant="outline"><Link :href="route('core.vault.index')">{{ t('common.back') }}</Link></Button>
                    <Button v-if="can('core.vault.edit')" as-child variant="outline"><Link :href="route('core.vault.edit', document.id)">{{ t('common.edit') }}</Link></Button>
                    <Button v-if="can('core.vault.delete')" variant="outline" @click="remove">{{ t('common.delete') }}</Button>
                </div>
            </div>

            <Card>
                <CardContent class="grid gap-4 pt-6 text-sm md:grid-cols-4">
                    <div><div class="text-xs text-muted-foreground">{{ t('units.building') }}</div>{{ document.building ?? t('inventory.head_office') }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('vault.issued') }}</div>{{ document.issued_on ?? '—' }}</div>
                    <div>
                        <div class="text-xs text-muted-foreground">{{ t('vault.expires') }}</div>
                        {{ document.expires_on ?? '—' }}
                        <span class="ml-1 rounded-full px-2 py-0.5 text-xs" :class="badge">{{ t(`vault.state.${document.state}`) }}</span>
                        <div v-if="left" class="mt-0.5 text-xs text-muted-foreground">{{ left }}</div>
                    </div>
                    <div><div class="text-xs text-muted-foreground">{{ t('vault.remind_days') }}</div>{{ document.remind_days }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('vault.renewal_fee') }}</div>{{ document.renewal_fee != null ? document.renewal_fee.toLocaleString() : '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('vault.last_fee_paid_on') }}</div>{{ document.last_fee_paid_on ?? '—' }}</div>
                    <div v-if="document.fee_notes"><div class="text-xs text-muted-foreground">{{ t('vault.fee_notes') }}</div>{{ document.fee_notes }}</div>
                    <div v-if="document.notes" class="md:col-span-4"><div class="text-xs text-muted-foreground">{{ t('vault.notes') }}</div>{{ document.notes }}</div>
                    <div class="text-xs text-muted-foreground md:col-span-4">{{ t('vault.added_by', { name: document.created_by ?? '—', date: document.created_at }) }}</div>
                </CardContent>
            </Card>

            <Card v-if="can('core.vault.upload')">
                <CardHeader class="pb-2">
                    <CardTitle class="text-base">{{ t('vault.new_version') }}</CardTitle>
                    <p class="text-xs text-muted-foreground">{{ t('vault.new_version_hint') }}</p>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-4" @submit.prevent="submit">
                        <FormField :label="`${t('vault.file')} (≤ ${maxMb} MB)`" for="n_file" :error="form.errors.file" class="md:col-span-2">
                            <input id="n_file" type="file" required class="w-full text-sm" @change="pick" />
                        </FormField>
                        <FormField :label="t('vault.issued')" for="n_issued" :error="form.errors.issued_on"><Input id="n_issued" type="date" v-model="form.issued_on" /></FormField>
                        <FormField :label="t('vault.expires')" for="n_expires" :error="form.errors.expires_on"><Input id="n_expires" type="date" v-model="form.expires_on" /></FormField>
                        <FormField :label="t('vault.renewal_fee')" for="n_fee" :error="form.errors.renewal_fee"><Input id="n_fee" type="number" min="0" step="0.01" v-model="form.renewal_fee" /></FormField>
                        <FormField :label="t('vault.last_fee_paid_on')" for="n_fee_on" :error="form.errors.last_fee_paid_on"><Input id="n_fee_on" type="date" v-model="form.last_fee_paid_on" /></FormField>
                        <FormField :label="t('vault.fee_notes')" for="n_fee_notes" :error="form.errors.fee_notes"><Input id="n_fee_notes" v-model="form.fee_notes" maxlength="250" /></FormField>
                        <FormField :label="t('vault.version_note')" for="n_note" :error="form.errors.note" class="md:col-span-3"><Input id="n_note" v-model="form.note" maxlength="250" /></FormField>
                        <div class="flex items-end"><Button type="submit" :disabled="form.processing || !form.file">{{ t('vault.upload') }}</Button></div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('vault.versions') }}</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <div v-for="(v, i) in versions" :key="v.id" class="flex flex-wrap items-center justify-between gap-3 border-t px-4 py-3">
                        <div class="flex min-w-0 items-center gap-3">
                            <FileText class="size-8 shrink-0 text-muted-foreground" />
                            <div class="min-w-0">
                                <a v-if="can('core.vault.download')" :href="route('core.vault.file', [document.id, v.id])" target="_blank" rel="noopener" class="block truncate font-medium hover:underline">
                                    v{{ v.version_no }} · {{ v.original_name }}
                                    <span v-if="i === 0" class="ml-1 rounded bg-green-100 px-1.5 py-0.5 text-xs font-normal text-green-800">{{ t('vault.current') }}</span>
                                </a>
                                <span v-else class="block truncate font-medium">
                                    v{{ v.version_no }} · {{ v.original_name }}
                                    <span v-if="i === 0" class="ml-1 rounded bg-green-100 px-1.5 py-0.5 text-xs font-normal text-green-800">{{ t('vault.current') }}</span>
                                </span>
                                <div class="truncate text-xs text-muted-foreground">{{ kb(v.size) }} · {{ v.at }} · {{ v.by ?? '—' }}<template v-if="v.note"> · {{ v.note }}</template></div>
                            </div>
                        </div>
                        <Button v-if="can('core.vault.download')" as-child size="sm" variant="outline">
                            <a :href="route('core.vault.file', [document.id, v.id])" target="_blank" rel="noopener">{{ v.opens ? t('common.view') : t('vault.download') }}</a>
                        </Button>
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
