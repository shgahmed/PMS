<script setup lang="ts">
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import {
    SidebarGroup,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
} from '@/components/ui/sidebar';
import {
    beginSidebarPin,
    cancelSidebarHoverClear,
    releaseSidebarPin,
    scheduleSidebarHoverClear,
    sidebarHoveredGroup,
} from '@/composables/sidebarHover';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronRight, type LucideIcon } from 'lucide-vue-next';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';

const props = defineProps<{
    items?: NavItem[];
    label?: string;
    icon?: LucideIcon;
    groupKey?: string;
    /** when true, render as a collapsible main menu with items as dropdown children */
    collapsible?: boolean;
}>();

const page = usePage<SharedData>();

const isActive = (href: string) => page.url === href || page.url.startsWith(`${href}/`) || page.url.startsWith(`${href}?`);

const groupActive = computed(() => (props.items ?? []).some((item) => isActive(item.href)));

const canHover = ref(typeof window !== 'undefined' && window.matchMedia('(hover: hover) and (pointer: fine)').matches);
const manualOpen = ref(false);
const triggerEl = ref<HTMLElement | null>(null);
const flyoutStyle = ref<Record<string, string>>({});
let closeTimer: number | undefined;
let contentEl: HTMLElement | null = null;

const flyoutMode = computed(() => canHover.value && !!props.collapsible);

function clearCloseTimer() {
    if (closeTimer !== undefined) {
        window.clearTimeout(closeTimer);
        closeTimer = undefined;
    }
}

function setHovered(key: string | null) {
    sidebarHoveredGroup.value = key;
    if (key === null) releaseSidebarPin();
}

onMounted(() => {
    canHover.value = window.matchMedia('(hover: hover) and (pointer: fine)').matches;
    if (!canHover.value && groupActive.value) manualOpen.value = true;
    window.addEventListener('resize', placeFlyout);
});

onUnmounted(() => {
    clearCloseTimer();
    window.removeEventListener('resize', placeFlyout);
    contentEl?.removeEventListener('scroll', placeFlyout);
});

const open = computed(() => {
    if (!canHover.value) return manualOpen.value;
    if (flyoutMode.value) return sidebarHoveredGroup.value === props.groupKey;
    if (sidebarHoveredGroup.value) return sidebarHoveredGroup.value === props.groupKey;
    return groupActive.value;
});

function triggerButton() {
    return triggerEl.value;
}

function placeFlyout() {
    const button = triggerButton();
    if (!button || !open.value || !flyoutMode.value) return;

    const panel = button.closest('[data-sidebar="sidebar"]');
    const panelRect = panel instanceof HTMLElement ? panel.getBoundingClientRect() : button.getBoundingClientRect();
    const buttonRect = button.getBoundingClientRect();
    const width = 220;
    const estimatedHeight = Math.min(window.innerHeight - 16, 48 + (props.items?.length ?? 0) * 36);
    let top = buttonRect.top;
    let left = panelRect.right + 6;

    if (top + estimatedHeight > window.innerHeight - 8) {
        top = Math.max(8, window.innerHeight - estimatedHeight - 8);
    }
    if (left + width > window.innerWidth - 8) {
        left = Math.max(8, panelRect.left - width - 6);
    }

    flyoutStyle.value = {
        top: `${Math.round(top)}px`,
        left: `${Math.round(left)}px`,
        width: `${width}px`,
        maxHeight: `${Math.round(Math.min(window.innerHeight - 16, estimatedHeight))}px`,
    };
}

function bindContentScroll(button: HTMLElement) {
    const content = button.closest('[data-sidebar="content"]');
    if (!(content instanceof HTMLElement) || contentEl === content) return;
    contentEl?.removeEventListener('scroll', placeFlyout);
    contentEl = content;
    contentEl.addEventListener('scroll', placeFlyout, { passive: true });
}

function pinHoveredHeader(event?: Event) {
    const root = event?.currentTarget;
    if (!(root instanceof HTMLElement)) return;
    const button = root.querySelector<HTMLElement>('[data-sidebar="menu-button"]');
    if (button) {
        triggerEl.value = button;
        bindContentScroll(button);
        beginSidebarPin(button);
    }
}

function expandOnHover(event?: Event) {
    if (!canHover.value || !props.groupKey) return;
    clearCloseTimer();
    cancelSidebarHoverClear();
    pinHoveredHeader(event);
    setHovered(props.groupKey);
    void nextTick(placeFlyout);
}

function expandOnFocus(event: FocusEvent) {
    const target = event.target;
    // Mouse hover already opens the group. Focus returning after the pointer leaves must not open it again.
    if (target instanceof HTMLElement && !target.matches(':focus-visible')) return;
    expandOnHover(event);
}

