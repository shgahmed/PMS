<script setup lang="ts">
import AdminTabs from '@/components/AdminTabs.vue';
import UserRoleAssign from '@/components/UserRoleAssign.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { humanize, namesOf, type ModuleGroup } from '@/lib/permissions';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

type State = 'inherit' | 'allow' | 'deny';

const props = defineProps<{
    target: { id: number; name: string; email: string; roles: string[]; is_owner: boolean; is_self: boolean; category?: string };
    assignableRoles?: string[];
    viewerIsOwner?: boolean;
    matrix: ModuleGroup[];
    fromRoles: string[];
    allow: string[];
    deny: string[];
    grantable: string[];
}>();

const { t } = useI18n();

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('users.title'), href: '/admin/users' },
    { title: props.target.name, href: route('admin.users.permissions', props.target.id) },
]);

const fromRole = computed(() => new Set(props.fromRoles));
const grantable = computed(() => new Set(props.grantable));
const visible = computed(() => new Set(props.matrix.flatMap(namesOf)));
const locked = computed(() => props.target.is_owner || props.target.is_self);

const states = ref<Record<string, State>>({});
const reload = () => {
    const s: Record<string, State> = {};
    props.allow.forEach((p) => (s[p] = 'allow'));
    props.deny.forEach((p) => (s[p] = 'deny'));
    states.value = s;
};
watch(() => [props.allow, props.deny, props.target.id], reload, { immediate: true });

const stateOf = (name: string): State => states.value[name] ?? 'inherit';
const isOn = (name: string) => (stateOf(name) === 'allow' ? true : stateOf(name) === 'deny' ? false : fromRole.value.has(name));

/** inherit -> change it (deny if the role gives it, allow if not) -> back to inherit */
function cycle(name: string) {
    if (locked.value) return;
    const next = { ...states.value };
    if (stateOf(name) !== 'inherit') delete next[name];
    else next[name] = fromRole.value.has(name) ? 'deny' : 'allow';
    states.value = next;
}

const canChange = (name: string) => !locked.value && (stateOf(name) !== 'inherit' || fromRole.value.has(name) || grantable.value.has(name));

const names = (state: State) => Object.entries(states.value).filter(([, s]) => s === state).map(([p]) => p);
const customCount = computed(() => Object.keys(states.value).length);
const effectiveCount = computed(() => [...visible.value].filter(isOn).length);
const dirty = computed(() => {
    const key = (a: string[]) => [...a].sort().join('|');
    return key(names('allow')) !== key(props.allow.filter((p) => visible.value.has(p))) || key(names('deny')) !== key(props.deny.filter((p) => visible.value.has(p)));
});

function save() {
    router.put(
        route('admin.users.permissions.update', props.target.id),
        {
            allow: [...names('allow'), ...props.allow.filter((p) => !visible.value.has(p))],   // switched-off modules stay as they are
            deny: [...names('deny'), ...props.deny.filter((p) => !visible.value.has(p))],
        },
        { preserveScroll: true },
    );
}

const chip = (name: string) => {
    const s = stateOf(name);
    if (s === 'allow') return 'border-emerald-600 bg-emerald-600 text-white';
    if (s === 'deny') return 'border-red-500 bg-red-50 text-red-700 line-through';
    return fromRole.value.has(name) ? 'border-emerald-300 bg-emerald-50 text-emerald-800' : 'border-dashed text-muted-foreground';
};
</script>

<template>
    <Head :title="t('perm.user_title', { name: target.name })" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('users.title') }}</h1>
            <AdminTabs active="users" />

            <Card>
                <CardHeader class="flex flex-row flex-wrap items-center justify-between gap-2">
                    <div>
                        <CardTitle>{{ t('perm.user_title', { name: target.name }) }}</CardTitle>
                        <p class="text-xs text-muted-foreground">
                            {{ target.email }} · {{ t('common.roles') }}: {{ target.roles.join(', ') || '—' }} ·
                            {{ t('perm.effective', { n: effectiveCount }) }}
                            <template v-if="customCount"> · {{ t('perm.custom_n', { n: customCount }) }}</template>
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button as-child size="sm" variant="outline"><Link :href="route('admin.users.index')">{{ t('perm.back_users') }}</Link></Button>
                        <Button v-if="!locked" size="sm" variant="outline" :disabled="!customCount" @click="states = {}">{{ t('perm.reset_custom') }}</Button>
                        <Button v-if="!locked" size="sm" :disabled="!dirty" @click="save">{{ t('perm.save') }}</Button>
                    </div>
                </CardHeader>
                <CardContent class="flex flex-col gap-5">
                    <UserRoleAssign :user="target" :roles="assignableRoles ?? []" :viewer-is-owner="viewerIsOwner" :dirty="dirty" />
                    <p v-if="target.is_owner" class="rounded-md bg-muted p-3 text-sm">{{ t('perm.owner_note') }}</p>
                    <p v-else-if="target.is_self" class="rounded-md bg-muted p-3 text-sm">{{ t('perm.self_note') }}</p>
                    <p v-else class="text-sm text-muted-foreground">{{ t('perm.user_hint') }}</p>

                    <div class="flex flex-wrap gap-3 text-xs">
                        <span class="rounded border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-emerald-800">{{ t('perm.legend_role') }}</span>
                        <span class="rounded border border-emerald-600 bg-emerald-600 px-2 py-0.5 text-white">{{ t('perm.legend_allow') }}</span>
                        <span class="rounded border border-red-500 bg-red-50 px-2 py-0.5 text-red-700 line-through">{{ t('perm.legend_deny') }}</span>
                        <span class="rounded border border-dashed px-2 py-0.5 text-muted-foreground">{{ t('perm.legend_off') }}</span>
                    </div>

                    <section v-for="m in matrix" :key="m.module">
                        <h3 class="mb-2 border-b pb-1 font-medium">{{ t(`dashboard.module_${m.module}`) }}</h3>
                        <div class="grid gap-2">
                            <div v-for="g in m.resources" :key="g.resource" class="grid items-start gap-2 md:grid-cols-[11rem_1fr]">
                                <span class="text-sm font-medium">{{ humanize(g.resource) }}</span>
                                <div class="flex flex-wrap gap-2">
                                    <button
                                        v-for="p in g.permissions"
                                        :key="p.name"
                                        type="button"
                                        class="rounded border px-2 py-0.5 text-xs transition disabled:cursor-not-allowed disabled:opacity-50"
                                        :class="chip(p.name)"
                                        :disabled="!canChange(p.name)"
                                        :title="p.name"
                                        @click="cycle(p.name)"
                                    >
                                        {{ humanize(p.action) }}
                                    </button>
                                </div>
                            </div>
                        </div>
                    </section>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
