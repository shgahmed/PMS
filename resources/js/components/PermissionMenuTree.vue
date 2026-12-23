<script setup lang="ts">
import { humanize } from '@/lib/permissions';
import { type PermMenu, type PermSubMenu } from '@/lib/permissionMenu';
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    menus: PermMenu[];
    isOn: (name: string) => boolean;
    canEdit: (name: string) => boolean;
    /** names → on/off; only the editable ones are changed by the parent */
    setMany: (names: string[], on: boolean) => void;
    /** small marker next to a button, e.g. a user-wise allow / deny */
    tag?: (name: string) => 'allow' | 'deny' | null;
    /** the role / user being edited; ticked-but-empty menus are forgotten when it changes */
    scope?: string | number;
}>();

const { t } = useI18n();

/**
 * A menu (or a page without a permission of its own) can be ticked before anything under it is;
 * it gives no access by itself, it only opens what is under it.
 */
const opened = ref(new Set<string>());
watch(
    () => props.scope,
    () => (opened.value = new Set()),
);
const open = (key: string, on: boolean) => {
    const next = new Set(opened.value);
    if (on) next.add(key);
    else next.delete(key);
    opened.value = next;
};

const countOn = (names: string[]) => names.filter((x) => props.isOn(x)).length;
const menuOn = (m: PermMenu) => opened.value.has(m.key) || countOn(m.names) > 0;
const subOn = (s: PermSubMenu) => (s.entry.length ? countOn(s.entry) > 0 : opened.value.has(s.key) || countOn(s.names) > 0);

const anyEditable = (names: string[]) => names.some((n) => props.canEdit(n));
const menuEditable = (m: PermMenu) => anyEditable(m.names);
const subEditable = (m: PermMenu, s: PermSubMenu) => menuOn(m) && anyEditable(s.entry.length ? s.entry : s.names);
const buttonEditable = (s: PermSubMenu, name: string) => subOn(s) && props.canEdit(name);

function toggleMenu(m: PermMenu) {
    if (menuOn(m)) {
        props.setMany(m.names, false);
        open(m.key, false);
        m.subs.forEach((s) => open(s.key, false));
    } else {
        open(m.key, true);
    }
}

function toggleSub(s: PermSubMenu) {
    if (subOn(s)) {
        props.setMany(s.names, false);
        open(s.key, false);
    } else if (s.entry.length) {
        props.setMany(s.entry, true);
    } else {
        open(s.key, true);
    }
}

const groupNames = (g: { permissions: { name: string }[] }) => g.permissions.map((p) => p.name);
const groupAllOn = (g: { permissions: { name: string }[] }) => groupNames(g).every((n) => props.isOn(n));
</script>

<template>
    <div class="overflow-x-auto rounded-md border">
        <table class="w-full border-collapse text-sm">
            <thead class="bg-muted/50 text-left text-xs font-semibold uppercase text-muted-foreground">
                <tr>
                    <th class="w-52 border-b px-3 py-2">{{ t('perm.col_menu') }}</th>
                    <th class="w-56 border-b border-l px-3 py-2">{{ t('perm.col_submenu') }}</th>
                    <th class="border-b border-l px-3 py-2">{{ t('perm.col_buttons') }}</th>
                </tr>
            </thead>
            <tbody>
                <template v-for="m in menus" :key="m.key">
                    <tr v-for="(s, i) in m.subs" :key="s.key" class="align-top" :class="i === 0 ? 'border-t-2 border-muted-foreground/20' : 'border-t'">
                        <!-- menu -->
                        <td v-if="i === 0" :rowspan="m.subs.length" class="bg-muted/30 px-3 py-2">
                            <label class="flex items-center gap-2 font-medium" :class="{ 'opacity-50': !menuEditable(m) }">
                                <input type="checkbox" :checked="menuOn(m)" :disabled="!menuEditable(m)" @change="toggleMenu(m)" />
                                <span class="flex-1">{{ m.label }}</span>
                                <span class="text-[11px] font-normal text-muted-foreground">{{ countOn(m.names) }}/{{ m.names.length }}</span>
                            </label>
                        </td>

                        <!-- sub menu: opens the page -->
                        <td class="border-l px-3 py-2" :class="{ 'opacity-50': !menuOn(m) }">
                            <label class="flex items-center gap-2" :title="s.entry.join(', ')">
                                <input type="checkbox" :checked="subOn(s)" :disabled="!subEditable(m, s)" @change="toggleSub(s)" />
                                <span class="flex-1">{{ m.key === 'other' ? humanize(s.label) : s.label }}</span>
                                <span class="text-[11px] text-muted-foreground">{{ countOn(s.names) }}/{{ s.names.length }}</span>
                            </label>
                        </td>

                        <!-- buttons of that page, each on its own -->
                        <td class="border-l px-3 py-2" :class="{ 'opacity-50': !subOn(s) }">
                            <div class="flex flex-col gap-2">
                                <div v-for="g in s.groups" :key="g.resource">
                                    <div v-if="s.groups.length > 1" class="mb-1 flex items-center gap-2 text-xs font-semibold text-muted-foreground">
                                        {{ humanize(g.resource) }}
                                        <button
                                            v-if="subOn(s) && anyEditable(groupNames(g))"
                                            type="button"
                                            class="font-normal text-primary hover:underline"
                                            @click="setMany(groupNames(g), !groupAllOn(g))"
                                        >
                                            {{ groupAllOn(g) ? t('perm.clear_all') : t('perm.select_all') }}
                                        </button>
                                    </div>
                                    <div class="flex flex-wrap gap-x-4 gap-y-1.5">
                                        <label
                                            v-for="p in g.permissions"
                                            :key="p.name"
                                            class="flex items-center gap-1.5"
                                            :class="{ 'opacity-50': !buttonEditable(s, p.name), 'text-red-700': tag?.(p.name) === 'deny' }"
                                            :title="p.name"
                                        >
                                            <input
                                                type="checkbox"
                                                :checked="isOn(p.name)"
                                                :disabled="!buttonEditable(s, p.name)"
                                                @change="setMany([p.name], !isOn(p.name))"
                                            />
                                            {{ humanize(p.action) }}
                                            <span v-if="tag?.(p.name)" class="text-[10px] uppercase text-muted-foreground">{{ t('perm.custom') }}</span>
                                        </label>
                                    </div>
                                </div>
                                <span v-if="!s.groups.length" class="text-xs text-muted-foreground">{{ t('perm.page_only') }}</span>
                            </div>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>
</template>
