<script setup lang="ts">
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { Button, Card, Message, Password } from 'primevue';

const form = useForm({
    password: '',
    password_confirmation: '',
});

const submit = () => {
    form.post(route('password.offline.redeem'));
};
</script>

<template>
    <Head title="Complete offline recovery" />
    <GuestLayout>
        <form @submit.prevent="submit">
            <Card>
                <template #content>
                    <h2 class="mb-2 text-2xl font-bold text-color">Set a new password</h2>
                    <p class="mb-4 text-sm text-color-secondary">
                        Complete recovery from the same browser that started the request. Redemption is bound to that
                        session only.
                    </p>

                    <Message v-if="form.errors.password" severity="error" class="mb-3" :closable="false">
                        {{ form.errors.password }}
                    </Message>

                    <div class="mb-3">
                        <Password
                            v-model="form.password"
                            placeholder="New password"
                            :feedback="true"
                            toggleMask
                            fluid
                        />
                    </div>
                    <div class="mb-4">
                        <Password
                            v-model="form.password_confirmation"
                            placeholder="Confirm password"
                            :feedback="false"
                            toggleMask
                            fluid
                        />
                    </div>

                    <Button type="submit" label="Update password" :loading="form.processing" fluid />
                </template>
            </Card>
        </form>
    </GuestLayout>
</template>
