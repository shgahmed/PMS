<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(defineProps<{ segments: { value: number; color: string }[]; stroke?: number }>(), { stroke: 13 });

const R = 40;
const C = 2 * Math.PI * R;
const total = computed(() => props.segments.reduce((s, x) => s + x.value, 0));
const arcs = computed(() => {
    let acc = 0;
    return props.segments
        .filter((s) => s.value > 0)
        .map((s) => {
            const len = total.value > 0 ? (s.value / total.value) * C : 0;
            const arc = { color: s.color, dash: `${Math.max(0, len - 1.5)} ${C - Math.max(0, len - 1.5)}`, offset: -acc };
            acc += len;
            return arc;
        });
});
</script>

<template>
    <div class="relative aspect-square w-full max-w-[190px]">
        <svg viewBox="0 0 100 100" class="h-full w-full -rotate-90">
            <circle cx="50" cy="50" :r="R" fill="none" stroke="currentColor" class="text-muted" :stroke-width="stroke" />
            <circle
                v-for="(a, i) in arcs"
                :key="i"
                cx="50"
                cy="50"
                :r="R"
                fill="none"
                :stroke="a.color"
                :stroke-width="stroke"
                stroke-linecap="butt"
                :stroke-dasharray="a.dash"
                :stroke-dashoffset="a.offset"
                class="transition-all duration-700"
            />
        </svg>
        <div class="absolute inset-0 grid place-items-center text-center"><div><slot /></div></div>
    </div>
</template>
