<script setup lang="ts">
import LanguageSwitcher from '@/components/LanguageSwitcher.vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Breadcrumb, BreadcrumbItem, BreadcrumbLink, BreadcrumbList, BreadcrumbPage, BreadcrumbSeparator } from '@/components/ui/breadcrumb';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useInitials } from '@/composables/useInitials';
import type { BreadcrumbItemType, SharedData, User } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { Bell, LogOut, Settings } from 'lucide-vue-next';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{
    breadcrumbs?: BreadcrumbItemType[];
}>();

const { t } = useI18n();
const { getInitials } = useInitials();
const page = usePage<SharedData>();
const user = computed(() => page.props.auth.user as User);
const alertsUnread = computed(() => Number((page.props as any).alertsUnread ?? 0));
const showAvatar = computed(() => !!user.value?.avatar);

const headerBtn =
    'relative inline-flex h-9 w-9 items-center justify-center rounded-xl border border-[#9b1c2e]/12 bg-gradient-to-b from-white to-[#faf5f6] text-slate-700 shadow-[0_6px_16px_-8px_rgba(90,12,28,0.35)] transition hover:-translate-y-0.5 hover:border-[#9b1c2e]/30 hover:bg-[#9b1c2e]/5 hover:text-[#9b1c2e] hover:shadow-[0_10px_22px_-10px_rgba(155,28,46,0.45)]';
</script>

<template>
    <header
        class="ep-app-header relative sticky top-0 z-20 flex h-[4.25rem] shrink-0 items-center gap-2 bg-gradient-to-b from-white via-white to-[#fbf7f8]/95 px-4 shadow-[0_12px_32px_-20px_rgba(90,12,28,0.35)] backdrop-blur-xl transition-[width,height] ease-linear group-has-[[data-collapsible=icon]]/sidebar-wrapper:h-14 print:hidden md:px-6"
    >
        <div class="pointer-events-none absolute inset-x-0 top-0 h-[2px] bg-gradient-to-r from-[#9b1c2e] via-[#c43a4f] to-transparent" />
        <div class="pointer-events-none absolute inset-x-0 bottom-0 h-[2px] bg-gradient-to-r from-[#9b1c2e] via-[#c43a4f] to-transparent" />

        <div class="relative z-10 flex min-w-0 items-center gap-2.5">
            <SidebarTrigger
                class="-ml-1 rounded-xl border border-[#9b1c2e]/12 bg-white text-slate-700 shadow-sm hover:bg-[#9b1c2e]/8 hover:text-[#9b1c2e]"
            />
            <template v-if="breadcrumbs.length > 0">
                <Breadcrumb>
                    <BreadcrumbList class="text-sm font-semibold text-slate-600">
                        <template v-for="(item, index) in breadcrumbs" :key="index">
                            <BreadcrumbItem>
                                <template v-if="index === breadcrumbs.length - 1">
                                    <BreadcrumbPage class="rounded-lg bg-[#9b1c2e]/8 px-2.5 py-1 font-bold text-[#9b1c2e]">
                                        {{ item.title }}
                                    </BreadcrumbPage>
                                </template>
                                <template v-else>
                                    <BreadcrumbLink :href="item.href" class="text-slate-600 hover:text-[#9b1c2e]">
                                        {{ item.title }}
                                    </BreadcrumbLink>
                                </template>
                            </BreadcrumbItem>
                            <BreadcrumbSeparator v-if="index !== breadcrumbs.length - 1" class="text-slate-400" />
                        </template>
                    </BreadcrumbList>
                </Breadcrumb>
            </template>
        </div>

        <div class="relative z-10 ml-auto flex items-center gap-2">
            <Link :href="'/alerts'" :class="headerBtn" :title="t('nav.alerts')" :aria-label="t('nav.alerts')">
                <Bell class="h-4 w-4" />
                <span
                    v-if="alertsUnread > 0"
                    class="absolute -right-1 -top-1 grid h-4 min-w-4 place-items-center rounded-full bg-[#9b1c2e] px-1 text-[10px] font-bold text-white ring-2 ring-white"
                >
                    {{ alertsUnread > 99 ? '99+' : alertsUnread }}
                </span>
            </Link>

            <Link :href="route('profile.edit')" :class="headerBtn" :title="user.name" :aria-label="user.name" class="!overflow-hidden !p-0">
                <Avatar class="h-9 w-9 rounded-xl">
                    <AvatarImage v-if="showAvatar" :src="user.avatar" :alt="user.name" />
                    <AvatarFallback class="rounded-xl bg-[#9b1c2e]/12 text-xs font-bold text-[#9b1c2e]">
                        {{ getInitials(user.name) }}
                    </AvatarFallback>
                </Avatar>
            </Link>

            <Link :href="route('profile.edit')" :class="headerBtn" :title="t('nav.profile_settings')" :aria-label="t('nav.profile_settings')">
                <Settings class="h-4 w-4" />
            </Link>

            <Link
                method="post"
                :href="route('logout')"
                as="button"
                :class="headerBtn"
                :title="t('nav.logout')"
                :aria-label="t('nav.logout')"
            >
                <LogOut class="h-4 w-4" />
            </Link>

            <div class="rounded-xl border border-[#9b1c2e]/12 bg-white/90 p-0.5 shadow-[0_6px_16px_-8px_rgba(90,12,28,0.28)]">
                <LanguageSwitcher />
            </div>
        </div>
    </header>
</template>
