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

type Category = 'staff' | 'management' | 'customer';

interface UserRow {
    id: number;
    name: string;
    email: string;
    phone: string | null;
    avatar: string | null;
    is_active: boolean;
    roles: string[];
    category: 'staff' | 'management' | 'customer';
    tenant: string | null;
    sees_all_buildings: boolean;
    property_ids: number[];
    is_owner: boolean;
    overrides_count: number;
    last_login_at: string | null;
}

const props = defineProps<{
    users: UserRow[];
    tenants: { id: number; name: string; phone: string | null }[];
    properties: { id: number; code: string; name: string; kind: string }[];
    canDelete?: boolean;
    canChangePassword?: boolean;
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
    category: 'staff' as 'staff' | 'management' | 'customer',
    tenant_id: '' as number | string,
    property_ids: [] as number[],
    avatar: null as File | null,
});

const listCategory = ref<'all' | 'staff' | 'management' | 'customer'>('all');
const categories = ['staff', 'management', 'customer'] as const;
const visibleUsers = computed(() => (listCategory.value === 'all' ? props.users : props.users.filter((u) => u.category === listCategory.value)));

function setCategory(category: Category) {
    if ((category === 'customer') !== (form.category === 'customer')) {
        form.tenant_id = '';
        form.property_ids = [];
    }
    form.category = category;
}

const allPropertyIds = computed(() => props.properties.map((p) => p.id));
const hasAll = (ids: number[]) => allPropertyIds.value.length > 0 && allPropertyIds.value.every((id) => ids.includes(id));
const kindLabel = (kind: string) => t(`props.kind.${kind}`, kind);

const { can } = usePermission();
const isOwner = computed(() => page.props.auth.roles.includes('owner'));

// Edit name / e-mail / phone / avatar of one user, inside the table
const editingId = ref<number | null>(null);
const editPreview = ref<string | null>(null);
const edit = useForm({
    name: '',
    email: '',
    phone: '',
    avatar: null as File | null,
    remove_avatar: false as boolean,
});

