<script setup lang="ts">
interface Props {
    class?: string;
}

defineProps<Props>();
</script>

<template>
    <div class="flex aspect-square size-9 shrink-0 items-center justify-center overflow-hidden rounded-md bg-[#c4121a]">
        <img src="/images/logo-ep.jpg" alt="Elegant Properties" class="h-full w-full object-cover" />
    </div>
    <div class="ml-2 grid min-w-0 flex-1 text-left text-sm leading-tight">
        <span class="truncate font-semibold leading-none">{{ $t('app.company') }}</span>
        <span class="mt-0.5 truncate text-[11px] text-sidebar-foreground/60">{{ $t('app.tagline') }}</span>
    </div>
</template>
