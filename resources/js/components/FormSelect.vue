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
        class="flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50"
    >
        <option v-if="placeholder !== undefined" :value="''">{{ placeholder }}</option>
        <slot />
    </select>
</template>
