<script setup lang="ts">
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import { Button, Card, InputText, Message, Password } from 'primevue';
import { computed } from 'vue';

const props = defineProps<{
    username?: string;
    mfaRequired?: boolean;
    emailOtpRequired?: boolean;
    hasMfaProof?: boolean;
    hasEmailOtpProof?: boolean;
    status?: string;
}>();

const canSubmitPassword = computed(() => {
    if (props.mfaRequired) {
        return !!props.hasMfaProof;
    }
    if (props.emailOtpRequired) {
        return !!props.hasEmailOtpProof;
    }
    return true;
});

const passwordForm = useForm({
    password: '',
    password_confirmation: '',
});

const otpForm = useForm({
    otp: '',
});

const submitPassword = () => {
    if (!canSubmitPassword.value) {
        return;
    }
    passwordForm.put(route('password.force.update'));
};

const sendOtp = () => {
    router.post(route('password.force.otp.send'), {}, { preserveScroll: true });
};

const verifyOtp = () => {
    otpForm.post(route('password.force.otp.verify'), {
        preserveScroll: true,
        onSuccess: () => otpForm.reset('otp'),
    });
};
</script>

<template>
    <Head title="Change password" />
    <GuestLayout>
        <Card>
            <template #content>
                <h2 class="mb-2 text-2xl font-bold text-color">Change your password</h2>
                <p class="mb-4 text-sm text-color-secondary">
                    You must set a new password before continuing
                    <span v-if="props.username">as <strong>{{ props.username }}</strong></span>.
                </p>

                <Message v-if="props.status" severity="success" class="mb-4" :closable="false">
                    {{ props.status }}
                </Message>

                <div v-if="props.mfaRequired && !props.hasMfaProof" class="mb-4 space-y-3">
                    <Message severity="warn" :closable="false">
                        Two-factor authentication is required before you can change your password.
                    </Message>
                    <Link :href="route('2fa.challenge')">
                        <Button label="Continue to MFA challenge" fluid />
                    </Link>
                </div>

                <div v-else-if="props.emailOtpRequired && !props.hasEmailOtpProof" class="mb-4 space-y-3">
                    <Message severity="info" :closable="false">
                        Verify your email with a one-time code before setting a new password.
                    </Message>
                    <Button
                        type="button"
                        label="Send verification code"
                        severity="secondary"
                        outlined
                        class="mb-2"
                        @click="sendOtp"
                    />
                    <Message v-if="otpForm.errors.otp" severity="error" :closable="false">
                        {{ otpForm.errors.otp }}
                    </Message>
                    <div class="flex gap-2">
                        <InputText
                            v-model="otpForm.otp"
                            placeholder="6-digit code"
                            autocomplete="one-time-code"
                            inputmode="numeric"
                            class="flex-1"
                        />
                        <Button
                            type="button"
                            label="Verify"
                            :loading="otpForm.processing"
                            @click="verifyOtp"
                        />
                    </div>
                </div>

                <form v-if="canSubmitPassword" @submit.prevent="submitPassword" class="space-y-3">
                    <Message v-if="passwordForm.errors.password" severity="error" :closable="false">
                        {{ passwordForm.errors.password }}
                    </Message>
                    <Password
                        v-model="passwordForm.password"
                        placeholder="New password"
                        :feedback="true"
                        toggleMask
                        fluid
                    />
                    <Password
                        v-model="passwordForm.password_confirmation"
                        placeholder="Confirm password"
                        :feedback="false"
                        toggleMask
                        fluid
                    />
                    <Button type="submit" label="Update password" :loading="passwordForm.processing" fluid />
                </form>
            </template>
        </Card>
    </GuestLayout>
</template>
