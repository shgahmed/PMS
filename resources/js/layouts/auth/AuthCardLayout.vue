<script setup lang="ts">
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Link } from '@inertiajs/vue3';

defineProps<{
    title?: string;
    description?: string;
}>();
</script>

<template>
    <div class="flex min-h-svh flex-col items-center justify-center gap-6 bg-muted p-6 md:p-10">
        <div class="flex w-full max-w-md flex-col gap-6">
            <Link :href="route('home')" class="flex flex-col items-center gap-2 self-center font-medium">
                <div class="flex h-14 w-14 items-center justify-center overflow-hidden rounded-xl bg-[#9b1c2e] shadow-md">
                    <img src="/images/logo-ep.jpg" alt="Elegant Properties" class="h-full w-full object-cover" />
                </div>
                <div class="text-center">
                    <div class="text-lg font-black uppercase tracking-[0.28em]">{{ $t('app.tagline') }}</div>
                    <div class="text-xs font-semibold text-muted-foreground">{{ $t('app.company') }}</div>
                </div>
            </Link>

            <div class="flex flex-col gap-6">
                <Card class="rounded-xl">
                    <CardHeader class="px-10 pb-0 pt-8 text-center">
                        <CardTitle class="text-xl">{{ title }}</CardTitle>
                        <CardDescription>
                            {{ description }}
                        </CardDescription>
                    </CardHeader>
                    <CardContent class="px-10 py-8">
                        <slot />
                    </CardContent>
                </Card>
            </div>
        </div>
    </div>
</template>
