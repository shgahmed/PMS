<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const HOLD_MS = 3000;
const BUTTON_SELECTOR = 'button, [role="button"], input[type="submit"], input[type="button"], input[type="reset"], a';

const { t, te } = useI18n();

const visible = ref(false);
const label = ref('');
const summary = ref('');
const left = ref(0);
const top = ref(0);

let activeButton: HTMLElement | null = null;
let holdTimer: number | undefined;
let lastX = 0;
let lastY = 0;
const popup = ref<HTMLElement | null>(null);

const knownActions: [labelKey: string, summaryKey: string][] = [
    ['common.save', 'hold_summary.save'],
    ['common.cancel', 'hold_summary.cancel'],
    ['common.create', 'hold_summary.create'],
    ['common.edit', 'hold_summary.edit'],
    ['common.add', 'hold_summary.add'],
    ['common.view', 'hold_summary.view'],
    ['common.close', 'hold_summary.close'],
    ['common.delete', 'hold_summary.delete'],
    ['common.back', 'hold_summary.back'],
    ['common.print', 'hold_summary.print'],
    ['common.open', 'hold_summary.open'],
    ['common.clear', 'hold_summary.clear'],
    ['bills.generate', 'hold_summary.generate_bills'],
    ['bills.generate_monthly', 'hold_summary.generate_monthly'],
    ['bills.convert_invoices', 'hold_summary.convert_invoices'],
    ['bills.issue_all', 'hold_summary.issue_all'],
    ['bills.generate_bill', 'hold_summary.generate_bill'],
    ['import.button', 'hold_summary.import'],
    ['import.export', 'hold_summary.export'],
    ['nav.logout', 'hold_summary.logout'],
];

const literalActions: Record<string, string> = {
    'sign in': 'hold_summary.sign_in',
    register: 'hold_summary.register',
    'show password': 'hold_summary.show_password',
    'hide password': 'hold_summary.show_password',
};

const heading = computed(() => t('hold_summary.heading'));

function normalize(text: string) {
    return text.replace(/\(\s*\d+\s*\)/g, '').replace(/\s+/g, ' ').trim().toLowerCase();
}

function classNameOf(element: HTMLElement) {
    return typeof element.className === 'string' ? element.className : '';
}

function isButtonLike(element: HTMLElement) {
    if (element.matches('button, [role="button"], input[type="submit"], input[type="button"], input[type="reset"]')) return true;
    if (!element.matches('a')) return false;
    const classes = classNameOf(element);
    return classes.includes('inline-flex') || Boolean(element.getAttribute('aria-label') && classes.includes('h-9'));
}

function buttonText(button: HTMLElement) {
    const explicit = button.getAttribute('data-summary') || button.getAttribute('aria-label') || button.getAttribute('title') || '';
    const visibleText = (button.innerText || button.textContent || '').replace(/\s+/g, ' ').trim();
    if (explicit && (!visibleText || /^\d+\+?$/.test(visibleText))) return explicit.trim();
    return (visibleText || explicit).trim();
}

function describe(button: HTMLElement) {
    const custom = button.getAttribute('data-summary');
    const text = buttonText(button);
    const page = document.title.split('·').pop()?.trim() || '';

    if (custom) return { label: text || custom, summary: custom };

    const normalized = normalize(text);
    for (const [labelKey, summaryKey] of knownActions) {
        if (!te(labelKey) || !te(summaryKey)) continue;
        if (normalize(t(labelKey)) === normalized) {
            return { label: text, summary: t(summaryKey) };
        }
    }

    const literalKey = literalActions[normalized];
    if (literalKey && te(literalKey)) {
        return { label: text, summary: t(literalKey) };
    }

    const titled = button.getAttribute('title') || button.getAttribute('aria-label');
    if (titled && normalize(titled) !== normalized) {
        return { label: text || titled, summary: titled };
    }

    return {
        label: text || t('hold_summary.unnamed'),
        summary: t('hold_summary.fallback', { action: text || t('hold_summary.unnamed'), page }),
    };
}

function closestButton(start: EventTarget | null): HTMLElement | null {
    if (!(start instanceof Element)) return null;
    const found = start.closest(BUTTON_SELECTOR);
    if (!(found instanceof HTMLElement)) return null;
    if (found.closest('[data-hold-summary]')) return null;
    if (!isButtonLike(found)) return null;
    return found;
}

