<script setup lang="ts">
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';

const page = usePage<SharedData>();
</script>

<template>
    <div v-if="page.props.flash?.success || page.props.flash?.error" class="px-4 pt-4 print:hidden">
        <p
            v-if="page.props.flash?.success"
            class="rounded-md bg-green-100 px-3 py-2 text-sm text-green-800 dark:bg-green-900/30 dark:text-green-300"
        >
            {{ page.props.flash.success }}
        </p>
        <p v-if="page.props.flash?.error" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800 dark:bg-red-900/30 dark:text-red-300">
            {{ page.props.flash.error }}
        </p>
    </div>
</template>
