<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

defineProps<{
    links: { url: string | null; label: string; active: boolean }[];
}>();
</script>

<template>
    <nav v-if="links.length > 3" class="flex flex-wrap items-center gap-1 p-3">
        <template v-for="(link, i) in links" :key="i">
            <Link
                v-if="link.url"
                :href="link.url"
                preserve-scroll
                class="rounded border px-3 py-1 text-sm"
                :class="link.active ? 'bg-primary text-primary-foreground' : 'hover:bg-accent'"
                v-html="link.label"
            />
            <span v-else class="rounded border px-3 py-1 text-sm opacity-40" v-html="link.label" />
        </template>
    </nav>
</template>
