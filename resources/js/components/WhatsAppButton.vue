<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { MessageCircle } from 'lucide-vue-next';
import { useI18n } from 'vue-i18n';

/** Opens WhatsApp with the text already written; the person presses send. Shows nothing when there is no usable number. */
withDefaults(defineProps<{ href: string | null; compact?: boolean }>(), { compact: false });

const { t } = useI18n();
</script>

<template>
    <Button v-if="href" as-child size="sm" variant="outline" class="border-green-600 text-green-700 hover:bg-green-50 print:hidden" :title="t('whatsapp.send')">
        <a :href="href" target="_blank" rel="noopener noreferrer">
            <MessageCircle class="size-4" />
            <span v-if="!compact" class="ml-1">{{ t('whatsapp.button') }}</span>
        </a>
    </Button>
</template>
