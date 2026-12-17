<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import PortalLayout from '@/layouts/PortalLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { FileText } from 'lucide-vue-next';
import { useI18n } from 'vue-i18n';

defineProps<{
    documents: { id: number; type: string; title: string | null; original_name: string; size: number; status: string; is_image: boolean; review_note: string | null; at: string; can_delete: boolean }[];
    types: string[];
    maxMb: number;
}>();

const { t } = useI18n();
const form = useForm({ type: '', title: '', file: null as File | null });
const pick = (e: Event) => (form.file = (e.target as HTMLInputElement).files?.[0] ?? null);
const submit = () => form.post(route('portal.documents.store'), { forceFormData: true, preserveScroll: true, onSuccess: () => form.reset() });
const remove = (id: number) => confirm(t('common.confirm_delete')) && router.delete(route('portal.documents.destroy', id), { preserveScroll: true });
const kb = (n: number) => (n >= 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);
const tone = (s: string) => ({ verified: 'bg-green-100 text-green-800', rejected: 'bg-red-100 text-red-800' })[s] ?? 'bg-amber-100 text-amber-800';
</script>

<template>
    <Head :title="t('portal.nav.documents')" />

    <PortalLayout>
        <h1 class="text-xl font-semibold">{{ t('portal.nav.documents') }}</h1>
        <p class="text-sm text-muted-foreground">{{ t('docs.portal_hint', { mb: maxMb }) }}</p>

        <Card>
            <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('docs.upload') }}</CardTitle></CardHeader>
            <CardContent>
                <form class="grid gap-3 md:grid-cols-2" @submit.prevent="submit">
                    <FormField :label="t('docs.type')" for="d_type" :error="form.errors.type">
                        <FormSelect id="d_type" v-model="form.type" :placeholder="t('common.select')" required>
                            <option v-for="x in types" :key="x" :value="x">{{ t(`enums.doc_type.${x}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('docs.title')" for="d_title" :error="form.errors.title"><Input id="d_title" v-model="form.title" maxlength="150" /></FormField>
                    <FormField :label="t('docs.file')" for="d_file" :error="form.errors.file" class="md:col-span-2">
                        <input id="d_file" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" required class="w-full text-sm" @change="pick" />
                    </FormField>
                    <div class="md:col-span-2"><Button type="submit" :disabled="form.processing || !form.file">{{ t('docs.send') }}</Button></div>
                </form>
            </CardContent>
        </Card>

        <Card>
            <CardContent class="p-0">
                <div v-for="d in documents" :key="d.id" class="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-3 last:border-0">
                    <div class="flex min-w-0 items-center gap-3">
                        <FileText class="size-5 shrink-0 text-muted-foreground" />
                        <div class="min-w-0">
                            <a :href="route('portal.documents.file', d.id)" target="_blank" rel="noopener" class="block truncate font-medium hover:underline">{{ d.title || t(`enums.doc_type.${d.type}`) }}</a>
                            <div class="truncate text-xs text-muted-foreground">{{ t(`enums.doc_type.${d.type}`) }} · {{ d.original_name }} · {{ kb(d.size) }} · {{ d.at }}</div>
                            <div v-if="d.review_note" class="text-xs text-red-700">{{ t('docs.refused_because', { note: d.review_note }) }}</div>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="rounded px-2 py-0.5 text-xs" :class="tone(d.status)">{{ t(`enums.doc_status.${d.status}`) }}</span>
                        <Button v-if="d.can_delete" size="sm" variant="ghost" @click="remove(d.id)">{{ t('common.delete') }}</Button>
                    </div>
                </div>
                <p v-if="documents.length === 0" class="px-4 py-8 text-center text-muted-foreground">{{ t('docs.none') }}</p>
            </CardContent>
        </Card>
    </PortalLayout>
</template>
