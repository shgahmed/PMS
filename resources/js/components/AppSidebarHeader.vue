<script setup lang="ts">
import LanguageSwitcher from '@/components/LanguageSwitcher.vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Breadcrumb, BreadcrumbItem, BreadcrumbLink, BreadcrumbList, BreadcrumbPage, BreadcrumbSeparator } from '@/components/ui/breadcrumb';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useInitials } from '@/composables/useInitials';
import type { BreadcrumbItemType, SharedData, User } from '@/types';
import { dashboardEditing } from '@/composables/useDashboardChrome';
import { Link, usePage } from '@inertiajs/vue3';
import { Bell, LogOut, Settings } from 'lucide-vue-next';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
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
const onDashboard = computed(() => page.url === '/dashboard' || page.url.startsWith('/dashboard?'));
const now = ref(new Date());
const headerEl = ref<HTMLElement | null>(null);
const inlineClock = ref(true);
let clock: ReturnType<typeof setInterval> | undefined;
let fitFrame = 0;
let headerResize: ResizeObserver | undefined;

const fitClock = () => {
    const header = headerEl.value;
    if (!header || !onDashboard.value || window.innerWidth < 768) {
        inlineClock.value = false;
        return;
    }
    const start = header.querySelector<HTMLElement>('[data-header-start]');
    const actions = header.querySelector<HTMLElement>('[data-header-actions]');
    if (!start || !actions) return;
    const probe = document.createElement('span');
    probe.textContent = dateLine.value.length >= timeLine.value.length ? dateLine.value : timeLine.value;
    probe.style.cssText = 'position:absolute;visibility:hidden;white-space:nowrap;font:600 14px ui-sans-serif,system-ui,sans-serif';
    header.appendChild(probe);
    const clockW = probe.getBoundingClientRect().width;
    probe.remove();
    const hr = header.getBoundingClientRect();
    const startEdge = (start.lastElementChild ?? start).getBoundingClientRect().right;
    const centerLeft = hr.left + hr.width / 2 - clockW / 2;
    const centerRight = centerLeft + clockW;
    const actionsLeft = hr.right - Number.parseFloat(getComputedStyle(header).paddingRight) - actions.scrollWidth;
    inlineClock.value = centerLeft >= startEdge + 12 && centerRight <= actionsLeft - 12;
};

const scheduleFit = () => {
    cancelAnimationFrame(fitFrame);
    fitFrame = requestAnimationFrame(() => fitClock());
};
const dateLine = computed(() =>
    now.value.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }),
);
const timeLine = computed(() => now.value.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit', second: '2-digit' }));

onMounted(() => {
    clock = setInterval(() => (now.value = new Date()), 1000);
    window.addEventListener('resize', scheduleFit);
    if (headerEl.value) {
        headerResize = new ResizeObserver(scheduleFit);
        headerResize.observe(headerEl.value);
    }
    nextTick(scheduleFit);
});
onUnmounted(() => {
    if (clock) clearInterval(clock);
    window.removeEventListener('resize', scheduleFit);
    headerResize?.disconnect();
    cancelAnimationFrame(fitFrame);
});
watch(onDashboard, (here) => {
    if (!here) dashboardEditing.value = false;
    nextTick(scheduleFit);
});
watch(dateLine, () => nextTick(scheduleFit));

const headerBtn =
    'relative inline-flex h-9 w-9 items-center justify-center rounded-xl border border-white/15 bg-white/10 text-white transition hover:-translate-y-0.5 hover:border-white/30 hover:bg-white/20';
</script>

<template>
    <header
        ref="headerEl"
        class="ep-app-header relative sticky top-0 z-20 flex min-h-14 shrink-0 flex-wrap items-center gap-2 px-3 py-2 transition-[width,height] ease-linear print:hidden sm:px-4 md:min-h-[4.25rem] md:px-6 md:py-0"
        :class="onDashboard && !inlineClock ? 'md:flex-wrap' : 'md:flex-nowrap'"
    >
        <div data-header-start class="relative z-10 flex min-w-0 flex-1 items-center gap-2">
            <SidebarTrigger
                class="-ml-1 rounded-xl border border-white/15 bg-white/10 text-white transition duration-200 hover:-translate-y-0.5 hover:bg-white/20 hover:text-white"
            />
            <template v-if="breadcrumbs.length > 0">
                <Breadcrumb class="min-w-0">
                    <BreadcrumbList class="flex-nowrap overflow-x-auto text-sm font-semibold text-white/80">
                        <template v-for="(item, index) in breadcrumbs" :key="index">
                            <BreadcrumbItem>
                                <template v-if="index === breadcrumbs.length - 1">
                                    <BreadcrumbPage class="rounded-lg bg-white/12 px-2.5 py-1 font-bold text-white">
                                        {{ item.title }}
                                    </BreadcrumbPage>
                                </template>
                                <template v-else>
                                    <BreadcrumbLink :href="item.href" class="text-white/80 hover:text-white">
                                        {{ item.title }}
                                    </BreadcrumbLink>
                                </template>
                            </BreadcrumbItem>
                            <BreadcrumbSeparator v-if="index !== breadcrumbs.length - 1" class="text-white/45" />
                        </template>
                    </BreadcrumbList>
                </Breadcrumb>
            </template>
        </div>

        <time
            v-if="onDashboard"
            data-header-clock
            class="pointer-events-none z-10 hidden flex-col items-center text-center leading-tight text-white md:flex"
            :class="inlineClock ? 'absolute left-1/2 top-1/2 -translate-x-1/2 -translate-y-1/2' : 'order-last w-full pb-2'"
            :datetime="now.toISOString()"
        >
            <span class="text-sm font-semibold">{{ dateLine }}</span>
            <span class="text-xs font-medium tabular-nums">{{ timeLine }}</span>
        </time>
        <time v-if="onDashboard" class="relative z-10 flex w-full flex-col items-center text-center leading-tight text-white md:hidden" :datetime="now.toISOString()">
            <span class="text-xs font-semibold">{{ dateLine }}</span>
            <span class="text-[11px] font-medium tabular-nums">{{ timeLine }}</span>
        </time>

        <div data-header-actions class="relative z-10 ml-auto flex max-w-full flex-wrap items-center justify-end gap-1.5 md:flex-nowrap sm:gap-2">
            <Link :href="'/alerts'" :class="headerBtn" :title="t('nav.alerts')" :aria-label="t('nav.alerts')">
                <Bell class="h-4 w-4" />
                <span
                    v-if="alertsUnread > 0"
                    class="absolute -right-1 -top-1 grid h-4 min-w-4 place-items-center rounded-full bg-white px-1 text-[10px] font-bold text-[#9b1c2e] ring-2 ring-[#4a0d1a]"
                >
                    {{ alertsUnread > 99 ? '99+' : alertsUnread }}
                </span>
            </Link>

            <Link :href="route('profile.edit')" :class="headerBtn" :title="user.name" :aria-label="user.name" class="!overflow-hidden !p-0">
                <Avatar class="h-9 w-9 rounded-xl bg-white/15 text-white">
                    <AvatarImage v-if="showAvatar" :src="user.avatar" :alt="user.name" />
                    <AvatarFallback class="rounded-xl bg-transparent text-xs font-bold text-white">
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

            <div class="rounded-xl border border-white/15 bg-white/10 p-0.5">
                <LanguageSwitcher variant="sidebar" />
            </div>
        </div>
    </header>
</template>
