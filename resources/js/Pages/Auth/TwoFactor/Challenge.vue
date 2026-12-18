<script setup lang="ts">
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { Button, Card, Checkbox, InputText, Message } from 'primevue';

const form = useForm({
    code: '',
    remember: false,
});

const submit = () => {
    form.post(route('2fa.verify'), {
        onFinish: () => form.reset('code'),
    });
};
</script>

<template>
    <Head title="Two-factor authentication" />
    <GuestLayout>
        <form @submit.prevent="submit">
            <Card>
                <template #content>
                    <h2 class="mb-2 text-2xl font-bold text-color">Two-factor authentication</h2>
                    <p class="mb-4 text-sm text-color-secondary">
                        Enter the code from your authenticator app or a recovery code.
                    </p>

                    <Message v-if="form.errors.code" severity="error" class="mb-3" :closable="false">
                        {{ form.errors.code }}
                    </Message>

                    <div class="mb-3">
                        <label class="mb-1 block text-sm font-medium" for="code">Verification code</label>
                        <InputText
                            id="code"
                            v-model="form.code"
                            autocomplete="one-time-code"
                            inputmode="numeric"
                            class="w-full"
                            fluid
                            autofocus
                        />
                    </div>

                    <div class="mb-4 flex items-center gap-2">
                        <Checkbox v-model="form.remember" inputId="remember" binary />
                        <label for="remember" class="text-sm">Remember this device</label>
                    </div>

                    <Button type="submit" label="Verify" :loading="form.processing" fluid />
                </template>
            </Card>
        </form>
    </GuestLayout>
</template>
