<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type SharedData } from '@/types';
import AdminTabs from '@/components/AdminTabs.vue';
import { usePermission } from '@/composables/usePermission';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

interface UserRow {
    id: number;
    name: string;
    email: string;
    phone: string | null;
    avatar: string | null;
    is_active: boolean;
    roles: string[];
    sees_all_buildings: boolean;
    building_ids: number[];
    is_owner: boolean;
    overrides_count: number;
    last_login_at: string | null;
}

defineProps<{
    users: UserRow[];
    roles: string[];
    buildings: { id: number; code: string; name: string }[];
}>();

const { t } = useI18n();
const page = usePage<SharedData>();

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('users.title'), href: '/admin/users' },
]);

const form = useForm({
    name: '',
    email: '',
    phone: '',
    password: '',
    roles: [] as string[],
    building_ids: [] as number[],
    avatar: null as File | null,
});

const { can } = usePermission();
const isOwner = computed(() => page.props.auth.roles.includes('owner'));

// Edit name / e-mail / phone / password / avatar of one user, inside the table
const editingId = ref<number | null>(null);
const editPreview = ref<string | null>(null);
const edit = useForm({
    name: '',
    email: '',
    phone: '',
    password: '',
    avatar: null as File | null,
    remove_avatar: false as boolean,
});

function onAvatar(ev: Event, target: 'create' | 'edit') {
    const file = (ev.target as HTMLInputElement).files?.[0] ?? null;
    if (target === 'create') {
        form.avatar = file;
    } else {
        edit.avatar = file;
        edit.remove_avatar = false;
        editPreview.value = file ? URL.createObjectURL(file) : null;
    }
}

function startEdit(u: UserRow) {
    edit.clearErrors();
    edit.defaults({ name: u.name, email: u.email, phone: u.phone ?? '', password: '', avatar: null, remove_avatar: false }).reset();
    editPreview.value = u.avatar;
    editingId.value = u.id;
}

function saveEdit(u: UserRow) {
    edit
        .transform((data) => ({
            _method: 'put',
            name: data.name,
            email: data.email,
            phone: data.phone,
            password: data.password || undefined,
            remove_avatar: data.remove_avatar ? 1 : 0,
            ...(data.avatar ? { avatar: data.avatar } : {}),
        }))
        .post(route('admin.users.details', u.id), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                editingId.value = null;
                editPreview.value = null;
            },
        });
}

const submit = () => {
    form.post(route('admin.users.store'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            form.avatar = null;
        },
    });
};

const canAssign = (role: string) => role !== 'owner' || page.props.auth.roles.includes('owner');

function toggleRole(user: UserRow, role: string) {
    const roles = user.roles.includes(role) ? user.roles.filter((r) => r !== role) : [...user.roles, role];
    if (roles.length === 0) return;
    router.put(route('admin.users.update', user.id), { roles, is_active: user.is_active }, { preserveScroll: true });
}

function toggleActive(user: UserRow) {
    router.put(route('admin.users.update', user.id), { roles: user.roles, is_active: !user.is_active }, { preserveScroll: true });
}

