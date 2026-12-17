<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';

defineProps<{
    label: string;
    for?: string;
    error?: string;
}>();
</script>

<template>
    <div class="grid gap-1">
        <Label :for="$props.for">{{ label }}</Label>
        <slot />
        <InputError :message="error" />
    </div>
</template>
