<script setup lang="ts">
import { useI18n } from 'vue-i18n';

export interface SignatureRow {
    step: number;
    level: string | null;
    name: string;
    decided_at: string | null;
    note: string | null;
    signature_url: string | null;
}

defineProps<{
    signatures: SignatureRow[];
    title?: string;
}>();

const { t } = useI18n();
</script>

<template>
    <div v-if="signatures.length" class="rounded-md border px-4 py-4">
        <div class="mb-3 text-sm font-medium">{{ title || t('org.e_signatures') }}</div>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <div v-for="s in signatures" :key="`${s.step}-${s.name}`" class="flex flex-col items-start gap-1 border-t pt-3 sm:border-t-0 sm:border-l sm:pl-4 sm:pt-0 first:border-l-0 first:pl-0">
                <div class="flex h-16 w-40 items-center justify-center rounded border border-dashed bg-white">
                    <img v-if="s.signature_url" :src="s.signature_url" :alt="s.name" class="max-h-14 max-w-36 object-contain" />
                    <span v-else class="text-xs text-muted-foreground">{{ t('org.no_signature') }}</span>
                </div>
                <div class="text-sm font-medium">{{ s.name }}</div>
                <div class="text-xs text-muted-foreground">
                    <span v-if="s.level">{{ t(`enums.approval_level.${s.level}`, s.level) }} · </span>
                    {{ s.decided_at }}
                </div>
            </div>
        </div>
    </div>
</template>
