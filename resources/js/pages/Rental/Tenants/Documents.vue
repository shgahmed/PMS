<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import { usePermission } from '@/composables/usePermission';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { FileText } from 'lucide-vue-next';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const { can } = usePermission();

interface Doc {
    id: number;
    type: string;
    title: string | null;
    original_name: string;
    mime: string;
    size: number;
    status: string;
    source: string;
    is_image: boolean;
    by: string | null;
    reviewer: string | null;
    review_note: string | null;
    at: string;
}

const props = defineProps<{
    tenant: { id: number; name: string; phone: string };
    documents: Doc[];
    types: string[];
    maxMb: number;
    canManage: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.tenants'), href: '/rental/tenants' },
    { title: t('docs.title_page'), href: '#' },
]);

const form = useForm({ type: '', title: '', file: null as File | null });
const pick = (e: Event) => (form.file = (e.target as HTMLInputElement).files?.[0] ?? null);
const submit = () => form.post(route('rental.tenants.documents.store', props.tenant.id), { forceFormData: true, preserveScroll: true, onSuccess: () => form.reset() });

const verify = (d: Doc) => router.post(route('rental.tenants.documents.verify', [props.tenant.id, d.id]), {}, { preserveScroll: true });
const reject = (d: Doc) => {
    const note = window.prompt(t('docs.reject_prompt'));
    if (note && note.trim()) router.post(route('rental.tenants.documents.reject', [props.tenant.id, d.id]), { note: note.trim() }, { preserveScroll: true });
};
const remove = (d: Doc) => confirm(t('common.confirm_delete')) && router.delete(route('rental.tenants.documents.destroy', [props.tenant.id, d.id]), { preserveScroll: true });
const kb = (n: number) => (n >= 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);
const tone = (s: string) => ({ verified: 'bg-green-100 text-green-800', rejected: 'bg-red-100 text-red-800' })[s] ?? 'bg-amber-100 text-amber-800';
</script>

<template>
    <Head :title="t('docs.title_page')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex items-center justify-between">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('docs.title_page') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ tenant.name }} · {{ tenant.phone }}</p>
                </div>
                <Button as-child variant="outline"><Link :href="route('rental.tenants.index')">{{ t('common.back') }}</Link></Button>
            </div>

            <Card v-if="can('rental.tenants.kyc_upload')">
                <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('docs.upload') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-3" @submit.prevent="submit">
                        <FormField :label="t('docs.type')" for="d_type" :error="form.errors.type">
                            <FormSelect id="d_type" v-model="form.type" :placeholder="t('common.select')" required>
                                <option v-for="x in types" :key="x" :value="x">{{ t(`enums.doc_type.${x}`) }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('docs.title')" for="d_title" :error="form.errors.title"><Input id="d_title" v-model="form.title" maxlength="150" /></FormField>
                        <FormField :label="`${t('docs.file')} (≤ ${maxMb} MB)`" for="d_file" :error="form.errors.file">
                            <input id="d_file" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" required class="w-full text-sm" @change="pick" />
                        </FormField>
                        <div class="md:col-span-3"><Button type="submit" :disabled="form.processing || !form.file">{{ t('docs.save') }}</Button></div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="p-0">
                    <div v-for="d in documents" :key="d.id" class="flex flex-wrap items-center justify-between gap-3 border-b px-4 py-3 last:border-0">
                        <div class="flex min-w-0 items-center gap-3">
                            <a v-if="d.is_image && can('rental.tenants.kyc_download')" :href="route('rental.tenants.documents.file', [tenant.id, d.id])" target="_blank" rel="noopener">
                                <img :src="route('rental.tenants.documents.file', [tenant.id, d.id])" alt="" class="size-12 rounded border object-cover" loading="lazy" />
                            </a>
                            <FileText v-else class="size-8 shrink-0 text-muted-foreground" />
                            <div class="min-w-0">
                                <a v-if="can('rental.tenants.kyc_download')" :href="route('rental.tenants.documents.file', [tenant.id, d.id])" target="_blank" rel="noopener" class="block truncate font-medium hover:underline">{{ d.title || t(`enums.doc_type.${d.type}`) }}</a>
                                <span v-else class="block truncate font-medium">{{ d.title || t(`enums.doc_type.${d.type}`) }}</span>
                                <div class="truncate text-xs text-muted-foreground">
                                    {{ t(`enums.doc_type.${d.type}`) }} · {{ d.original_name }} · {{ kb(d.size) }} · {{ d.at }} ·
                                    {{ d.source === 'tenant' ? t('docs.by_tenant') : t('docs.by_staff', { name: d.by ?? '—' }) }}
                                </div>
                                <div v-if="d.review_note" class="text-xs text-red-700">{{ d.review_note }}</div>
                            </div>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="rounded px-2 py-0.5 text-xs" :class="tone(d.status)">{{ t(`enums.doc_status.${d.status}`) }}</span>
                            <Button v-if="can('rental.tenants.kyc_review') && d.status !== 'verified'" size="sm" variant="outline" @click="verify(d)">{{ t('docs.accept') }}</Button>
                            <Button v-if="can('rental.tenants.kyc_review') && d.status === 'pending'" size="sm" variant="outline" @click="reject(d)">{{ t('docs.refuse') }}</Button>
                            <Button v-if="can('rental.tenants.kyc_delete')" size="sm" variant="ghost" @click="remove(d)">{{ t('common.delete') }}</Button>
                        </div>
                    </div>
                    <p v-if="documents.length === 0" class="px-4 py-8 text-center text-muted-foreground">{{ t('docs.none') }}</p>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
