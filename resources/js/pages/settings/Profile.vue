<script setup lang="ts">
import { TransitionRoot } from '@headlessui/vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

import DeleteUser from '@/components/DeleteUser.vue';
import HeadingSmall from '@/components/HeadingSmall.vue';
import InputError from '@/components/InputError.vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useInitials } from '@/composables/useInitials';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { type BreadcrumbItem, type SharedData, type User } from '@/types';

interface Props {
    mustVerifyEmail: boolean;
    status?: string;
}

defineProps<Props>();

const { t } = useI18n();
const { getInitials } = useInitials();
const page = usePage<SharedData>();
const user = computed(() => page.props.auth.user as User);

const breadcrumbs: BreadcrumbItem[] = [
    { title: t('nav.profile_settings'), href: '/settings/profile' },
];

const preview = ref<string | null>(user.value?.avatar ?? null);
const viewing = ref(false);

const form = useForm({
    _method: 'patch',
    name: user.value.name,
    email: user.value.email,
    avatar: null as File | null,
    remove_avatar: false as boolean,
});

watch(
    () => user.value?.avatar,
    (url) => {
        if (!form.avatar) {
            preview.value = url ?? null;
        }
    },
);

const passwordForm = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

const onAvatar = (ev: Event) => {
    const input = ev.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;
    form.avatar = file;
    form.remove_avatar = false;
    preview.value = file ? URL.createObjectURL(file) : (user.value.avatar ?? null);
};

const clearAvatar = () => {
    form.avatar = null;
    form.remove_avatar = true;
    preview.value = null;
};

const submit = () => {
    form.post(route('profile.update'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            form.avatar = null;
            form.remove_avatar = false;
            preview.value = (page.props.auth.user as User)?.avatar ?? null;
        },
    });
};

