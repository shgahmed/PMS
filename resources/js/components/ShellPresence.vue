<script setup lang="ts">
import { useShellPresence } from '@/composables/useShellPresence';

useShellPresence();
</script>

<template>
    <div class="ep-shell-backdrop pointer-events-none fixed inset-0 z-0" aria-hidden="true">
        <div class="ep-shell-glow absolute inset-0" />
    </div>
</template>
