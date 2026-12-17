<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

interface Props {
    className?: HTMLAttributes['class'];
}

defineProps<Props>();
</script>

<template>
    <!-- Building mark from the Elegant Properties logo (white on transparent) -->
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" :class="className" v-bind="$attrs" fill="currentColor" aria-hidden="true">
        <path d="M8 42V28h7v14H8zm10.5 0V22h8v20h-8zM30 46V14h10.5l4.5 6.5V46H30zm14.5-4V24H52v18h-7.5z" />
        <path d="M34.25 46V28.5c0-1.2.9-2.1 2-2.1s2 .9 2 2.1V46h-4z" opacity=".35" />
        <path d="M4 50.5c8 5.5 20 8.5 28 8.5s20-3 28-8.5H4z" />
    </svg>
</template>
