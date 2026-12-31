<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{ status: string; overdue?: boolean }>();

// Same wording and colours as the PDF watermark in Modules/Rental/Support/BillPdf.php.
const marks: Record<string, { text: string; color: string }> = {
    draft: { text: 'DRAFT', color: '102, 110, 122' },
    issued: { text: 'ISSUED', color: '28, 79, 191' },
    partial: { text: 'PARTIALLY PAID', color: '204, 120, 5' },
    paid: { text: 'PAID', color: '22, 128, 72' },
    cancelled: { text: 'CANCELLED', color: '77, 77, 84' },
    overdue: { text: 'OVERDUE', color: '204, 28, 28' },
};

const mark = computed(() => marks[props.overdue ? 'overdue' : props.status]);
const style = computed(() =>
    mark.value
        ? {
              color: `rgba(${mark.value.color}, 0.2)`,
              fontSize: `min(148px, ${(110 / mark.value.text.length).toFixed(2)}cqi, ${(85 / (0.4 * mark.value.text.length + 0.9)).toFixed(2)}cqh)`,
          }
        : {},
);
</script>

<template>
    <div v-if="mark" class="ep-status-watermark" aria-hidden="true">
        <span :style="style">{{ mark.text }}</span>
    </div>
</template>
