<script setup lang="ts">
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { Button, Card, Message } from 'primevue';

const props = defineProps<{
    recoveryCodes?: Array<string | { code?: string }>;
}>();

const codes = (props.recoveryCodes ?? []).map((c) =>
    typeof c === 'string' ? c : (c?.code ?? String(c)),
);
</script>

<template>
    <Head title="Recovery codes" />
    <GuestLayout>
        <Card>
            <template #content>
                <h2 class="mb-2 text-2xl font-bold text-color">Recovery codes</h2>
                <Message severity="warn" class="mb-4" :closable="false">
                    Store these codes in a safe place. Each code can be used once if you lose access to your authenticator.
                </Message>

                <ul class="mb-6 grid grid-cols-1 gap-2 font-mono text-sm sm:grid-cols-2">
                    <li v-for="(code, i) in codes" :key="i" class="rounded border px-3 py-2">
                        {{ code }}
                    </li>
                </ul>

                <Link :href="route('profile.edit')">
                    <Button label="Continue to profile" fluid />
                </Link>
            </template>
        </Card>
    </GuestLayout>
</template>
