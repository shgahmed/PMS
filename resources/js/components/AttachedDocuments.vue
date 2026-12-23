<script setup lang="ts">
import DocumentUploadFields, { type DocumentRow, type SavedDocument } from '@/components/DocumentUploadFields.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { usePermission } from '@/composables/usePermission';
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    owner: string;
    ownerId: number;
    documents?: SavedDocument[];
    documentTypes?: { code: string; label: string }[];
    canUpload?: boolean;
}>();

const { t } = useI18n();

const form = useForm<{ documents: DocumentRow[] }>({
    documents: [{ type: '', file: null }],
});

const labels = computed(() => new Map((props.documentTypes ?? []).map((d) => [d.code, d.label])));
const typeLabel = (code: string) => t(`vault.cat.${code}`, labels.value.get(code) || code);
const hasFile = computed(() => form.documents.some((d) => d.file));
const { can } = usePermission();
const canDownload = computed(() => can(`${props.owner === 'property' ? 'core.properties' : 'rental.' + (props.owner === 'building' ? 'buildings' : props.owner + 's')}.document_download`));
const canUploadFiles = computed(() => props.canUpload && can(`${props.owner === 'property' ? 'core.properties' : 'rental.' + (props.owner === 'building' ? 'buildings' : props.owner + 's')}.document_upload`));

const upload = () => {
    form.post(route('attachments.store', { owner: props.owner, id: props.ownerId }), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            form.documents = [{ type: '', file: null }];
        },
    });
};
</script>

<template>
    <Card id="documents">
        <CardContent class="grid gap-3 pt-6 text-sm">
            <div class="font-medium">{{ t('props.documents') }}</div>
            <p v-if="!documents?.length" class="text-muted-foreground">{{ t('props.documents_empty_any') }}</p>
            <div v-for="doc in documents ?? []" :key="doc.id" class="flex flex-wrap items-center justify-between gap-2 border-b py-2 last:border-b-0">
                <div>
                    <div class="font-medium">{{ typeLabel(doc.document_type) }}</div>
                    <div class="text-xs text-muted-foreground">{{ doc.original_name }}</div>
                </div>
                <Button v-if="canDownload" as-child size="sm" variant="outline">
                    <a :href="doc.url" target="_blank">{{ t('vault.download') }}</a>
                </Button>
            </div>

            <form v-if="canUploadFiles" class="mt-2 border-t pt-3" @submit.prevent="upload">
                <DocumentUploadFields
                    v-model="form.documents"
                    :types="documentTypes"
                    :errors="form.errors as Record<string, string | undefined>"
                />
                <Button type="submit" size="sm" class="mt-3" :disabled="form.processing || !hasFile">{{ t('vault.upload') }}</Button>
            </form>
        </CardContent>
    </Card>
</template>