function collapseOnLeave() {
    if (!canHover.value || !props.groupKey) return;
    clearCloseTimer();
    const key = props.groupKey;
    // Keep the menu open briefly so the pointer can travel from the group row into its items.
    closeTimer = window.setTimeout(() => {
        if (sidebarHoveredGroup.value === key) setHovered(null);
        closeTimer = undefined;
    }, 180);
}

function onFocusOut(event: FocusEvent) {
    const root = event.currentTarget as HTMLElement;
    if (root.contains(event.relatedTarget as Node)) return;
    const next = event.relatedTarget;
    if (next instanceof HTMLElement && next.closest('[data-sidebar-flyout]')) return;
    collapseOnLeave();
}

function onFlyoutEnter() {
    if (!props.groupKey) return;
    clearCloseTimer();
    cancelSidebarHoverClear();
    setHovered(props.groupKey);
}

function onFlyoutLeave(event: PointerEvent) {
    const next = event.relatedTarget;
    const item = triggerButton()?.closest('[data-sidebar="menu-item"]');
    if (next instanceof HTMLElement && item?.contains(next)) return;
    collapseOnLeave();
    scheduleSidebarHoverClear();
}

function onOpenChange(value: boolean) {
    if (canHover.value) return;
    manualOpen.value = value;
}

watch(open, (isOpen) => {
    if (isOpen) void nextTick(placeFlyout);
});
</script>

<template>
    <!-- Flat links (e.g. Dashboard) -->
    <SidebarGroup v-if="!collapsible" class="px-2 py-0">
        <SidebarMenu>
            <SidebarMenuItem v-for="item in items" :key="item.href">
                <SidebarMenuButton as-child :is-active="isActive(item.href)" :tooltip="item.title" class="transition duration-200">
                    <Link :href="item.href">
                        <component :is="item.icon" />
                        <span>{{ item.title }}</span>
                    </Link>
                </SidebarMenuButton>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>

    <!-- Collapsible main menu + sub dropdown -->
    <SidebarGroup v-else class="px-2 py-0">
        <SidebarMenu>
            <Collapsible :open="open" as-child class="group/collapsible" @update:open="onOpenChange">
                <SidebarMenuItem @pointerenter="expandOnHover" @pointerleave="collapseOnLeave" @focusin="expandOnFocus" @focusout="onFocusOut">
                    <CollapsibleTrigger as-child>
                        <SidebarMenuButton :tooltip="flyoutMode ? undefined : label" :is-active="groupActive" class="transition duration-200">
                            <component :is="icon" v-if="icon" />
                            <span>{{ label }}</span>
                            <ChevronRight class="ml-auto size-4 transition-transform duration-200 group-data-[state=open]/collapsible:rotate-90" />
                        </SidebarMenuButton>
                    </CollapsibleTrigger>
                    <CollapsibleContent v-if="!flyoutMode">
                        <SidebarMenuSub>
                            <SidebarMenuSubItem v-for="item in items" :key="item.href">
                                <SidebarMenuSubButton as-child :is-active="isActive(item.href)" class="transition duration-200">
                                    <Link :href="item.href">
                                        <component :is="item.icon" v-if="item.icon" />
                                        <span>{{ item.title }}</span>
                                    </Link>
                                </SidebarMenuSubButton>
                            </SidebarMenuSubItem>
                        </SidebarMenuSub>
                    </CollapsibleContent>
                </SidebarMenuItem>
            </Collapsible>
        </SidebarMenu>

        <Teleport to="body">
            <div
                v-if="flyoutMode && open"
                data-sidebar-flyout
                class="ep-sidebar-panel fixed z-40 overflow-auto rounded-xl border border-white/10 p-2 shadow-xl"
                :style="flyoutStyle"
                @pointerenter="onFlyoutEnter"
                @pointerleave="onFlyoutLeave"
            >
                <p class="px-2 pb-1 text-xs font-semibold text-white/70">{{ label }}</p>
                <SidebarMenuSub class="mx-0 border-white/15">
                    <SidebarMenuSubItem v-for="item in items" :key="item.href">
                        <SidebarMenuSubButton as-child :is-active="isActive(item.href)" class="transition duration-200">
                            <Link :href="item.href">
                                <component :is="item.icon" v-if="item.icon" />
                                <span>{{ item.title }}</span>
                            </Link>
                        </SidebarMenuSubButton>
                    </SidebarMenuSubItem>
                </SidebarMenuSub>
            </div>
        </Teleport>
    </SidebarGroup>
</template>
