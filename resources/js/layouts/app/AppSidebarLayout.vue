<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import FlashMessages from '@/components/FlashMessages.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import InstallPrompt from '@/components/InstallPrompt.vue';
import PrintPad from '@/components/PrintPad.vue';
import ShellPresence from '@/components/ShellPresence.vue';
import type { BreadcrumbItemType } from '@/types';

interface Props {
    breadcrumbs?: BreadcrumbItemType[];
}

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});
</script>

<template>
    <AppShell variant="sidebar">
        <ShellPresence />
        <AppSidebar />
        <AppContent
            variant="sidebar"
            class="ep-content-panel relative z-[1] mx-2 mb-3 mt-2 h-fit w-auto overflow-hidden rounded-2xl border border-[#9b1c2e]/10 bg-white/90 shadow-[0_24px_60px_-28px_rgba(90,12,28,0.28),0_8px_24px_-16px_rgba(90,12,28,0.12)] backdrop-blur-md md:mr-3 md:mt-3"
        >
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <PrintPad />
            <FlashMessages />
            <div class="ep-content-body">
                <slot />
            </div>
        </AppContent>
        <InstallPrompt />
    </AppShell>
</template>
