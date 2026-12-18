<script setup lang="ts">
import TextInput from '@/Components/forms/textInput.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { Button, Card, Message, Password, Toast } from 'primevue';
import { useToast } from 'primevue/usetoast';
import { ref, watch } from 'vue';

const toast = useToast();

const props = defineProps<{
    token: string;
    username?: string | null;
}>();

const form = useForm({
    token: props.token,
    password: '',
    password_confirmation: '',
});

const passwordStrength = ref<'weak' | 'medium' | 'strong'>('weak');

watch(
    () => form.password,
    (val) => {
        if (!val) passwordStrength.value = 'weak';
        else if (val.length < 8) passwordStrength.value = 'weak';
        else if (/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)/.test(val)) passwordStrength.value = 'strong';
        else if (/^(?=.*[a-zA-Z])(?=.*\d)/.test(val)) passwordStrength.value = 'medium';
        else passwordStrength.value = 'weak';
    },
);

const submit = () => {
    form.post(route('account.activate.store'), {
        preserveScroll: true,
        onError: (errors) => {
            const msg = errors.token
                ? String(errors.token)
                : errors.password
                  ? String(errors.password)
                  : 'Please check your input and try again.';
            toast.add({ severity: 'error', summary: 'Activation failed', detail: msg, life: 6000 });
        },
        onFinish: () => {
            form.reset('password', 'password_confirmation');
        },
    });
};
</script>

<template>
    <Head title="Activate account" />
    <GuestLayout>
        <Toast />

        <div class="max-w-md mx-auto py-8">
            <Card>
                <template #title>Activate your account</template>
                <template #subtitle>
                    Choose a password to activate
                    <span v-if="username" class="font-medium">{{ username }}</span>.
                </template>
                <template #content>
                    <Message severity="info" class="mb-4" :closable="false">
                        This link is single-use. After activation you will sign in with your username and new password.
                    </Message>

                    <form class="space-y-4" @submit.prevent="submit">
                        <div>
                            <label class="block text-sm font-medium mb-1">Password</label>
                            <Password
                                v-model="form.password"
                                :feedback="false"
                                toggle-mask
                                class="w-full"
                                input-class="w-full"
                                autocomplete="new-password"
                            />
                            <p v-if="form.errors.password" class="text-sm text-red-600 mt-1">
                                {{ form.errors.password }}
                            </p>
                            <p class="text-xs text-surface-500 mt-1">
                                Strength: {{ passwordStrength }}
                            </p>
                        </div>

                        <div>
                            <label class="block text-sm font-medium mb-1">Confirm password</label>
                            <Password
                                v-model="form.password_confirmation"
                                :feedback="false"
                                toggle-mask
                                class="w-full"
                                input-class="w-full"
                                autocomplete="new-password"
                            />
                        </div>

                        <p v-if="form.errors.token" class="text-sm text-red-600">
                            {{ form.errors.token }}
                        </p>

                        <Button
                            type="submit"
                            label="Activate account"
                            :loading="form.processing"
                            fluid
                        />

                        <p class="text-sm text-center text-surface-500">
                            Link expired?
                            <a :href="route('account.activate.resend.form')" class="text-primary hover:underline">
                                Request a new activation link
                            </a>
                        </p>
                    </form>
                </template>
            </Card>
        </div>
    </GuestLayout>
</template>
