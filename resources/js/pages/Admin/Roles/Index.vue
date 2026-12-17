<script setup lang="ts">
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
}>();

const { t } = useI18n();

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('admin_tabs.roles'), href: '/admin/roles' },
]);

const selectedId = ref<number>(props.roles.find((r) => !r.is_owner)?.id ?? props.roles[0]?.id);
const role = computed(() => props.roles.find((r) => r.id === selectedId.value));
const locked = computed(() => !role.value || role.value.is_owner);

const checked = ref<string[]>([]);
const reload = () => (checked.value = [...(role.value?.permissions ?? [])]);
watch([selectedId, () => props.roles], reload, { immediate: true });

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
const create = () => form.post(route('admin.roles.store'), { preserveScroll: true, onSuccess: () => form.reset() });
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
                                @click="selectedId = r.id"
                            >
                                <span>
                                    {{ r.name }}
                                    <span v-if="!r.is_system" class="ml-1 rounded bg-primary/10 px-1 text-[10px] text-primary">{{ t('perm.custom') }}</span>
                                </span>
                                <span class="text-xs text-muted-foreground">{{ r.users_count }}</span>
                            </button>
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
                                </div>
                                <Button type="submit" size="sm" :disabled="form.processing">{{ t('perm.create') }}</Button>
                            </form>
                        </CardContent>
                    </Card>
                </div>

                <!-- Permissions of the selected role -->
                <Card v-if="role">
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
                            <Button v-if="role.is_system" size="sm" variant="outline" @click="reset">{{ t('perm.reset') }}</Button>
                            <Button v-else size="sm" variant="destructive" @click="destroy">{{ t('perm.delete') }}</Button>
                            <Button size="sm" :disabled="!dirty" @click="save">{{ t('perm.save') }}</Button>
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