function toggleBuilding(user: UserRow, buildingId: number) {
    const ids = user.building_ids.includes(buildingId) ? user.building_ids.filter((i) => i !== buildingId) : [...user.building_ids, buildingId];
    router.put(route('admin.users.buildings', user.id), { building_ids: ids }, { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('users.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-6 p-4">
            <h1 class="text-2xl font-semibold">{{ t('users.title') }}</h1>
            <AdminTabs active="users" />

            <Card>
                <CardHeader>
                    <CardTitle>{{ t('users.new') }}</CardTitle>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-4 md:grid-cols-2" @submit.prevent="submit">
                        <div class="grid gap-1">
                            <Label for="name">{{ t('common.name') }}</Label>
                            <Input id="name" v-model="form.name" required />
                            <InputError :message="form.errors.name" />
                        </div>
                        <div class="grid gap-1">
                            <Label for="email">{{ t('common.email') }}</Label>
                            <Input id="email" type="email" v-model="form.email" required />
                            <InputError :message="form.errors.email" />
                        </div>
                        <div class="grid gap-1">
                            <Label for="phone">{{ t('common.phone') }}</Label>
                            <Input id="phone" v-model="form.phone" />
                            <InputError :message="form.errors.phone" />
                        </div>
                        <div class="grid gap-1">
                            <Label for="password">{{ t('common.password') }}</Label>
                            <Input id="password" type="password" v-model="form.password" required />
                            <InputError :message="form.errors.password" />
                        </div>
                        <div class="grid gap-1 md:col-span-2">
                            <Label for="avatar">{{ t('users.avatar') }}</Label>
                            <Input id="avatar" type="file" accept="image/png,image/jpeg,image/webp" @change="onAvatar($event, 'create')" />
                            <p class="text-xs text-muted-foreground">{{ t('users.avatar_hint') }}</p>
                            <InputError :message="form.errors.avatar" />
                        </div>
                        <div class="grid gap-2 md:col-span-2">
                            <Label>{{ t('common.roles') }}</Label>
                            <div class="flex flex-wrap gap-3">
                                <label v-for="r in roles" :key="r" class="flex items-center gap-1 text-sm" :class="{ 'opacity-40': !canAssign(r) }">
                                    <input type="checkbox" :value="r" v-model="form.roles" :disabled="!canAssign(r)" />
                                    {{ r }}
                                </label>
                            </div>
                            <InputError :message="form.errors.roles" />
                            <p class="text-xs text-muted-foreground">{{ t('users.hint') }}</p>
                            <p class="text-xs text-muted-foreground">
                                {{ t('users.roles_hint') }}
                                <Link v-if="can('core.roles.manage')" :href="route('admin.roles.index')" class="text-primary hover:underline">{{ t('admin_tabs.roles') }}</Link>
                            </p>
                        </div>
                        <div class="grid gap-2 md:col-span-2">
                            <Label>{{ t('users.building_access') }}</Label>
                            <div class="flex flex-wrap gap-3">
                                <label v-for="b in buildings" :key="b.id" class="flex items-center gap-1 text-sm">
                                    <input type="checkbox" :value="b.id" v-model="form.building_ids" />
                                    {{ b.name }}
                                </label>
                                <span v-if="buildings.length === 0" class="text-xs text-muted-foreground">—</span>
                            </div>
                            <InputError :message="form.errors.building_ids" />
                            <p class="text-xs text-muted-foreground">{{ t('users.buildings_hint') }}</p>
                        </div>
                        <div class="md:col-span-2">
                            <Button v-if="can('core.users.add')" type="submit" :disabled="form.processing">{{ t('users.add') }}</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('common.name') }}</th>
                                <th class="px-4 py-2">{{ t('common.roles') }}</th>
                                <th class="px-4 py-2">{{ t('users.building_access') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="u in users" :key="u.id" class="border-b align-top last:border-0">
                                <td class="px-4 py-2">
                                    <template v-if="editingId !== u.id">
                                        <div class="flex items-start gap-3">
                                            <img
                                                v-if="u.avatar"
                                                :src="u.avatar"
                                                :alt="u.name"
                                                class="h-10 w-10 shrink-0 rounded-lg object-cover ring-1 ring-border"
                                            />
                                            <div
                                                v-else
                                                class="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-muted text-xs font-semibold text-muted-foreground"
                                            >
                                                {{ u.name.slice(0, 1).toUpperCase() }}
                                            </div>
                                            <div class="min-w-0">
                                                <div class="font-medium">{{ u.name }}</div>
                                                <div class="text-xs text-muted-foreground">{{ u.email }}</div>
                                                <div v-if="u.phone" class="text-xs text-muted-foreground">{{ u.phone }}</div>
                                                <div class="text-xs text-muted-foreground">{{ t('users.last_login') }}: {{ u.last_login_at ?? t('users.never') }}</div>
                                                <div class="mt-1 flex flex-wrap gap-1">
                                                    <Button v-if="can('core.users.edit')" size="sm" variant="outline" class="h-7 px-2 text-xs" :disabled="u.is_owner && !isOwner" @click="startEdit(u)">
                                                        {{ t('common.edit') }}
                                                    </Button>
                                                    <Button v-if="can('core.users.permissions')" as-child size="sm" variant="outline" class="h-7 px-2 text-xs">
                                                        <Link :href="route('admin.users.permissions', u.id)">
                                                            {{ t('users.permissions') }}
                                                            <span v-if="u.overrides_count" class="ml-1 rounded bg-primary/10 px-1 text-primary">{{ u.overrides_count }}</span>
                                                        </Link>
                                                    </Button>
                                                </div>
                                            </div>
                                        </div>
                                    </template>
                                    <form v-else class="grid min-w-56 gap-2" @submit.prevent="saveEdit(u)">
                                        <div class="flex items-center gap-3">
                                            <img
                                                v-if="editPreview"
                                                :src="editPreview"
                                                alt=""
                                                class="h-12 w-12 rounded-lg object-cover ring-1 ring-border"
                                            />
                                            <div
                                                v-else
                                                class="grid h-12 w-12 place-items-center rounded-lg bg-muted text-xs font-semibold text-muted-foreground"
                                            >
                                                {{ edit.name.slice(0, 1).toUpperCase() || '?' }}
                                            </div>
                                            <div class="min-w-0 flex-1 space-y-1">
                                                <Input type="file" accept="image/png,image/jpeg,image/webp" class="text-xs" @change="onAvatar($event, 'edit')" />
                                                <button
                                                    v-if="editPreview && !edit.remove_avatar"
                                                    type="button"
                                                    class="text-xs text-red-600 hover:underline"
                                                    @click="edit.remove_avatar = true; edit.avatar = null; editPreview = null"
                                                >
                                                    {{ t('users.remove_avatar') }}
                                                </button>
                                            </div>
                                        </div>
                                        <InputError :message="edit.errors.avatar" />
                                        <Input v-model="edit.name" :placeholder="t('common.name')" required />
                                        <InputError :message="edit.errors.name" />
                                        <Input v-model="edit.email" type="email" :placeholder="t('common.email')" required />
                                        <InputError :message="edit.errors.email" />
                                        <Input v-model="edit.phone" :placeholder="t('common.phone')" />
                                        <InputError :message="edit.errors.phone" />
                                        <Input v-model="edit.password" type="password" :placeholder="t('users.new_password')" autocomplete="new-password" />
                                        <InputError :message="edit.errors.password" />
                                        <div class="flex gap-2">
                                            <Button type="submit" size="sm" :disabled="edit.processing">{{ t('common.save') }}</Button>
                                            <Button type="button" size="sm" variant="outline" @click="editingId = null; editPreview = null">{{ t('common.cancel') }}</Button>
                                        </div>
                                    </form>
                                </td>
                                <td class="px-4 py-2">
                                    <div class="flex flex-wrap gap-x-3 gap-y-1">
                                        <label v-for="r in roles" :key="r" class="flex items-center gap-1 text-xs" :class="{ 'opacity-40': !canAssign(r) }">
                                            <input type="checkbox" :checked="u.roles.includes(r)" :disabled="!canAssign(r) || !can('core.users.change_roles')" @change="toggleRole(u, r)" />
                                            {{ r }}
                                        </label>
                                    </div>
                                </td>
                                <td class="px-4 py-2">
                                    <span v-if="u.sees_all_buildings" class="text-xs text-muted-foreground">{{ t('users.all_buildings') }}</span>
                                    <div v-else class="flex flex-wrap gap-x-3 gap-y-1">
                                        <label v-for="b in buildings" :key="b.id" class="flex items-center gap-1 text-xs">
                                            <input type="checkbox" :checked="u.building_ids.includes(b.id)" :disabled="!can('core.users.building_access')" @change="toggleBuilding(u, b.id)" />
                                            {{ b.name }}
                                        </label>
                                        <span v-if="buildings.length === 0" class="text-xs text-muted-foreground">—</span>
                                    </div>
                                </td>
                                <td class="px-4 py-2">
                                    <Button
                                        v-if="can('core.users.toggle_active')"
                                        size="sm"
                                        :variant="u.is_active ? 'secondary' : 'destructive'"
                                        :disabled="u.id === page.props.auth.user.id"
                                        @click="toggleActive(u)"
                                    >
                                        {{ u.is_active ? t('common.active') : t('common.inactive') }}
                                    </Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