const updatePassword = () => {
    passwordForm.put(route('password.update'), {
        preserveScroll: true,
        onSuccess: () => passwordForm.reset(),
        onError: () => {
            if (passwordForm.errors.password) {
                passwordForm.reset('password', 'password_confirmation');
            }
            if (passwordForm.errors.current_password) {
                passwordForm.reset('current_password');
            }
        },
    });
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('nav.profile_settings')" />

        <SettingsLayout>
            <form class="flex flex-col space-y-6" enctype="multipart/form-data" @submit.prevent="submit">
                <HeadingSmall :title="t('users.avatar')" :description="t('users.avatar_hint')" />

                <div class="flex flex-wrap items-start gap-4">
                    <button
                        type="button"
                        class="group relative"
                        :disabled="!preview"
                        :title="preview ? t('common.view') : undefined"
                        @click="preview && (viewing = true)"
                    >
                        <Avatar class="h-24 w-24 rounded-xl ring-1 ring-border">
                            <AvatarImage v-if="preview" :src="preview" :alt="user.name" class="object-cover" />
                            <AvatarFallback class="rounded-xl text-xl font-semibold">
                                {{ getInitials(user.name) }}
                            </AvatarFallback>
                        </Avatar>
                        <span
                            v-if="preview"
                            class="absolute inset-0 grid place-items-center rounded-xl bg-black/40 text-xs font-medium text-white opacity-0 transition group-hover:opacity-100"
                        >
                            {{ t('common.view') }}
                        </span>
                    </button>

                    <div class="flex min-w-48 flex-col gap-2">
                        <Label for="avatar">{{ t('users.avatar') }}</Label>
                        <input
                            id="avatar"
                            type="file"
                            accept="image/png,image/jpeg,image/webp,.jpg,.jpeg,.png,.webp"
                            class="block w-full text-sm file:mr-3 file:rounded-md file:border-0 file:bg-primary file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-primary-foreground"
                            @change="onAvatar"
                        />
                        <InputError :message="form.errors.avatar" />
                        <div class="flex flex-wrap gap-2">
                            <Button v-if="preview" type="button" size="sm" variant="outline" @click="viewing = true">
                                {{ t('common.view') }}
                            </Button>
                            <Button v-if="preview || user.avatar" type="button" size="sm" variant="ghost" class="text-red-600" @click="clearAvatar">
                                {{ t('users.remove_avatar') }}
                            </Button>
                        </div>
                    </div>
                </div>

                <HeadingSmall title="Profile information" description="Update your name, email and profile picture" />

                <div class="grid gap-2">
                    <Label for="name">{{ t('common.name') }}</Label>
                    <Input id="name" class="mt-1 block w-full" v-model="form.name" required autocomplete="name" />
                    <InputError class="mt-2" :message="form.errors.name" />
                </div>

                <div class="grid gap-2">
                    <Label for="email">{{ t('common.email') }}</Label>
                    <Input id="email" type="email" class="mt-1 block w-full" v-model="form.email" required autocomplete="username" />
                    <InputError class="mt-2" :message="form.errors.email" />
                </div>

                <div v-if="mustVerifyEmail && !user.email_verified_at">
                    <p class="mt-2 text-sm text-neutral-800">
                        Your email address is unverified.
                        <Link
                            :href="route('verification.send')"
                            method="post"
                            as="button"
                            class="focus:outline-hidden rounded-md text-sm text-neutral-600 underline hover:text-neutral-900 focus:ring-2 focus:ring-offset-2"
                        >
                            Click here to re-send the verification email.
                        </Link>
                    </p>

                    <div v-if="status === 'verification-link-sent'" class="mt-2 text-sm font-medium text-green-600">
                        A new verification link has been sent to your email address.
                    </div>
                </div>

                <div class="flex items-center gap-4">
                    <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                    <TransitionRoot
                        :show="form.recentlySuccessful"
                        enter="transition ease-in-out"
                        enter-from="opacity-0"
                        leave="transition ease-in-out"
                        leave-to="opacity-0"
                    >
                        <p class="text-sm text-neutral-600">Saved.</p>
                    </TransitionRoot>
                </div>
            </form>

            <div class="flex flex-col space-y-6">
                <HeadingSmall title="Change password" description="Use your current password to set a new one" />

                <form class="space-y-6" @submit.prevent="updatePassword">
                    <div class="grid gap-2">
                        <Label for="current_password">Current password</Label>
                        <Input
                            id="current_password"
                            v-model="passwordForm.current_password"
                            type="password"
                            class="mt-1 block w-full"
                            autocomplete="current-password"
                            required
                        />
                        <InputError :message="passwordForm.errors.current_password" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="password">New password</Label>
                        <Input
                            id="password"
                            v-model="passwordForm.password"
                            type="password"
                            class="mt-1 block w-full"
                            autocomplete="new-password"
                            required
                        />
                        <InputError :message="passwordForm.errors.password" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="password_confirmation">Confirm new password</Label>
                        <Input
                            id="password_confirmation"
                            v-model="passwordForm.password_confirmation"
                            type="password"
                            class="mt-1 block w-full"
                            autocomplete="new-password"
                            required
                        />
                        <InputError :message="passwordForm.errors.password_confirmation" />
                    </div>

                    <div class="flex items-center gap-4">
                        <Button :disabled="passwordForm.processing">Save password</Button>
                        <TransitionRoot
                            :show="passwordForm.recentlySuccessful"
                            enter="transition ease-in-out"
                            enter-from="opacity-0"
                            leave="transition ease-in-out"
                            leave-to="opacity-0"
                        >
                            <p class="text-sm text-neutral-600">Saved.</p>
                        </TransitionRoot>
                    </div>
                </form>
            </div>

            <DeleteUser />
        </SettingsLayout>

        <div
            v-if="viewing && preview"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4"
            @click.self="viewing = false"
        >
            <div class="relative max-h-[90vh] max-w-[90vw]">
                <img :src="preview" :alt="user.name" class="max-h-[85vh] max-w-full rounded-lg object-contain shadow-lg" />
                <Button type="button" variant="secondary" class="absolute right-2 top-2" @click="viewing = false">
                    {{ t('common.close') }}
                </Button>
            </div>
        </div>
    </AppLayout>
</template>
