<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

export interface DocumentRow {
    type: string;
    file: File | null;
}

export interface SavedDocument {
    id: number;
    document_type: string;
    original_name: string;
    url: string;
}

const props = defineProps<{
    modelValue: DocumentRow[];
    types?: { code: string; label: string }[];
    saved?: SavedDocument[];
    errors?: Record<string, string | undefined>;
    hint?: string;
}>();

const emit = defineEmits<{ 'update:modelValue': [DocumentRow[]] }>();
const { t, locale } = useI18n();

const rows = computed({
    get: () => props.modelValue,
    set: (value) => emit('update:modelValue', value),
});

const typeLabel = (code: string) => {
    const match = props.types?.find((d) => d.code === code);
    return t(`vault.cat.${code}`, match?.label || code);
};

const optionLabel = (type: { code: string; label: string }) => {
    const translated = t(`vault.cat.${type.code}`, '');
    if (translated && locale.value === 'bn') return translated;
    return type.label || translated || type.code;
};

const addRow = () => emit('update:modelValue', [...props.modelValue, { type: '', file: null }]);

const removeRow = (index: number) => {
    const next = [...props.modelValue];
    if (next.length === 1) next[0] = { type: '', file: null };
    else next.splice(index, 1);
    emit('update:modelValue', next);
};

const pickFile = (index: number, event: Event) => {
    const input = event.target as HTMLInputElement;
    const next = props.modelValue.map((row, i) => (i === index ? { ...row, file: input.files?.[0] ?? null } : row));
    emit('update:modelValue', next);
};

const setType = (index: number, value: string) => {
    const next = props.modelValue.map((row, i) => (i === index ? { ...row, type: value } : row));
    emit('update:modelValue', next);
};

const errorFor = (index: number, field: 'type' | 'file') => props.errors?.[`documents.${index}.${field}`];
</script>

<template>
    <div>
        <div class="mb-1 text-sm font-medium">{{ t('props.documents') }}</div>
        <p class="mb-3 text-xs text-muted-foreground">{{ hint || t('props.documents_hint_all') }}</p>

        <div v-if="saved?.length" class="mb-3 grid gap-1 text-sm">
            <div class="text-xs text-muted-foreground">{{ t('props.documents_saved') }}</div>
            <a v-for="doc in saved" :key="doc.id" :href="doc.url" target="_blank" class="text-primary hover:underline">
                {{ typeLabel(doc.document_type) }} — {{ doc.original_name }}
            </a>
        </div>

        <div class="grid gap-3">
            <div v-for="(doc, index) in rows" :key="index" class="grid items-start gap-2 md:grid-cols-[14rem_1fr_auto]">
                <FormField :label="t('props.document_type')" :for="`doc_type_${index}`" :error="errorFor(index, 'type')">
                    <FormSelect
                        :id="`doc_type_${index}`"
                        :model-value="doc.type"
                        :placeholder="t('common.select')"
                        @update:model-value="setType(index, String($event ?? ''))"
                    >
                        <option v-for="type in types ?? []" :key="type.code" :value="type.code">{{ optionLabel(type) }}</option>
                    </FormSelect>
                </FormField>
                <FormField :label="t('props.document_file')" :for="`doc_file_${index}`" :error="errorFor(index, 'file')">
                    <Input
                        :id="`doc_file_${index}`"
                        type="file"
                        accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx"
                        @change="pickFile(index, $event)"
                    />
                </FormField>
                <Button type="button" variant="outline" class="md:mt-6" @click="removeRow(index)">{{ t('common.delete') }}</Button>
            </div>
        </div>
        <Button v-if="rows.length < 20" type="button" variant="outline" size="sm" class="mt-3" @click="addRow">
            {{ t('props.add_document') }}
        </Button>
        <p v-if="errors?.documents" class="mt-2 text-xs text-red-600">{{ errors.documents }}</p>
    </div>
</template>
