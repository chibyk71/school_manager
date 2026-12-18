<script setup lang="ts">
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { Button, Card, InputText, Message } from 'primevue';

const props = defineProps<{
    qrCode?: string;
    uri?: string;
    secret?: string;
}>();

const form = useForm({
    code: '',
});

const submit = () => {
    form.post(route('2fa.confirm'), {
        onFinish: () => form.reset('code'),
    });
};
</script>

<template>
    <Head title="Enable two-factor authentication" />
    <GuestLayout>
        <form @submit.prevent="submit">
            <Card>
                <template #content>
                    <h2 class="mb-2 text-2xl font-bold text-color">Enable two-factor authentication</h2>
                    <p class="mb-4 text-sm text-color-secondary">
                        Scan the QR code with your authenticator app, then enter a code to confirm.
                    </p>

                    <div v-if="props.qrCode" class="mb-4 flex justify-center" v-html="props.qrCode" />

                    <div v-if="props.secret" class="mb-4 rounded border p-3 text-sm">
                        <p class="mb-1 font-medium">Manual entry secret</p>
                        <code class="break-all select-all">{{ props.secret }}</code>
                    </div>

                    <Message v-if="form.errors.code" severity="error" class="mb-3" :closable="false">
                        {{ form.errors.code }}
                    </Message>

                    <div class="mb-4">
                        <label class="mb-1 block text-sm font-medium" for="code">Confirmation code</label>
                        <InputText
                            id="code"
                            v-model="form.code"
                            autocomplete="one-time-code"
                            inputmode="numeric"
                            fluid
                            autofocus
                        />
                    </div>

                    <Button type="submit" label="Confirm and enable" :loading="form.processing" fluid />
                </template>
            </Card>
        </form>
    </GuestLayout>
</template>
