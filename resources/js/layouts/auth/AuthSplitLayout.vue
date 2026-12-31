<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';

const page = usePage();
const quote = page.props.quote;

defineProps<{
    title?: string;
    description?: string;
}>();
</script>

<template>
    <div class="relative grid h-dvh flex-col items-center justify-center px-8 sm:px-0 lg:max-w-none lg:grid-cols-2 lg:px-0">
        <div class="relative hidden h-full flex-col bg-muted p-10 text-white dark:border-r lg:flex">
            <div class="absolute inset-0 bg-zinc-900" />
            <Link :href="route('home')" class="relative z-20 flex items-center gap-3 text-lg font-medium">
                <div class="flex h-10 w-10 items-center justify-center overflow-hidden rounded-lg bg-[#9b1c2e]">
                    <img src="/images/logo-ep.jpg" alt="Elegant Properties" class="h-full w-full object-cover" />
                </div>
                <div class="leading-tight">
                    <div class="text-lg font-black uppercase tracking-[0.28em] text-white">{{ $t('app.tagline') }}</div>
                    <div class="text-xs font-semibold text-white/80">{{ $t('app.company') }}</div>
                </div>
            </Link>
            <div v-if="quote" class="relative z-20 mt-auto">
                <blockquote class="space-y-2">
                    <p class="text-lg">&ldquo;{{ quote.message }}&rdquo;</p>
                    <footer class="text-sm text-neutral-300">{{ quote.author }}</footer>
                </blockquote>
            </div>
        </div>
        <div class="lg:p-8">
            <div class="mx-auto flex w-full flex-col justify-center space-y-6 sm:w-[350px]">
                <div class="flex flex-col space-y-2 text-center">
                    <h1 class="text-xl font-medium tracking-tight" v-if="title">{{ title }}</h1>
                    <p class="text-sm text-muted-foreground" v-if="description">{{ description }}</p>
                </div>
                <slot />
            </div>
        </div>
    </div>
</template>
