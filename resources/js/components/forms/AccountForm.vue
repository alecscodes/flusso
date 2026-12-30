<script setup lang="ts">
import {
    Button,
    Input,
    Label,
    ModalFooter,
    SearchableSelect,
    Switch,
} from '@/components/ui';
import { useCurrency } from '@/composables';
import type { Account } from '@/types';
import { Form } from '@inertiajs/vue3';
import { computed, ref, useId } from 'vue';

interface Props {
    account?: Account | null;
    action: string;
    method?: 'post' | 'put' | 'patch';
}

const props = withDefaults(defineProps<Props>(), {
    method: 'post',
});

const emit = defineEmits<{
    success: [];
    cancel: [];
}>();

const { supportedCurrencies } = useCurrency();
const formId = useId();

const isEditing = computed(() => !!props.account);

const formData = ref({
    name: props.account?.name || '',
    currency: props.account?.currency || 'EUR',
    balance: props.account?.balance || '0',
    is_savings: props.account?.is_savings || false,
    alert_threshold: props.account?.alert_threshold ?? '',
});

const popularCurrencies = [
    'EUR',
    'USD',
    'GBP',
    'CHF',
    'PLN',
    'CZK',
    'SEK',
    'NOK',
];

const currencyOptions = computed(() => {
    const popular = popularCurrencies.map((c) => ({ value: c, label: c }));
    const rest = supportedCurrencies
        .filter((c) => !popularCurrencies.includes(c))
        .map((c) => ({ value: c, label: c }));
    return [...popular, ...rest];
});
</script>

<template>
    <Form
        v-slot="{ errors, processing }"
        :id="formId"
        :action="action"
        :method="method"
        class="space-y-6"
        @success="emit('success')"
    >
        <div class="space-y-4">
            <div class="space-y-2">
                <Label for="name" required>Account name</Label>
                <Input
                    id="name"
                    v-model="formData.name"
                    name="name"
                    placeholder="e.g. Main checking, Savings"
                    :error="errors.name"
                    required
                />
            </div>

            <div class="space-y-2">
                <Label for="currency" required>Currency</Label>
                <SearchableSelect
                    id="currency"
                    v-model="formData.currency"
                    name="currency"
                    required
                    placeholder="Select currency"
                    search-placeholder="Search currency..."
                    :options="currencyOptions"
                    :error="errors.currency"
                />
            </div>

            <div class="space-y-2">
                <Label for="balance">Current balance</Label>
                <Input
                    id="balance"
                    v-model="formData.balance"
                    name="balance"
                    type="number"
                    step="0.01"
                    placeholder="0.00"
                    :disabled="isEditing"
                    :error="errors.balance"
                />
                <p v-if="isEditing" class="text-xs text-muted-foreground">
                    Balance is updated by transactions only.
                </p>
            </div>

            <div class="space-y-2">
                <div class="flex items-center justify-between gap-3">
                    <Label for="is_savings">Savings account</Label>
                    <Switch id="is_savings" v-model="formData.is_savings" />
                </div>
                <input
                    type="hidden"
                    name="is_savings"
                    :value="formData.is_savings ? '1' : '0'"
                />
                <p class="text-xs text-muted-foreground">
                    Not counted in the available balance.
                </p>
            </div>

            <div class="space-y-2">
                <Label for="alert_threshold">Alert threshold</Label>
                <Input
                    id="alert_threshold"
                    v-model="formData.alert_threshold"
                    name="alert_threshold"
                    type="number"
                    step="0.01"
                    placeholder="e.g. 100"
                    :error="errors.alert_threshold"
                />
                <p class="text-xs text-muted-foreground">
                    Get a heads up when the balance is at or below this amount,
                    in the account's currency. Leave empty for no alert.
                </p>
            </div>
        </div>

        <ModalFooter>
            <Button type="button" variant="outline" @click="emit('cancel')">
                Cancel
            </Button>
            <Button type="submit" :form="formId" :disabled="processing">
                {{ isEditing ? 'Save changes' : 'Add account' }}
            </Button>
        </ModalFooter>
    </Form>
</template>
