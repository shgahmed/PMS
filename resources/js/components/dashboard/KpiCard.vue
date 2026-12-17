<script setup lang="ts">
import { computed, type Component } from 'vue';

const props = withDefaults(
    defineProps<{
        label: string;
        icon: Component;
        tone?: 'indigo' | 'violet' | 'emerald' | 'amber' | 'rose';
        pill?: 'good' | 'bad' | 'warn' | 'info';
    }>(),
    { tone: 'indigo', pill: 'good' },
);

const tones = {
    indigo: { box: 'from-indigo-50 border-indigo-100 dark:from-indigo-500/10 dark:border-indigo-500/20', icon: 'bg-indigo-100 text-indigo-600 dark:bg-indigo-500/20 dark:text-indigo-300', num: '' },
    violet: { box: 'from-violet-50 border-violet-100 dark:from-violet-500/10 dark:border-violet-500/20', icon: 'bg-violet-100 text-violet-600 dark:bg-violet-500/20 dark:text-violet-300', num: '' },
    emerald: { box: 'from-emerald-50 border-emerald-100 dark:from-emerald-500/10 dark:border-emerald-500/20', icon: 'bg-emerald-100 text-emerald-600 dark:bg-emerald-500/20 dark:text-emerald-300', num: '' },
    amber: { box: 'from-amber-50 border-amber-100 dark:from-amber-500/10 dark:border-amber-500/20', icon: 'bg-amber-100 text-amber-600 dark:bg-amber-500/20 dark:text-amber-300', num: '' },
    rose: { box: 'from-rose-50 border-rose-100 dark:from-rose-500/10 dark:border-rose-500/20', icon: 'bg-rose-100 text-rose-600 dark:bg-rose-500/20 dark:text-rose-300', num: 'text-rose-700 dark:text-rose-300' },
};
const pills = {
    good: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
    bad: 'bg-rose-100 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300',
    warn: 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300',
    info: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300',
};
const t = computed(() => tones[props.tone]);
</script>

<template>
    <div class="flex flex-col rounded-2xl border bg-gradient-to-br to-white p-4 shadow-[0_4px_20px_-8px_rgba(67,56,202,0.15)] transition hover:-translate-y-0.5 hover:shadow-[0_8px_28px_-8px_rgba(67,56,202,0.25)] dark:to-transparent" :class="t.box">
        <div class="grid h-9 w-9 place-items-center rounded-xl" :class="t.icon"><component :is="icon" class="h-[18px] w-[18px]" /></div>
        <div class="mt-3 truncate text-[26px] font-bold leading-none tabular-nums tracking-tight" :class="t.num"><slot /></div>
        <div class="mt-1.5 truncate text-[13px] text-muted-foreground">{{ label }}</div>
        <div v-if="$slots.pill" class="mt-3">
            <span class="inline-flex max-w-full items-center gap-1 truncate rounded-md px-2 py-0.5 text-[11px] font-medium" :class="pills[pill]"><slot name="pill" /></span>
        </div>
    </div>
</template>
