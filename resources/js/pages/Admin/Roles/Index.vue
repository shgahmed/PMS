<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import AdminTabs from '@/components/AdminTabs.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { humanize, namesOf, type ModuleGroup } from '@/lib/permissions';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface RoleRow {
    id: number;
    name: string;
    is_owner: boolean;
    is_system: boolean;
    users_count: number;
    permissions: string[];
}

const props = defineProps<{
    roles: RoleRow[];
    matrix: ModuleGroup[];
    grantable: string[];
    defaults?: Record<string, string[]>;
    users: UserPermRow[];
    canUserPermissions: boolean;
}>();

interface UserPermRow {
    id: number;
    name: string;
    email: string;
    roles: string[];
    is_owner: boolean;
    is_self: boolean;
    from_roles: string[];
    allow: string[];
    deny: string[];
}

const userId = ref<number | null>(null);
const selectedUser = computed(() => props.users.find((u) => u.id === userId.value));
const userLocked = computed(() => !selectedUser.value || selectedUser.value.is_owner || selectedUser.value.is_self);
const userStates = ref<Record<string, 'allow' | 'deny'>>({});
const userFromRole = computed(() => new Set(selectedUser.value?.from_roles ?? []));

watch(selectedUser, (u) => {
    const s: Record<string, 'allow' | 'deny'> = {};
    u?.allow.forEach((p) => (s[p] = 'allow'));
    u?.deny.forEach((p) => (s[p] = 'deny'));
    userStates.value = s;
}, { immediate: true });

const userOn = (name: string) => {
    if (selectedUser.value?.is_owner) return true;
    const s = userStates.value[name];
    if (s === 'allow') return true;
    if (s === 'deny') return false;
    return userFromRole.value.has(name);
};

const userEditable = (name: string) =>
    !userLocked.value && (Boolean(userStates.value[name]) || userFromRole.value.has(name) || grantable.value.has(name));

function toggleUser(name: string) {
    if (!userEditable(name)) return;
    const next = { ...userStates.value };
    const want = !userOn(name);
    if (want === userFromRole.value.has(name)) delete next[name];
    else next[name] = want ? 'allow' : 'deny';
    userStates.value = next;
}

const visibleNames = computed(() => new Set(props.matrix.flatMap(namesOf)));
const userNames = (state: 'allow' | 'deny') => Object.entries(userStates.value).filter(([, s]) => s === state).map(([p]) => p);
const userDirty = computed(() => {
    const u = selectedUser.value;
    if (!u) return false;
    const key = (a: string[]) => [...a].sort().join('|');
    return key(userNames('allow')) !== key(u.allow) || key(userNames('deny')) !== key(u.deny);
});

function saveUser() {
    const u = selectedUser.value;
    if (!u || userLocked.value) return;
    router.put(
        route('admin.users.permissions.update', u.id),
        {
            allow: [...userNames('allow'), ...u.allow.filter((p) => !visibleNames.value.has(p))],
            deny: [...userNames('deny'), ...u.deny.filter((p) => !visibleNames.value.has(p))],
        },
        { preserveScroll: true },
    );
}

function selectUser(id: number) {
    userId.value = id;
}

function selectRole(id: number) {
    userId.value = null;
    selectedId.value = id;
}

const focusResources = new Set(['properties', 'projects', 'buildings', 'units', 'tenants']);
const userMatrix = computed(() => {
    const focused: ModuleGroup[] = [];
    const rest: ModuleGroup[] = [];
    for (const m of props.matrix) {
        const focus = m.resources.filter((g) => focusResources.has(g.resource));
        const other = m.resources.filter((g) => !focusResources.has(g.resource));
        if (focus.length) focused.push({ module: m.module, resources: focus });
        if (other.length) rest.push({ module: `${m.module}`, resources: other });
    }
    return { focused, rest };
});

const { t } = useI18n();

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('admin_tabs.roles'), href: '/admin/roles' },
]);

const selectedId = ref<number>(props.roles.find((r) => !r.is_owner)?.id ?? props.roles[0]?.id);
const role = computed(() => props.roles.find((r) => r.id === selectedId.value));
const locked = computed(() => !role.value || role.value.is_owner);

const checked = ref<string[]>([]);

