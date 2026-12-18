<script setup lang="ts">
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { Button, Card, InputText, Message, Toast } from 'primevue';
import { computed } from 'vue';

const page = usePage();
const status = computed(() => (page.props.flash as { status?: string } | undefined)?.status
    ?? (page.props as { status?: string }).status);

const form = useForm({
    username: '',
});

const submit = () => {
    form.post(route('account.activate.resend'), {
        preserveScroll: true,
        onFinish: () => {
            form.reset('username');
        },
    });
};
</script>

<template>
    <Head title="Resend activation link" />
    <GuestLayout>
        <Toast />

        <div class="max-w-md mx-auto py-8">
            <Card>
                <template #title>Resend activation link</template>
                <template #subtitle>
                    Enter your username. If an activatable account exists, a new link will be sent to the email on file.
                </template>
                <template #content>
                    <Message
                        v-if="status"
                        severity="success"
                        class="mb-4"
                        :closable="false"
                    >
                        {{ status }}
                    </Message>

                    <form class="space-y-4" @submit.prevent="submit">
                        <div>
                            <label class="block text-sm font-medium mb-1" for="username">Username</label>
                            <InputText
                                id="username"
                                v-model="form.username"
                                class="w-full"
                                autocomplete="username"
                            />
                            <p v-if="form.errors.username" class="text-sm text-red-600 mt-1">
                                {{ form.errors.username }}
                            </p>
                        </div>

                        <Button
                            type="submit"
                            label="Send activation link"
                            :loading="form.processing"
                            fluid
                        />

                        <p class="text-sm text-center text-surface-500">
                            <Link :href="route('login')" class="text-primary hover:underline">
                                Back to sign in
                            </Link>
                        </p>
                    </form>
                </template>
            </Card>
        </div>
    </GuestLayout>
</template>
