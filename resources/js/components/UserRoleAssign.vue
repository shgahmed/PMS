<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { usePermission } from '@/composables/usePermission';
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    user: { id: number; roles: string[]; category?: string; is_owner: boolean; is_self: boolean };
    roles: string[];
    viewerIsOwner?: boolean;
    dirty?: boolean;
}>();

const { t } = useI18n();
const { can } = usePermission();
const saving = ref(false);
const error = ref('');

const isCustomer = computed(() => props.user.category === 'customer');
const locked = computed(
    () => !can('core.users.change_roles') || (props.user.is_owner && !props.viewerIsOwner) || (props.user.is_self && !props.viewerIsOwner),
);
const shown = computed(() => [...new Set([...props.roles, ...props.user.roles])].sort());
const disabled = (role: string) =>
    locked.value || saving.value || !!props.dirty || !props.roles.includes(role) || (props.user.is_self && props.user.is_owner && role === 'owner');

function toggle(role: string, ev: Event) {
    const box = ev.target as HTMLInputElement;
    const roles = box.checked ? [...props.user.roles, role] : props.user.roles.filter((r) => r !== role);
    error.value = '';
    saving.value = true;
    router.put(
        route('admin.users.update', props.user.id),
        { roles },
        {
            preserveScroll: true,
            onError: (errors) => {
                box.checked = props.user.roles.includes(role);
                error.value = Object.values(errors)[0] ?? '';
            },
            onFinish: () => (saving.value = false),
        },
    );
}
</script>

<template>
    <section class="grid gap-2 rounded-md border p-3">
        <h3 class="text-sm font-medium">
            {{ t('perm.assign_roles') }}
            <span v-if="user.category" class="ml-1 text-xs font-normal text-muted-foreground">· {{ t(`users.categories.${user.category}`) }}</span>
        </h3>
        <p v-if="isCustomer" class="text-xs text-muted-foreground">{{ t('perm.customer_role_fixed') }}</p>
        <template v-else>
            <div class="flex flex-wrap gap-x-4 gap-y-2">
                <label v-for="r in shown" :key="r" class="flex items-center gap-1.5 text-sm" :class="{ 'opacity-50': disabled(r) && !saving }">
                    <input type="checkbox" :checked="user.roles.includes(r)" :disabled="disabled(r)" @change="toggle(r, $event)" />
                    {{ r }}
                </label>
            </div>
            <p v-if="dirty" class="text-xs text-amber-600">{{ t('perm.save_before_roles') }}</p>
            <p v-else-if="!locked" class="text-xs text-muted-foreground">{{ t('perm.assign_roles_hint') }}</p>
            <InputError :message="error" />
        </template>
    </section>
</template>