/** Permissions shown for a role: saved ones, else catalog defaults for built-in roles. */
function permsOf(r: RoleRow | undefined): string[] {
    if (!r) return [];
    if (r.permissions?.length) return [...r.permissions];
    return [...(props.defaults?.[r.name] ?? [])];
}

const reload = () => (checked.value = permsOf(role.value));
watch(role, reload, { immediate: true, deep: true });

const grantable = computed(() => new Set(props.grantable));
const total = computed(() => props.matrix.reduce((n, m) => n + namesOf(m).length, 0));
const selectedCount = computed(() => props.matrix.reduce((n, m) => n + namesOf(m).filter((p) => checked.value.includes(p)).length, 0));
const dirty = computed(() => {
    const saved = [...(role.value?.permissions ?? [])].sort().join('|');
    return saved !== [...checked.value].sort().join('|');
});

// A person can switch only what they have themselves; the rest stays as it is.
const editable = (name: string) => !locked.value && grantable.value.has(name);

function set(names: string[], on: boolean) {
    const rest = checked.value.filter((p) => !names.includes(p) || !editable(p));
    checked.value = on ? [...rest, ...names.filter(editable)] : rest;
}
const allOn = (names: string[]) => names.every((p) => checked.value.includes(p));
const toggle = (name: string) => set([name], !checked.value.includes(name));
const toggleGroup = (names: string[]) => set(names, !allOn(names));

function save() {
    if (!role.value) return;
    router.put(route('admin.roles.update', role.value.id), { permissions: checked.value }, { preserveScroll: true });
}

function reset() {
    if (role.value && confirm(t('perm.confirm_reset'))) router.post(route('admin.roles.reset', role.value.id), {}, { preserveScroll: true });
}

function destroy() {
    if (role.value && confirm(t('perm.confirm_delete'))) router.delete(route('admin.roles.destroy', role.value.id), { preserveScroll: true });
}

const form = useForm({ name: '', copy_from: '' });

// "Copy permissions from" → show that role's permissions on the right so the person sees what will be copied.
watch(
    () => form.copy_from,
    (name) => {
        if (!name) return;
        const source = props.roles.find((r) => r.name === name);
        if (source) {
            selectedId.value = source.id;
            checked.value = permsOf(source);
        }
    },
);

const create = () =>
    form.post(route('admin.roles.store'), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            form.clearErrors();
        },
    });
</script>

