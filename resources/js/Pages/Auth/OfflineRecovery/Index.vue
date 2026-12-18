<script setup lang="ts">
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { Button, Card, DataTable, Column, InputText, Textarea, Message, Tag } from 'primevue';
import { ref } from 'vue';

type RecoveryRow = {
    id: string;
    status: string;
    initiated_at?: string;
    approval_count?: number;
    user?: { username?: string };
};

const props = defineProps<{
    requests?: RecoveryRow[];
    schoolId?: string;
}>();

const selectedId = ref<string | null>(null);
const approveForm = useForm({
    identity_verification_method: '',
    identity_verification_notes: '',
});
const rejectForm = useForm({
    reason: '',
});

const approve = (id: string) => {
    selectedId.value = id;
    approveForm.post(route('password.offline.approve', id), {
        preserveScroll: true,
        onSuccess: () => {
            approveForm.reset();
            selectedId.value = null;
        },
    });
};

const reject = (id: string) => {
    selectedId.value = id;
    rejectForm.post(route('password.offline.reject', id), {
        preserveScroll: true,
        onSuccess: () => {
            rejectForm.reset();
            selectedId.value = null;
        },
    });
};
</script>

<template>
    <Head title="Offline password recovery" />
    <AuthenticatedLayout
        title="Offline password recovery"
        :crumb="[]"
    >
        <template #header>
            <h1 class="text-xl font-semibold">Offline password recovery</h1>
        </template>

        <div class="p-4">
            <Card>
                <template #content>
                    <p class="mb-4 text-sm text-color-secondary">
                        Review pending identity-verified recovery requests for this school. Approval never reveals a
                        redemption credential — only the account holder can redeem from their initiating browser.
                    </p>

                    <DataTable :value="props.requests ?? []" size="small" stripedRows>
                        <Column field="user.username" header="Account" />
                        <Column field="status" header="Status">
                            <template #body="{ data }">
                                <Tag :value="data.status" />
                            </template>
                        </Column>
                        <Column field="approval_count" header="Approvals" />
                        <Column field="initiated_at" header="Initiated" />
                        <Column header="Actions">
                            <template #body="{ data }">
                                <div v-if="data.status === 'pending'" class="flex flex-col gap-2">
                                    <InputText
                                        v-model="approveForm.identity_verification_method"
                                        placeholder="Verification method"
                                        class="w-full"
                                    />
                                    <Textarea
                                        v-model="approveForm.identity_verification_notes"
                                        placeholder="Notes (optional)"
                                        rows="2"
                                        class="w-full"
                                    />
                                    <Message v-if="approveForm.errors.identity_verification_method" severity="error">
                                        {{ approveForm.errors.identity_verification_method }}
                                    </Message>
                                    <div class="flex gap-2">
                                        <Button
                                            label="Approve"
                                            size="small"
                                            :loading="approveForm.processing && selectedId === data.id"
                                            @click="approve(data.id)"
                                        />
                                        <Button
                                            label="Reject"
                                            size="small"
                                            severity="danger"
                                            outlined
                                            :loading="rejectForm.processing && selectedId === data.id"
                                            @click="reject(data.id)"
                                        />
                                    </div>
                                </div>
                                <span v-else class="text-sm text-color-secondary">—</span>
                            </template>
                        </Column>
                    </DataTable>
                </template>
            </Card>
        </div>
    </AuthenticatedLayout>
</template>
