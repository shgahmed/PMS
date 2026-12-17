<script setup lang="ts">
import { useI18n } from 'vue-i18n';

/** Residential / Commercial / Mixed, as three big buttons. `kind` picks the hint text under each. */
defineProps<{ categories: string[]; kind: 'unit' | 'tenant' }>();
const model = defineModel<string>({ required: true });

const { t } = useI18n();
</script>

<template>
    <div class="grid gap-2 sm:grid-cols-3" role="radiogroup">
        <button
            v-for="c in categories"
            :key="c"
            type="button"
            role="radio"
            :aria-checked="model === c"
            class="rounded-lg border p-3 text-left transition hover:bg-muted/50"
            :class="model === c ? 'border-primary bg-primary/5 ring-1 ring-primary' : ''"
            @click="model = c"
        >
            <div class="font-medium">{{ t(`enums.building_type.${c}`) }}</div>
            <div class="text-xs text-muted-foreground">{{ t(`category.${kind}.${c}`) }}</div>
        </button>
    </div>
</template>