<template>
    <Head :title="t('admin_tabs.roles')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('users.title') }}</h1>
            <AdminTabs active="roles" />
            <p class="text-sm text-muted-foreground">{{ t('perm.roles_hint') }}</p>

            <div class="grid gap-4 lg:grid-cols-[18rem_1fr]">
                <!-- Roles -->
                <div class="flex flex-col gap-4">
                    <Card>
                        <CardContent class="flex flex-col gap-1 p-2">
                            <button
                                v-for="r in roles"
                                :key="r.id"
                                type="button"
                                class="flex items-center justify-between rounded-md px-3 py-2 text-left text-sm hover:bg-muted"
                                :class="{ 'bg-muted font-medium': r.id === selectedId }"
                                @click="selectRole(r.id)"
                            >
                                <span>
                                    {{ r.name }}
                                    <span v-if="!r.is_system" class="ml-1 rounded bg-primary/10 px-1 text-[10px] text-primary">{{ t('perm.custom') }}</span>
                                </span>
                                <span class="text-xs text-muted-foreground">{{ r.users_count }}</span>
                            </button>
                        </CardContent>
                    </Card>

                    <Card v-if="canUserPermissions">
                        <CardHeader class="pb-2">
                            <CardTitle class="text-base">{{ t('perm.user_wise') }}</CardTitle>
                        </CardHeader>
                        <CardContent class="grid gap-3">
                            <p class="text-xs text-muted-foreground">{{ t('perm.user_wise_hint') }}</p>
                            <div class="flex max-h-64 flex-col gap-1 overflow-y-auto">
                                <button
                                    v-for="u in users"
                                    :key="u.id"
                                    type="button"
                                    class="rounded-md px-3 py-2 text-left text-sm hover:bg-muted"
                                    :class="{ 'bg-muted font-medium': u.id === userId }"
                                    @click="selectUser(u.id)"
                                >
                                    <span class="block">{{ u.name }}</span>
                                    <span class="block text-xs text-muted-foreground">{{ u.roles.join(', ') || '—' }}</span>
                                </button>
                            </div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader class="pb-2">
                            <CardTitle class="text-base">{{ t('perm.new_role') }}</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <form class="grid gap-3" @submit.prevent="create">
                                <div class="grid gap-1">
                                    <Label for="role_name">{{ t('perm.role_name') }}</Label>
                                    <Input id="role_name" v-model="form.name" placeholder="site_supervisor" required />
                                    <InputError :message="form.errors.name" />
                                </div>
                                <div class="grid gap-1">
                                    <Label for="copy_from">{{ t('perm.copy_from') }}</Label>
                                    <select id="copy_from" v-model="form.copy_from" class="h-9 rounded-md border bg-background px-2 text-sm">
                                        <option value="">{{ t('perm.none') }}</option>
                                        <option v-for="r in roles" :key="r.id" :value="r.name">{{ r.name }}</option>
                                    </select>
                                    <p v-if="form.copy_from" class="text-xs text-muted-foreground">{{ t('perm.copy_preview') }}</p>
                                </div>
                                <Button v-if="can('core.roles.add')" type="submit" size="sm" :disabled="form.processing">{{ t('perm.create') }}</Button>
                            </form>
                        </CardContent>
                    </Card>
                </div>

                <Card v-if="selectedUser">
                    <CardHeader class="flex flex-row flex-wrap items-center justify-between gap-2">
                        <div>
                            <CardTitle>{{ t('perm.user_title', { name: selectedUser.name }) }}</CardTitle>
                            <p class="text-xs text-muted-foreground">
                                {{ selectedUser.email }} · {{ t('common.roles') }}: {{ selectedUser.roles.join(', ') || '—' }}
                            </p>
                        </div>
                        <div v-if="!userLocked" class="flex flex-wrap gap-2">
                            <Button size="sm" variant="outline" :disabled="!Object.keys(userStates).length" @click="userStates = {}">{{ t('perm.reset_custom') }}</Button>
                            <Button size="sm" :disabled="!userDirty" @click="saveUser">{{ t('perm.save') }}</Button>
                        </div>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-6">
                        <p v-if="selectedUser.is_owner" class="rounded-md bg-muted p-3 text-sm">{{ t('perm.owner_note') }}</p>
                        <p v-else-if="selectedUser.is_self" class="rounded-md bg-muted p-3 text-sm">{{ t('perm.self_note') }}</p>
                        <p v-else class="text-sm text-muted-foreground">{{ t('perm.user_hint') }}</p>

                        <section class="rounded-md border border-primary/30 p-3">
                            <h3 class="mb-3 font-medium">{{ t('perm.focus_title') }}</h3>
                            <div class="grid gap-2">
                                <template v-for="m in userMatrix.focused" :key="'focus-' + m.module">
                                    <div v-for="g in m.resources" :key="'focus-' + m.module + g.resource" class="grid items-start gap-2 md:grid-cols-[11rem_1fr]">
                                        <span class="text-sm font-medium">{{ humanize(g.resource) }}</span>
                                        <div class="flex flex-wrap gap-x-4 gap-y-1">
                                            <label
                                                v-for="p in g.permissions"
                                                :key="p.name"
                                                class="flex items-center gap-1 text-sm"
                                                :class="{ 'opacity-50': !userEditable(p.name), 'text-red-700': userStates[p.name] === 'deny' }"
                                                :title="p.name"
                                            >
                                                <input type="checkbox" :checked="userOn(p.name)" :disabled="!userEditable(p.name)" @change="toggleUser(p.name)" />
                                                {{ humanize(p.action) }}
                                                <span v-if="userStates[p.name]" class="text-[10px] uppercase text-muted-foreground">{{ t('perm.custom') }}</span>
                                            </label>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </section>

                        <section v-for="m in userMatrix.rest" :key="'rest-' + m.module">
                            <div class="mb-2 border-b pb-1">
                                <h3 class="font-medium">{{ t(`dashboard.module_${m.module}`) }}</h3>
                            </div>
                            <div class="grid gap-2">
                                <div v-for="g in m.resources" :key="g.resource" class="grid items-start gap-2 md:grid-cols-[11rem_1fr]">
                                    <span class="text-sm font-medium">{{ humanize(g.resource) }}</span>
                                    <div class="flex flex-wrap gap-x-4 gap-y-1">
                                        <label
                                            v-for="p in g.permissions"
                                            :key="p.name"
                                            class="flex items-center gap-1 text-sm"
                                            :class="{ 'opacity-50': !userEditable(p.name), 'text-red-700': userStates[p.name] === 'deny' }"
                                            :title="p.name"
                                        >
                                            <input type="checkbox" :checked="userOn(p.name)" :disabled="!userEditable(p.name)" @change="toggleUser(p.name)" />
                                            {{ humanize(p.action) }}
                                            <span v-if="userStates[p.name]" class="text-[10px] uppercase text-muted-foreground">{{ t('perm.custom') }}</span>
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </section>
                    </CardContent>
                </Card>

                <!-- Permissions of the selected role -->
                <Card v-else-if="role">
                    <CardHeader class="flex flex-row flex-wrap items-center justify-between gap-2">
                        <div>
                            <CardTitle>{{ role.name }}</CardTitle>
                            <p class="text-xs text-muted-foreground">
                                {{ role.is_owner ? t('perm.owner_locked') : t('perm.selected', { n: selectedCount, total }) }}
                                · {{ t('perm.users_n', { n: role.users_count }) }}
                            </p>
                        </div>
                        <div v-if="!locked" class="flex flex-wrap gap-2">
                            <Button size="sm" variant="outline" @click="set(matrix.flatMap(namesOf), true)">{{ t('perm.select_all') }}</Button>
                            <Button size="sm" variant="outline" @click="set(matrix.flatMap(namesOf), false)">{{ t('perm.clear_all') }}</Button>