function disabledButtonAt(x: number, y: number) {
    let hit: HTMLElement | null = null;
    document.querySelectorAll<HTMLElement>(BUTTON_SELECTOR).forEach((element) => {
        if (!isButtonLike(element)) return;
        const blocked = element.matches(':disabled') || element.getAttribute('aria-disabled') === 'true' || getComputedStyle(element).pointerEvents === 'none';
        if (!blocked) return;
        const rect = element.getBoundingClientRect();
        if (x >= rect.left && x <= rect.right && y >= rect.top && y <= rect.bottom) hit = element;
    });
    return hit;
}

function buttonAt(x: number, y: number, target: EventTarget | null) {
    const direct = closestButton(target);
    if (direct) return direct;

    for (const element of document.elementsFromPoint(x, y)) {
        const button = closestButton(element);
        if (button) return button;
    }

    return disabledButtonAt(x, y);
}

function clearHold() {
    if (holdTimer !== undefined) {
        window.clearTimeout(holdTimer);
        holdTimer = undefined;
    }
}

function hide() {
    clearHold();
    activeButton = null;
    visible.value = false;
}

function place(button: HTMLElement) {
    const rect = button.getBoundingClientRect();
    const width = popup.value?.offsetWidth ?? 260;
    const height = popup.value?.offsetHeight ?? 72;
    let nextLeft = rect.left;
    let nextTop = rect.bottom + 8;
    if (nextLeft + width > window.innerWidth - 8) nextLeft = window.innerWidth - width - 8;
    if (nextLeft < 8) nextLeft = 8;
    if (nextTop + height > window.innerHeight - 8) nextTop = rect.top - height - 8;
    left.value = nextLeft;
    top.value = Math.max(8, nextTop);
}

function reveal(button: HTMLElement) {
    if (!button.isConnected || activeButton !== button) return;
    const info = describe(button);
    label.value = info.label;
    summary.value = info.summary;
    visible.value = true;
    requestAnimationFrame(() => place(button));
}

function onScroll() {
    if (!activeButton) return;
    const button = buttonAt(lastX, lastY, document.elementFromPoint(lastX, lastY));
    if (button === activeButton) {
        if (visible.value) place(activeButton);
        return;
    }
    hide();
}

function onPointerMove(event: PointerEvent) {
    if (event.pointerType && event.pointerType !== 'mouse' && event.pointerType !== 'pen') return;
    lastX = event.clientX;
    lastY = event.clientY;
    const button = buttonAt(event.clientX, event.clientY, event.target);
    if (button === activeButton) {
        if (visible.value && button) place(button);
        return;
    }
    hide();
    if (!button) return;
    activeButton = button;
    holdTimer = window.setTimeout(() => reveal(button), HOLD_MS);
}

function onPointerOut(event: PointerEvent) {
    if (!event.relatedTarget) hide();
}

onMounted(() => {
    document.addEventListener('pointermove', onPointerMove, true);
    document.addEventListener('pointerdown', hide, true);
    document.addEventListener('pointerout', onPointerOut, true);
    window.addEventListener('scroll', onScroll, true);
    window.addEventListener('blur', hide);
});

onUnmounted(() => {
    hide();
    document.removeEventListener('pointermove', onPointerMove, true);
    document.removeEventListener('pointerdown', hide, true);
    document.removeEventListener('pointerout', onPointerOut, true);
    window.removeEventListener('scroll', onScroll, true);
    window.removeEventListener('blur', hide);
});
</script>

<template>
    <Teleport to="body">
        <div
            v-if="visible"
            ref="popup"
            data-hold-summary
            class="pointer-events-none fixed z-[80] max-w-xs rounded-xl border border-[#9b1c2e]/15 bg-white px-3 py-2 text-left shadow-[0_16px_36px_-18px_rgba(90,12,28,0.45)] dark:border-white/10 dark:bg-slate-900"
            :style="{ left: `${left}px`, top: `${top}px` }"
            role="tooltip"
        >
            <div class="text-[11px] font-semibold uppercase tracking-wide text-[#9b1c2e] dark:text-rose-300">{{ heading }}</div>
            <div class="mt-0.5 text-sm font-semibold text-slate-900 dark:text-slate-50">{{ label }}</div>
            <p class="mt-0.5 text-xs leading-5 text-slate-600 dark:text-slate-300">{{ summary }}</p>
        </div>
    </Teleport>
</template>
