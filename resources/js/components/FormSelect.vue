<script setup lang="ts">
defineProps<{
    id?: string;
    placeholder?: string;
    disabled?: boolean;
}>();

const model = defineModel<string | number | null>();
</script>

<template>
    <select
        :id="id"
        v-model="model"
        :disabled="disabled"
        class="flex h-10 w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-900 shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50 dark:border-border dark:bg-card dark:text-foreground"
    >
        <option v-if="placeholder !== undefined" value="" class="bg-white font-semibold text-slate-900">{{ placeholder }}</option>
        <slot />
    </select>
</template>