const passwordUserId = ref<number | null>(null);
const passwordForm = useForm({
    password: '',
    password_confirmation: '',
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
    passwordUserId.value = null;
    edit.clearErrors();
    edit.defaults({ name: u.name, email: u.email, phone: u.phone ?? '', avatar: null, remove_avatar: false }).reset();
    editPreview.value = u.avatar;
    editingId.value = u.id;
}

function startPassword(u: UserRow) {
    editingId.value = null;
    editPreview.value = null;
    passwordForm.clearErrors();
    passwordForm.reset();
    passwordUserId.value = u.id;
}

function savePassword(u: UserRow) {
    passwordForm.put(route('admin.users.password', u.id), {
        preserveScroll: true,
        onSuccess: () => {
            passwordUserId.value = null;
            passwordForm.reset();
        },
    });
}

function saveEdit(u: UserRow) {
    edit
        .transform((data) => ({
            _method: 'put',
            name: data.name,
            email: data.email,
            phone: data.phone,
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
            form.category = 'staff';
            form.tenant_id = '';
            form.avatar = null;
        },
    });
};

const isSelf = (user: UserRow) => user.id === page.props.auth.user.id;
const canEditCategory = (user: UserRow) => can('core.users.edit') && (!user.is_owner || isOwner.value);
const categoryAllowed = (user: UserRow, category: Category) => {
    if (category === user.category || (category !== 'customer' && user.category !== 'customer')) return true;
    if (!can('core.users.change_roles')) return false;
    return category !== 'customer' || (!user.is_owner && !isSelf(user));
};

// Choosing Customer waits here until a tenant is picked.
const pendingCustomer = ref<number | null>(null);
const pendingTenant = ref<number | string>('');
const categoryError = ref<{ id: number; message: string } | null>(null);

function saveCategory(user: UserRow, category: Category, tenantId?: number | string, select?: HTMLSelectElement) {
    categoryError.value = null;
    router.put(
        route('admin.users.category', user.id),
        { category, ...(tenantId ? { tenant_id: tenantId } : {}) },
        {
            preserveScroll: true,
            onSuccess: () => {
                pendingCustomer.value = null;
                pendingTenant.value = '';
            },
            onError: (errors) => {
                if (select) select.value = user.category;
                categoryError.value = { id: user.id, message: Object.values(errors)[0] ?? '' };
            },
        },
    );
}

function askTenant(user: UserRow) {
    categoryError.value = null;
    pendingCustomer.value = user.id;
    pendingTenant.value = '';
}

function changeCategory(user: UserRow, ev: Event) {
    const select = ev.target as HTMLSelectElement;
    const category = select.value as Category;
    pendingCustomer.value = null;
    categoryError.value = null;
    if (category === user.category) return;
    if (category === 'customer') {
        askTenant(user);
        return;
    }
    if (user.category === 'customer' && !confirm(t('users.confirm_leave_customer', { name: user.name }))) {
        select.value = user.category;
        return;
    }
    saveCategory(user, category, undefined, select);
}

function toggleActive(user: UserRow) {
    router.put(route('admin.users.update', user.id), { is_active: !user.is_active }, { preserveScroll: true });
}

function deleteUser(user: UserRow) {
    if (!confirm(t('users.confirm_delete', { name: user.name }))) return;
    router.delete(route('admin.users.destroy', user.id), { preserveScroll: true });
}

function saveProperties(user: UserRow, ids: number[]) {
    router.put(route('admin.users.buildings', user.id), { property_ids: ids }, { preserveScroll: true });
}

function toggleProperty(user: UserRow, propertyId: number) {
    const current = user.property_ids.filter((i) => allPropertyIds.value.includes(i));
    saveProperties(user, current.includes(propertyId) ? current.filter((i) => i !== propertyId) : [...current, propertyId]);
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
                            <Label>{{ t('users.category') }}</Label>
                            <div class="flex flex-wrap gap-2">
                                <button
                                    v-for="category in categories"
                                    :key="category"
                                    type="button"
                                    class="rounded-lg border px-3 py-1.5 text-sm"
                                    :class="form.category === category ? 'border-primary bg-primary text-primary-foreground' : 'border-border'"
                                    @click="setCategory(category)"
                                >
                                    {{ t(`users.categories.${category}`) }}
                                </button>
                            </div>
                            <InputError :message="form.errors.category" />
                            <p class="text-xs text-muted-foreground">{{ t(`users.category_hints.${form.category}`) }}</p>
                            <p v-if="form.category !== 'customer'" class="text-xs text-muted-foreground">
                                {{ t('users.roles_later') }}
                                <Link v-if="can('core.roles.manage')" :href="route('admin.roles.index')" class="text-primary hover:underline">{{ t('admin_tabs.roles') }}</Link>
                                <template v-else>{{ t('admin_tabs.roles') }}</template>
                            </p>
                        </div>
                        <div v-if="form.category === 'customer'" class="grid gap-1 md:col-span-2">
                            <Label for="tenant_id">{{ t('users.tenant') }}</Label>
                            <select id="tenant_id" v-model="form.tenant_id" required class="h-10 rounded-md border border-input bg-background px-3 text-sm">
                                <option value="">{{ t('users.pick_tenant') }}</option>
                                <option v-for="tenant in tenants" :key="tenant.id" :value="tenant.id">{{ tenant.name }}{{ tenant.phone ? ` · ${tenant.phone}` : '' }}</option>
                            </select>
                            <InputError :message="form.errors.tenant_id" />
                            <p class="text-xs text-muted-foreground">{{ t('users.tenant_hint') }}</p>
                        </div>
                        <div v-else class="grid gap-2 md:col-span-2">
                            <Label>{{ t('users.property_access') }}</Label>
                            <div class="flex flex-wrap gap-3">
                                <label v-if="properties.length > 1" class="flex items-center gap-1 text-sm font-medium">
                                    <input type="checkbox" :checked="hasAll(form.property_ids)" @change="form.property_ids = ($event.target as HTMLInputElement).checked ? [...allPropertyIds] : []" />
                                    {{ t('users.all_properties') }}
                                </label>
                                <label v-for="p in properties" :key="p.id" class="flex items-center gap-1 text-sm">
                                    <input type="checkbox" :value="p.id" v-model="form.property_ids" />
                                    {{ p.name }}
                                    <span class="text-xs text-muted-foreground">({{ kindLabel(p.kind) }})</span>
                                </label>
                                <span v-if="properties.length === 0" class="text-xs text-muted-foreground">—</span>
                            </div>
                            <InputError :message="form.errors.property_ids" />
                            <p class="text-xs text-muted-foreground">{{ t('users.properties_hint') }}</p>
                        </div>
                        <div class="md:col-span-2">
                            <Button v-if="can('core.users.add')" type="submit" :disabled="form.processing">{{ t('users.add') }}</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <div class="flex flex-wrap gap-2">
                <button
                    type="button"
                    class="rounded-lg border px-3 py-1.5 text-sm"
                    :class="listCategory === 'all' ? 'border-primary bg-primary text-primary-foreground' : 'border-border'"
                    @click="listCategory = 'all'"
                >
                    {{ t('users.categories.all') }}
                </button>
                <button
                    v-for="category in categories"
                    :key="category"
                    type="button"
                    class="rounded-lg border px-3 py-1.5 text-sm"
                    :class="listCategory === category ? 'border-primary bg-primary text-primary-foreground' : 'border-border'"
                    @click="listCategory = category"
                >
                    {{ t(`users.categories.${category}`) }}
                </button>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('common.name') }}</th>
                                <th class="px-4 py-2">{{ t('users.category') }}</th>
                                <th class="px-4 py-2">{{ t('users.property_access') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="u in visibleUsers" :key="u.id" class="border-b align-top last:border-0">
                                <td class="px-4 py-2">
                                    <template v-if="editingId !== u.id && passwordUserId !== u.id">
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
                                                    <Button v-if="canChangePassword" size="sm" variant="outline" class="h-7 px-2 text-xs" @click="startPassword(u)">
                                                        {{ t('common.password') }}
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
                                    <form v-else-if="passwordUserId === u.id" class="grid min-w-56 gap-2" @submit.prevent="savePassword(u)">
                                        <div class="text-sm font-medium">{{ t('users.change_password', { name: u.name }) }}</div>
                                        <Input v-model="passwordForm.password" type="password" :placeholder="t('users.new_password_set')" autocomplete="new-password" required />
                                        <InputError :message="passwordForm.errors.password" />
                                        <Input v-model="passwordForm.password_confirmation" type="password" :placeholder="t('users.confirm_password')" autocomplete="new-password" required />
                                        <InputError :message="passwordForm.errors.password_confirmation" />
                                        <div class="flex gap-2">
                                            <Button type="submit" size="sm" :disabled="passwordForm.processing">{{ t('common.save') }}</Button>
                                            <Button type="button" size="sm" variant="outline" @click="passwordUserId = null; passwordForm.reset()">{{ t('common.cancel') }}</Button>
                                        </div>
                                    </form>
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
                                        <div class="flex gap-2">
                                            <Button type="submit" size="sm" :disabled="edit.processing">{{ t('common.save') }}</Button>
                                            <Button type="button" size="sm" variant="outline" @click="editingId = null; editPreview = null">{{ t('common.cancel') }}</Button>
                                        </div>
                                    </form>
                                </td>
                                <td class="px-4 py-2">
                                    <div class="grid max-w-56 gap-1.5">
                                        <select
                                            v-if="canEditCategory(u)"
                                            :value="pendingCustomer === u.id ? 'customer' : u.category"
                                            :aria-label="`${t('users.category')}: ${u.name}`"
                                            class="h-9 rounded-md border border-input bg-background px-2 pr-8 text-sm"
                                            @change="changeCategory(u, $event)"
                                        >
                                            <option v-for="category in categories" :key="category" :value="category" :disabled="!categoryAllowed(u, category)">
                                                {{ t(`users.categories.${category}`) }}
                                            </option>
                                        </select>
                                        <div v-else class="font-medium">{{ t(`users.categories.${u.category}`) }}</div>
                                        <div v-if="u.tenant" class="text-xs text-muted-foreground">{{ u.tenant }}</div>
                                        <button
                                            v-else-if="u.category === 'customer' && canEditCategory(u) && pendingCustomer !== u.id"
                                            type="button"
                                            class="justify-self-start text-xs text-primary hover:underline"
                                            @click="askTenant(u)"
                                        >
                                            {{ t('users.pick_tenant') }}
                                        </button>
                                        <form v-if="pendingCustomer === u.id" class="grid gap-1.5" @submit.prevent="saveCategory(u, 'customer', pendingTenant)">
                                            <select v-model="pendingTenant" required :aria-label="t('users.tenant')" class="h-9 rounded-md border border-input bg-background px-2 text-sm">
                                                <option value="">{{ t('users.pick_tenant') }}</option>
                                                <option v-for="tenant in tenants" :key="tenant.id" :value="tenant.id">{{ tenant.name }}{{ tenant.phone ? ` · ${tenant.phone}` : '' }}</option>
                                            </select>
                                            <p v-if="u.category !== 'customer'" class="text-xs text-muted-foreground">{{ t('users.become_customer_hint') }}</p>
                                            <div class="flex gap-2">
                                                <Button type="submit" size="sm" :disabled="!pendingTenant">{{ t('common.save') }}</Button>
                                                <Button type="button" size="sm" variant="outline" @click="pendingCustomer = null; categoryError = null">{{ t('common.cancel') }}</Button>
                                            </div>
                                        </form>
                                        <InputError v-if="categoryError?.id === u.id" :message="categoryError.message" />
                                    </div>
                                </td>
                                <td class="px-4 py-2">
                                    <span v-if="u.sees_all_buildings" class="text-xs text-muted-foreground">{{ t('users.all_properties') }}</span>
                                    <div v-else class="flex flex-wrap gap-x-3 gap-y-1">
                                        <label v-if="properties.length > 1" class="flex items-center gap-1 text-xs font-medium">
                                            <input
                                                type="checkbox"
                                                :checked="hasAll(u.property_ids)"
                                                :disabled="!can('core.users.building_access')"
                                                @change="saveProperties(u, ($event.target as HTMLInputElement).checked ? [...allPropertyIds] : [])"
                                            />
                                            {{ t('users.all_properties') }}
                                        </label>
                                        <label v-for="p in properties" :key="p.id" class="flex items-center gap-1 text-xs" :title="kindLabel(p.kind)">
                                            <input type="checkbox" :checked="u.property_ids.includes(p.id)" :disabled="!can('core.users.building_access')" @change="toggleProperty(u, p.id)" />
                                            {{ p.name }}
                                        </label>
                                        <span v-if="properties.length === 0" class="text-xs text-muted-foreground">—</span>
                                    </div>
                                </td>
                                <td class="px-4 py-2">
                                    <div class="flex w-fit flex-col items-stretch gap-1.5">
                                        <Button
                                            v-if="can('core.users.toggle_active')"
                                            size="sm"
                                            :variant="u.is_active ? 'secondary' : 'destructive'"
                                            :disabled="isSelf(u)"
                                            @click="toggleActive(u)"
                                        >
                                            {{ u.is_active ? t('common.active') : t('common.inactive') }}
                                        </Button>
                                        <Button
                                            v-if="canDelete"
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            class="border-red-300 text-red-600 hover:bg-red-50 hover:text-red-700"
                                            :disabled="isSelf(u)"
                                            @click="deleteUser(u)"
                                        >
                                            {{ t('common.delete') }}
                                        </Button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
