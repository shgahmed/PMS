import { computed, ref, watch, type Ref } from 'vue';

export type WidgetDef = {
    id: string;
    /** already-translated name (shown in the customise bar) */
    label: string;
    /** default width in a 12-column grid */
    span: number;
    /** widths the user can step through with the +/- buttons */
    sizes: number[];
    /** how the widget behaves below the xl breakpoint */
    base: 'kpi' | 'half' | 'full';
    /** span two grid rows when it is not full-width (used by the big table) */
    tall?: boolean;
};

type Saved = { order: string[]; spans: Record<string, number>; hidden: string[] };

// Tailwind must see every class literally, so no string-building here.
export const SPAN_CLASS: Record<number, string> = {
    2: 'xl:col-span-2',
    3: 'xl:col-span-3',
    4: 'xl:col-span-4',
    5: 'xl:col-span-5',
    6: 'xl:col-span-6',
    7: 'xl:col-span-7',
    8: 'xl:col-span-8',
    9: 'xl:col-span-9',
    10: 'xl:col-span-10',
    12: 'xl:col-span-12',
};
export const BASE_CLASS = { kpi: 'col-span-6 md:col-span-4', half: 'col-span-12 md:col-span-6', full: 'col-span-12' } as const;

const empty = (): Saved => ({ order: [], spans: {}, hidden: [] });

/**
 * Per-user dashboard layout (order, width, hidden widgets), remembered in the browser.
 * `defs` is the list of widgets that currently have data to show, in their default order.
 */
export function useDashboardLayout(userId: string | number, defs: Ref<WidgetDef[]>) {
    const key = `cpms.dashboard.layout.v1.${userId}`;

    const load = (): Saved => {
        try {
            const raw = JSON.parse(localStorage.getItem(key) ?? 'null');
            return raw && typeof raw === 'object' ? { ...empty(), ...raw } : empty();
        } catch {
            return empty();
        }
    };
    const state = ref<Saved>(load());
    watch(state, (v) => localStorage.setItem(key, JSON.stringify(v)), { deep: true });

    /** every available widget (hidden ones included) in the user's order */
    const ordered = computed(() => {
        const byId = new Map(defs.value.map((w) => [w.id, w]));
        const known = state.value.order.filter((id) => byId.has(id));
        const fresh = defs.value.map((w) => w.id).filter((id) => !known.includes(id));
        return [...known, ...fresh].map((id) => byId.get(id)!);
    });

    const spanOf = (w: WidgetDef) => state.value.spans[w.id] ?? w.span;
    const visible = computed(() => ordered.value.filter((w) => !state.value.hidden.includes(w.id)));
    const hidden = computed(() => ordered.value.filter((w) => state.value.hidden.includes(w.id)));

    const classes = (w: WidgetDef) => {
        const span = spanOf(w);
        return [BASE_CLASS[w.base], SPAN_CLASS[span] ?? 'xl:col-span-6', w.tall && span < 12 ? 'xl:row-span-2' : ''];
    };

    const commit = (ids: string[]) => (state.value.order = ids);

    /** put `id` where `targetId` currently is */
    const move = (id: string, targetId: string) => {
        if (id === targetId) return;
        const ids = ordered.value.map((w) => w.id);
        const from = ids.indexOf(id);
        const to = ids.indexOf(targetId);
        if (from < 0 || to < 0) return;
        ids.splice(to, 0, ids.splice(from, 1)[0]);
        commit(ids);
    };

    /** step one place earlier (-1) or later (+1) among the visible widgets */
    const nudge = (id: string, dir: -1 | 1) => {
        const vis = visible.value.map((w) => w.id);
        const i = vis.indexOf(id);
        const j = i + dir;
        if (i < 0 || j < 0 || j >= vis.length) return;
        move(id, vis[j]);
    };

    const resize = (w: WidgetDef, dir: -1 | 1) => {
        const cur = spanOf(w);
        const sizes = w.sizes;
        const target = dir === 1 ? (sizes.find((s) => s > cur) ?? sizes[sizes.length - 1]) : ([...sizes].reverse().find((s) => s < cur) ?? sizes[0]);
        state.value.spans = { ...state.value.spans, [w.id]: target };
    };
    const canShrink = (w: WidgetDef) => spanOf(w) > w.sizes[0];
    const canGrow = (w: WidgetDef) => spanOf(w) < w.sizes[w.sizes.length - 1];

    const hide = (id: string) => {
        if (!state.value.hidden.includes(id)) state.value.hidden = [...state.value.hidden, id];
    };
    const show = (id: string) => (state.value.hidden = state.value.hidden.filter((x) => x !== id));
    const reset = () => (state.value = empty());
    const isCustom = computed(() => state.value.order.length > 0 || state.value.hidden.length > 0 || Object.keys(state.value.spans).length > 0);

    return { visible, hidden, spanOf, classes, move, nudge, resize, canShrink, canGrow, hide, show, reset, isCustom };
}
