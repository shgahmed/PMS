<script setup lang="ts">
import { cancelSidebarHoverClear, releaseSidebarPin, scheduleSidebarHoverClear, sidebarHoveredGroup } from '@/composables/sidebarHover';
import { cn } from '@/lib/utils';
import { onMounted, onUnmounted, ref, type HTMLAttributes } from 'vue';

const props = defineProps<{
    class?: HTMLAttributes['class'];
}>();

const root = ref<HTMLElement | null>(null);

onMounted(() => {
    if (!root.value) return;
    root.value.style.paddingTop = '';
    root.value.querySelectorAll<HTMLElement>('[data-sidebar="group"]').forEach((group) => {
        group.style.marginTop = '';
    });
});

onUnmounted(() => {
    cancelSidebarHoverClear();
    sidebarHoveredGroup.value = null;
    releaseSidebarPin();
});

function collapseHoveredGroup() {
    scheduleSidebarHoverClear();
}

function keepHoveredGroup() {
    cancelSidebarHoverClear();
}
</script>

<template>
    <div
        ref="root"
        data-sidebar="content"
        :class="cn('flex min-h-0 flex-1 flex-col gap-2 overflow-auto group-data-[collapsible=icon]:overflow-hidden', props.class)"
        @pointerenter="keepHoveredGroup"
        @pointerleave="collapseHoveredGroup"
    >
        <slot />
    </div>
</template>
