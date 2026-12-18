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
            class="rounded-lg border border-slate-300 bg-white p-3 text-left transition hover:border-primary/40 hover:bg-primary/5 dark:border-border dark:bg-card"
            :class="model === c ? 'border-primary bg-primary/5 ring-1 ring-primary' : ''"
            @click="model = c"
        >
            <div class="font-semibold text-slate-900 dark:text-foreground">{{ t(`enums.building_type.${c}`) }}</div>
            <div class="mt-0.5 text-sm font-medium text-slate-600 dark:text-slate-300">{{ t(`category.${kind}.${c}`) }}</div>
        </button>
    </div>
</template>
