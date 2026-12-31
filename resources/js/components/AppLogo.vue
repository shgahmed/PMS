<script setup lang="ts">
interface Props {
    class?: string;
    inverted?: boolean;
}

withDefaults(defineProps<Props>(), { inverted: false });
</script>

<template>
    <div
        class="flex aspect-square size-10 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-[#9b1c2e] shadow-[0_10px_20px_-10px_rgba(155,28,46,0.65)] ring-2"
        :class="inverted ? 'ring-white/25' : 'ring-[#9b1c2e]/15'"
    >
        <img src="/images/logo-ep.jpg" alt="Elegant Properties" class="h-full w-full object-cover" />
    </div>
    <div class="ml-2.5 grid min-w-0 flex-1 text-left leading-tight">
        <span class="text-lg font-black uppercase leading-none tracking-[0.28em]" :class="inverted ? 'text-white' : 'text-slate-900'">{{ $t('app.tagline') }}</span>
        <span class="mt-1 truncate text-[11px] font-semibold" :class="inverted ? 'text-white/80' : 'text-[#9b1c2e]/80'">{{ $t('app.company') }}</span>
    </div>
</template>
