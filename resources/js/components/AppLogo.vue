<script setup lang="ts">
interface Props {
    class?: string;
}

defineProps<Props>();
</script>

<template>
    <div class="flex aspect-square size-10 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-[#9b1c2e] shadow-[0_10px_20px_-10px_rgba(155,28,46,0.65)] ring-2 ring-[#9b1c2e]/15">
        <img src="/images/logo-ep.jpg" alt="Elegant Properties" class="h-full w-full object-cover" />
    </div>
    <div class="ml-2.5 grid min-w-0 flex-1 text-left text-sm leading-tight">
        <span class="truncate font-extrabold leading-none tracking-tight text-slate-900">{{ $t('app.company') }}</span>
        <span class="mt-1 truncate text-xs font-semibold text-[#9b1c2e]/80">{{ $t('app.tagline') }}</span>
    </div>
</template>
