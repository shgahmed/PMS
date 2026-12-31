<script setup lang="ts">
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const page = usePage<SharedData>();
const pad = computed(() => page.props.companyPad);
const contact = computed(() => [pad.value?.phone, pad.value?.email].filter(Boolean).join('  ·  '));
</script>

<template>
    <header v-if="pad" class="ep-print-pad">
        <img :src="pad.logo_url" :alt="pad.name" class="ep-print-pad-logo" />
        <div class="ep-print-pad-copy">
            <div class="ep-print-pad-name">{{ pad.name }}</div>
            <div>Address: {{ pad.address || '—' }}</div>
            <div>Contact: {{ contact || '—' }}</div>
            <div v-if="pad.tax_id">Tax ID: {{ pad.tax_id }}</div>
        </div>
    </header>
</template>
