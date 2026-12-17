<script setup lang="ts">
import LanguageSwitcher from '@/components/LanguageSwitcher.vue';
import UserInfo from '@/components/UserInfo.vue';
import UserMenuContent from '@/components/UserMenuContent.vue';
import { Breadcrumb, BreadcrumbItem, BreadcrumbLink, BreadcrumbList, BreadcrumbPage, BreadcrumbSeparator } from '@/components/ui/breadcrumb';
import { DropdownMenu, DropdownMenuContent, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { SidebarTrigger } from '@/components/ui/sidebar';
import type { BreadcrumbItemType, SharedData, User } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { Bell, ChevronDown } from 'lucide-vue-next';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{
    breadcrumbs?: BreadcrumbItemType[];
}>();

const { t } = useI18n();
const page = usePage<SharedData>();
const user = computed(() => page.props.auth.user as User);
const alertsUnread = computed(() => Number((page.props as any).alertsUnread ?? 0));

const headerBtn =
    'relative inline-flex h-9 items-center gap-2 rounded-lg border border-white/15 bg-white/5 px-2.5 text-sm font-medium text-sidebar-foreground/90 transition hover:bg-white/10 hover:text-white';
</script>

<template>
    <header
        class="relative flex h-16 shrink-0 items-center gap-2 border-b border-sidebar-border bg-sidebar px-6 text-sidebar-foreground transition-[width,height] ease-linear group-has-[[data-collapsible=icon]]/sidebar-wrapper:h-12 print:hidden md:px-4"
    >
        <div class="relative z-10 flex min-w-0 items-center gap-2">
            <SidebarTrigger class="-ml-1 text-sidebar-foreground hover:bg-sidebar-accent hover:text-sidebar-accent-foreground" />
            <template v-if="breadcrumbs.length > 0">
                <Breadcrumb>
                    <BreadcrumbList class="text-sidebar-foreground/70">
                        <template v-for="(item, index) in breadcrumbs" :key="index">
                            <BreadcrumbItem>
                                <template v-if="index === breadcrumbs.length - 1">
                                    <BreadcrumbPage class="text-sidebar-foreground">{{ item.title }}</BreadcrumbPage>
                                </template>
                                <template v-else>
                                    <BreadcrumbLink :href="item.href" class="text-sidebar-foreground/70 hover:text-sidebar-foreground">
                                        {{ item.title }}
                                    </BreadcrumbLink>
                                </template>
                            </BreadcrumbItem>
                            <BreadcrumbSeparator v-if="index !== breadcrumbs.length - 1" class="text-sidebar-foreground/40" />
                        </template>
                    </BreadcrumbList>
                </Breadcrumb>
            </template>
        </div>

        <div class="pointer-events-none absolute inset-0 z-0 flex items-center justify-center">
            <div class="text-center leading-tight">
                <div class="text-base font-bold tracking-[0.18em] text-white md:text-lg">{{ t('app.name') }}</div>
                <div class="hidden text-[11px] font-medium tracking-wide text-sidebar-foreground/70 sm:block">{{ t('app.tagline') }}</div>
            </div>
        </div>

        <div class="relative z-10 ml-auto flex items-center gap-2">
            <Link :href="'/alerts'" :class="headerBtn" :title="t('nav.alerts')">
                <Bell class="h-4 w-4" />
                <span class="hidden sm:inline">{{ t('nav.alerts') }}</span>
                <span
                    v-if="alertsUnread > 0"
                    class="absolute -right-1 -top-1 grid h-4 min-w-4 place-items-center rounded-full bg-rose-500 px-1 text-[10px] font-bold text-white ring-2 ring-sidebar"
                >
                    {{ alertsUnread > 99 ? '99+' : alertsUnread }}
                </span>
            </Link>

            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <button type="button" :class="headerBtn" class="max-w-[240px]">
                        <UserInfo :user="user" />
                        <span class="hidden truncate lg:inline">{{ t('nav.profile_settings') }}</span>
                        <ChevronDown class="h-3.5 w-3.5 shrink-0 opacity-70" />
                    </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent class="min-w-56 rounded-lg" align="end" :side-offset="8">
                    <UserMenuContent :user="user" />
                </DropdownMenuContent>
            </DropdownMenu>

            <LanguageSwitcher variant="sidebar" />
        </div>
    </header>
</template>
