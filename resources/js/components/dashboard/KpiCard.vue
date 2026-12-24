<script setup lang="ts">
import { computed, type Component } from 'vue';

const props = withDefaults(
    defineProps<{
        label: string;
        icon: Component;
        tone?: 'indigo' | 'violet' | 'emerald' | 'amber' | 'rose';
        pill?: 'good' | 'bad' | 'warn' | 'info';
        clickable?: boolean;
    }>(),
    { tone: 'indigo', pill: 'good', clickable: false },
);

const emit = defineEmits<{ open: [] }>();

const tones = {
    indigo: {
        box: 'from-[rgba(155,28,46,0.07)] border-[rgba(155,28,46,0.2)] dark:from-[rgba(155,28,46,0.18)] dark:border-[rgba(155,28,46,0.3)]',
        icon: 'bg-[rgba(155,28,46,0.12)] text-[#9b1c2e] dark:bg-[rgba(155,28,46,0.3)] dark:text-rose-200',
    },
    violet: {
        box: 'from-rose-50 border-rose-200 dark:from-rose-500/15 dark:border-rose-500/30',
        icon: 'bg-rose-100 text-[#9b1c2e] dark:bg-rose-500/25 dark:text-rose-200',
    },
    emerald: {
        box: 'from-emerald-50 border-emerald-200 dark:from-emerald-500/15 dark:border-emerald-500/30',
        icon: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/25 dark:text-emerald-200',
    },
    amber: {
        box: 'from-amber-50 border-amber-200 dark:from-amber-500/15 dark:border-amber-500/30',
        icon: 'bg-amber-100 text-amber-800 dark:bg-amber-500/25 dark:text-amber-200',
    },
    rose: {
        box: 'from-rose-50 border-rose-200 dark:from-rose-500/15 dark:border-rose-500/30',
        icon: 'bg-rose-100 text-rose-800 dark:bg-rose-500/25 dark:text-rose-200',
    },
};
const pills = {
    good: 'bg-emerald-100 text-emerald-900 dark:bg-emerald-500/20 dark:text-emerald-200',
    bad: 'bg-rose-100 text-rose-900 dark:bg-rose-500/20 dark:text-rose-200',
    warn: 'bg-amber-100 text-amber-950 dark:bg-amber-500/20 dark:text-amber-200',
    info: 'bg-[rgba(155,28,46,0.12)] text-[#7a1624] dark:bg-[rgba(155,28,46,0.25)] dark:text-rose-200',
};
const t = computed(() => tones[props.tone]);
</script>

<template>
    <component
        :is="clickable ? 'button' : 'div'"
        :type="clickable ? 'button' : undefined"
        class="flex w-full flex-col rounded-2xl border bg-gradient-to-br to-white p-4 text-left shadow-[0_4px_20px_-8px_rgba(155,28,46,0.12)] transition hover:-translate-y-0.5 hover:shadow-[0_8px_28px_-8px_rgba(155,28,46,0.22)] dark:to-transparent"
        :class="[t.box, clickable ? 'cursor-pointer' : '']"
        @click="clickable && emit('open')"
    >
        <div class="grid h-9 w-9 place-items-center rounded-xl" :class="t.icon">
            <component :is="icon" class="h-[18px] w-[18px]" stroke-width="2.25" />
        </div>
        <div class="mt-3 truncate text-[28px] font-extrabold leading-none tabular-nums tracking-tight text-slate-900 dark:text-white">
            <slot />
        </div>
        <div class="mt-2 truncate text-sm font-semibold text-slate-700 dark:text-slate-200">{{ label }}</div>
        <div v-if="$slots.pill" class="mt-3">
            <span class="inline-flex max-w-full items-center gap-1 truncate rounded-md px-2 py-0.5 text-xs font-semibold" :class="pills[pill]">
                <slot name="pill" />
            </span>
        </div>
    </component>
</template>
