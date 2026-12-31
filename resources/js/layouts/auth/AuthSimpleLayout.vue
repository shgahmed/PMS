<script setup lang="ts">
import LanguageSwitcher from '@/components/LanguageSwitcher.vue';
import { Link } from '@inertiajs/vue3';

defineProps<{
    title?: string;
    description?: string;
}>();
</script>

<template>
    <div class="relative flex min-h-svh flex-col items-center justify-center gap-6 bg-background p-6 md:p-10">
        <div class="absolute right-4 top-4"><LanguageSwitcher /></div>
        <div class="w-full max-w-sm">
            <div class="flex flex-col gap-8">
                <div class="flex flex-col items-center gap-4">
                    <Link :href="route('home')" class="flex flex-col items-center gap-2 font-medium">
                        <div class="mb-1 flex h-16 w-16 items-center justify-center overflow-hidden rounded-xl bg-[#9b1c2e] shadow-md">
                            <img src="/images/logo-ep.jpg" alt="Elegant Properties" class="h-full w-full object-cover" />
                        </div>
                        <div class="text-center">
                            <div class="text-xl font-black uppercase tracking-[0.28em]">{{ $t('app.tagline') }}</div>
                            <div class="text-xs font-semibold text-muted-foreground">{{ $t('app.company') }}</div>
                        </div>
                        <span class="sr-only">{{ title }}</span>
                    </Link>
                    <div class="space-y-2 text-center">
                        <h1 class="text-xl font-medium">{{ title }}</h1>
                        <p class="text-center text-sm text-muted-foreground">{{ description }}</p>
                    </div>
                </div>
                <slot />
            </div>
        </div>
    </div>
</template>
