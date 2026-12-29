<script setup lang="ts">
import {
    Button,
    Input,
    Label,
    Modal,
    ModalFooter,
    SearchableSelect,
    Textarea,
} from '@/components/ui';
import {
    paymentName,
    useDate,
    useLastValue,
    usePaymentActions,
} from '@/composables';
import { markPaid, update } from '@/routes/payments';
import type { Account } from '@/types';
import { useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, useId, watch } from 'vue';

/**
 * The two dialogs behind every payment card: pay (prefilled, one tap to
 * confirm, but amount/date/account can be changed) and edit one occurrence.
 * Render it once per page.
 */
const props = defineProps<{ accounts: Account[] }>();

const { paying, editing } = usePaymentActions();

// A closing dialog keeps its content until it has faded out.
const lastPaying = useLastValue(paying);
const lastEditing = useLastValue(editing);
const { toInputFormat } = useDate();
const payFormId = useId();
const editFormId = useId();

const accountOptions = computed(() =>
    props.accounts.map((a) => ({
        value: a.id.toString(),
        label: `${a.name} (${a.currency})`,
    })),
);

const errorOf = (errors: object): string | undefined =>
    (errors as Record<string, string>).payment;

const payForm = useForm({ amount: '', date: '', account_id: '' });
const editForm = useForm({
    amount: '',
    due_date: '',
    account_id: '',
    description: '',
});

watch(paying, (payment) => {
    if (!payment) return;
    payForm.reset();
    payForm.clearErrors();
    payForm.amount = payment.amount;
    payForm.date = toInputFormat(new Date());
    payForm.account_id = payment.account_id.toString();
});

watch(editing, (payment) => {
    if (!payment) return;
    editForm.clearErrors();
    editForm.amount = payment.amount;
    editForm.due_date = toInputFormat(payment.due_date);
    editForm.account_id = payment.account_id.toString();
    editForm.description = payment.description ?? '';
});

const currencyOf = (accountId: string): string | undefined =>
    props.accounts.find((a) => a.id.toString() === accountId)?.currency;

const pay = () => {
    if (!paying.value) return;

    payForm.patch(markPaid.url(paying.value), {
        preserveScroll: true,
        onSuccess: () => (paying.value = null),
    });
};

const save = () => {
    if (!editing.value) return;

    editForm.patch(update.url(editing.value), {
        preserveScroll: true,
        onSuccess: () => (editing.value = null),
    });
};

// The state is shared, so a page change must not leave a dialog open on the next page.
onBeforeUnmount(() => {
    paying.value = editing.value = null;
});
</script>

<template>
    <div class="hidden">
        <Modal
            :open="!!paying"
            title="Mark as paid"
            :description="lastPaying ? paymentName(lastPaying) : undefined"
            size="sm"
            @close="paying = null"
        >
            <form
                v-if="lastPaying"
                :id="payFormId"
                class="space-y-4"
                @submit.prevent="pay"
            >
                <div class="space-y-2">
                    <Label for="pay_amount" required>Amount paid</Label>
                    <div class="relative">
                        <Input
                            id="pay_amount"
                            v-model="payForm.amount"
                            type="number"
                            step="0.01"
                            min="0.01"
                            class="pr-16"
                            required
                            :error="payForm.errors.amount"
                        />
                        <span
                            class="absolute top-5.5 right-4 -translate-y-1/2 text-sm text-muted-foreground"
                        >
                            {{
                                currencyOf(payForm.account_id) ??
                                lastPaying.currency
                            }}
                        </span>
                    </div>
                </div>
                <div class="space-y-2">
                    <Label for="pay_date" required>Date</Label>
                    <Input
                        id="pay_date"
                        v-model="payForm.date"
                        type="date"
                        required
                        :error="payForm.errors.date"
                    />
                </div>
                <div class="space-y-2">
                    <Label for="pay_account" required>Account</Label>
                    <SearchableSelect
                        id="pay_account"
                        v-model="payForm.account_id"
                        placeholder="Select account"
                        search-placeholder="Search account..."
                        :options="accountOptions"
                        required
                        :error="payForm.errors.account_id"
                    />
                </div>
                <p
                    v-if="errorOf(payForm.errors)"
                    class="text-sm text-destructive"
                >
                    {{ errorOf(payForm.errors) }}
                </p>

                <ModalFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="paying = null"
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        variant="success"
                        :form="payFormId"
                        :disabled="payForm.processing"
                    >
                        Confirm payment
                    </Button>
                </ModalFooter>
            </form>
        </Modal>

        <Modal
            :open="!!editing"
            title="Edit payment"
            description="Only this payment changes. The planned payment keeps its schedule."
            size="sm"
            @close="editing = null"
        >
            <form
                v-if="lastEditing"
                :id="editFormId"
                class="space-y-4"
                @submit.prevent="save"
            >
                <div class="space-y-2">
                    <Label for="edit_amount" required>Amount</Label>
                    <div class="relative">
                        <Input
                            id="edit_amount"
                            v-model="editForm.amount"
                            type="number"
                            step="0.01"
                            min="0.01"
                            class="pr-16"
                            required
                            :error="editForm.errors.amount"
                        />
                        <span
                            class="absolute top-5.5 right-4 -translate-y-1/2 text-sm text-muted-foreground"
                        >
                            {{
                                currencyOf(editForm.account_id) ??
                                lastEditing.currency
                            }}
                        </span>
                    </div>
                </div>
                <div class="space-y-2">
                    <Label for="edit_due_date" required>Due date</Label>
                    <Input
                        id="edit_due_date"
                        v-model="editForm.due_date"
                        type="date"
                        required
                        :error="editForm.errors.due_date"
                    />
                </div>
                <div class="space-y-2">
                    <Label for="edit_account" required>Account</Label>
                    <SearchableSelect
                        id="edit_account"
                        v-model="editForm.account_id"
                        placeholder="Select account"
                        search-placeholder="Search account..."
                        :options="accountOptions"
                        required
                        :error="editForm.errors.account_id"
                    />
                </div>
                <div class="space-y-2">
                    <Label for="edit_description">Description</Label>
                    <Textarea
                        id="edit_description"
                        v-model="editForm.description"
                        rows="2"
                        :error="editForm.errors.description"
                    />
                </div>
                <p
                    v-if="errorOf(editForm.errors)"
                    class="text-sm text-destructive"
                >
                    {{ errorOf(editForm.errors) }}
                </p>

                <ModalFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="editing = null"
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        :form="editFormId"
                        :disabled="editForm.processing"
                    >
                        Save changes
                    </Button>
                </ModalFooter>
            </form>
        </Modal>
    </div>
</template>