<Button v-if="role.is_system && can('core.roles.reset')" size="sm" variant="outline" @click="reset">{{ t('perm.reset') }}</Button>
                        <Button v-else-if="!role.is_system && can('core.roles.delete')" size="sm" variant="destructive" @click="destroy">{{ t('perm.delete') }}</Button>
                            <Button v-if="can('core.roles.edit')" size="sm" :disabled="!dirty" @click="save">{{ t('perm.save') }}</Button>
                        </div>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-6">
                        <section v-for="m in matrix" :key="m.module">
                            <div class="mb-2 flex items-center justify-between border-b pb-1">
                                <h3 class="font-medium">{{ t(`dashboard.module_${m.module}`) }}</h3>
                                <button v-if="!locked" type="button" class="text-xs text-primary hover:underline" @click="toggleGroup(namesOf(m))">
                                    {{ allOn(namesOf(m)) ? t('perm.clear_all') : t('perm.select_all') }}
                                </button>
                            </div>
                            <div class="grid gap-2">
                                <div v-for="g in m.resources" :key="g.resource" class="grid items-start gap-2 md:grid-cols-[11rem_1fr]">
                                    <label class="flex items-center gap-2 text-sm font-medium">
                                        <input
                                            type="checkbox"
                                            :checked="allOn(namesOf(g))"
                                            :disabled="locked"
                                            @change="toggleGroup(namesOf(g))"
                                        />
                                        {{ humanize(g.resource) }}
                                    </label>
                                    <div class="flex flex-wrap gap-x-4 gap-y-1">
                                        <label
                                            v-for="p in g.permissions"
                                            :key="p.name"
                                            class="flex items-center gap-1 text-sm"
                                            :class="{ 'opacity-50': !editable(p.name) }"
                                            :title="p.name"
                                        >
                                            <input type="checkbox" :checked="checked.includes(p.name)" :disabled="!editable(p.name)" @change="toggle(p.name)" />
                                            {{ humanize(p.action) }}
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </section>
                        <div v-if="!locked" class="flex items-center gap-3">
                            <Button :disabled="!dirty" @click="save">{{ t('perm.save') }}</Button>
                            <span v-if="dirty" class="text-xs text-amber-600">{{ t('perm.unsaved') }}</span>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </div>
    </AppLayout>
</template>
