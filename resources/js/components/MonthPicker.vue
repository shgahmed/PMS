<script setup lang="ts">
import { computed } from 'vue';

// Year + month selects: works in every browser (type="month" is missing in some).
const props = defineProps<{ modelValue: string; max?: string; years?: number }>();
const emit = defineEmits<{ 'update:modelValue': [value: string] }>();

const parts = computed(() => {
    const [y, m] = (props.modelValue || new Date().toISOString().slice(0, 7)).split('-');
    return { y: Number(y), m: Number(m) };
});
const maxYear = computed(() => (props.max ? Number(props.max.slice(0, 4)) : new Date().getFullYear() + 1));
const yearList = computed(() => Array.from({ length: props.years ?? 5 }, (_, i) => maxYear.value - i));
const monthList = computed(() => {
    const limit = props.max && Number(props.max.slice(0, 4)) === parts.value.y ? Number(props.max.slice(5, 7)) : 12;
    return Array.from({ length: limit }, (_, i) => i + 1);
});
const names = computed(() => Array.from({ length: 12 }, (_, i) => new Date(2000, i, 1).toLocaleDateString(undefined, { month: 'long' })));

const set = (y: number, m: number) => {
    if (props.max) {
        const cap = props.max;
        const v = `${y}-${String(m).padStart(2, '0')}`;
        if (v > cap) {
            emit('update:modelValue', cap);
            return;
        }
    }
    emit('update:modelValue', `${y}-${String(m).padStart(2, '0')}`);
};
</script>

<template>
    <div class="flex gap-2">
        <select class="h-9 flex-1 rounded-md border bg-background px-2 text-sm" :value="parts.m" @change="set(parts.y, Number(($event.target as HTMLSelectElement).value))">
            <option v-for="m in monthList" :key="m" :value="m">{{ names[m - 1] }}</option>
        </select>
        <select class="h-9 w-24 rounded-md border bg-background px-2 text-sm" :value="parts.y" @change="set(Number(($event.target as HTMLSelectElement).value), parts.m)">
            <option v-for="y in yearList" :key="y" :value="y">{{ y }}</option>
        </select>
    </div>
</template>
