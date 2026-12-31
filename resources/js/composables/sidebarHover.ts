import { ref } from 'vue';

/** Group key currently under the pointer. Null means the active page group stays open. */
export const sidebarHoveredGroup = ref<string | null>(null);

let anchor: { el: HTMLElement; top: number } | null = null;
let frame = 0;
let stopAt = 0;
let wheelTarget: HTMLElement | null = null;
let hoverCloseTimer: number | undefined;

function contentOf(el: HTMLElement) {
    const content = el.closest('[data-sidebar="content"]');
    return content instanceof HTMLElement ? content : null;
}

function adjustPin() {
    if (!anchor?.el.isConnected) return;
    const content = contentOf(anchor.el);
    if (!content) return;

    const drift = anchor.el.getBoundingClientRect().top - anchor.top;
    if (Math.abs(drift) < 0.5) return;

    content.scrollTop += drift;
}

function tick() {
    adjustPin();
    if (anchor && performance.now() < stopAt) {
        frame = requestAnimationFrame(tick);
        return;
    }
    frame = 0;
}

function onWheel() {
    releaseSidebarPin();
}

export function cancelSidebarHoverClear() {
    if (hoverCloseTimer === undefined) return;
    window.clearTimeout(hoverCloseTimer);
    hoverCloseTimer = undefined;
}

export function scheduleSidebarHoverClear() {
    cancelSidebarHoverClear();
    hoverCloseTimer = window.setTimeout(() => {
        sidebarHoveredGroup.value = null;
        releaseSidebarPin();
        hoverCloseTimer = undefined;
    }, 180);
}

export function releaseSidebarPin() {
    anchor = null;
    stopAt = 0;
    if (frame) {
        cancelAnimationFrame(frame);
        frame = 0;
    }
    if (wheelTarget) {
        wheelTarget.removeEventListener('wheel', onWheel);
        wheelTarget.style.paddingTop = '';
        wheelTarget = null;
    }
}

/** Keep the hovered group header under the cursor when the sidebar has scroll room. */
export function beginSidebarPin(el: HTMLElement) {
    const content = contentOf(el);
    if (!content) return;

    if (wheelTarget !== content) {
        if (wheelTarget) {
            wheelTarget.removeEventListener('wheel', onWheel);
            wheelTarget.style.paddingTop = '';
        }
        wheelTarget = content;
        content.addEventListener('wheel', onWheel, { passive: true });
    }

    anchor = { el, top: el.getBoundingClientRect().top };
    stopAt = performance.now() + 320;
    if (!frame) frame = requestAnimationFrame(tick);
}
