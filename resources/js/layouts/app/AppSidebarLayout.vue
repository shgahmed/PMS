<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import FlashMessages from '@/components/FlashMessages.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import InstallPrompt from '@/components/InstallPrompt.vue';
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
        <AppSidebar />
        <AppContent variant="sidebar" class="md:peer-data-[variant=floating]:mr-2.5 md:peer-data-[variant=floating]:mt-2.5 md:peer-data-[variant=floating]:mb-2.5 md:peer-data-[variant=floating]:overflow-hidden md:peer-data-[variant=floating]:rounded-2xl md:peer-data-[variant=floating]:border md:peer-data-[variant=floating]:border-[#9b1c2e]/10 md:peer-data-[variant=floating]:bg-white/85 md:peer-data-[variant=floating]:shadow-[0_24px_60px_-28px_rgba(90,12,28,0.28),0_8px_24px_-16px_rgba(90,12,28,0.12)] md:peer-data-[variant=floating]:backdrop-blur-md">
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <FlashMessages />
            <div class="flex-1">
                <slot />
            </div>
        </AppContent>
        <InstallPrompt />
    </AppShell>
</template>
