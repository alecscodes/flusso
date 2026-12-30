<script setup lang="ts">
import {
    AmountDisplay,
    CategoryBadge,
    DismissedSuggestions,
    RecurringSuggestions,
} from '@/components/data-display';
import { RecurringPaymentForm } from '@/components/forms';
import {
    Badge,
    Button,
    Card,
    CardContent,
    EmptyState,
    Modal,
} from '@/components/ui';
import { useCurrency, useDate, useLastValue } from '@/composables';
import { deletePlannedPayment } from '@/lib/plannedPayments';
import { intervalLabel } from '@/lib/utils';
import {
    show as showRecurringPayment,
    store as recurringPaymentStore,
    update as recurringPaymentUpdate,
} from '@/routes/planned-payments';
import type {
    Account,
    Category,
    DismissedSuggestion,
    RecurringPayment,
    RecurringSuggestion,
} from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { Calendar, ChevronDown, Plus, RefreshCw } from '@lucide/vue';
import { computed, ref } from 'vue';

interface Props {
    recurringPayments: RecurringPayment[];
    accounts: Account[];
    categories: Category[];
    /** Deferred: undefined until it has loaded. */
    suggestions?: RecurringSuggestion[];
    dismissedSuggestions: DismissedSuggestion[];
}

const props = defineProps<Props>();

const { formatCurrency } = useCurrency();
const { formatDate, toInputFormat } = useDate();

const showCreateModal = ref(false);
const editingRule = ref<RecurringPayment | null>(null);
// A closing dialog keeps its content until it has faded out.
const lastEditingRule = useLastValue(editingRule);
const showFinished = ref(false);
const creatingFrom = ref<RecurringSuggestion | null>(null);
const lastCreatingFrom = useLastValue(creatingFrom);

// A suggestion's next charge may already be due: the plan then starts today.
const suggestionPrefill = computed(() => {
    const suggestion = lastCreatingFrom.value;

    if (!suggestion) return null;

    const today = toInputFormat(new Date());

    return {
        name: suggestion.label,
        account_id: suggestion.account_id,
        category_id: suggestion.category_id ?? undefined,
        amount: suggestion.amount,
        interval_type: suggestion.interval_type,
        interval_value: suggestion.interval_value,
        start_date:
            suggestion.next_expected > today ? suggestion.next_expected : today,
    };
});

const current = computed(() =>
    props.recurringPayments.filter((rule) => rule.status !== 'finished'),
);
const finished = computed(() =>
    props.recurringPayments.filter((rule) => rule.status === 'finished'),
);

const scheduleLabel = (rule: RecurringPayment): string => {
    return rule.installments === 1
        ? 'Once'
        : intervalLabel(rule.interval_value, rule.interval_type);
};

const progress = (rule: RecurringPayment): string | null => {
    if (!rule.installments || rule.installments === 1) return null;

    return `${rule.paid_payments_count} of ${rule.installments} paid`;
};
</script>

<template>
    <Head title="Planned payments" />

    <div class="space-y-6">
        <div
            class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between"
        >
            <div>
                <h1
                    class="text-3xl font-semibold tracking-tight text-foreground"
                >
                    Planned payments
                </h1>
                <p class="mt-1 text-muted-foreground">
                    Your bills, subscriptions and one-off payments
                </p>
            </div>
            <Button @click="showCreateModal = true">
                <Plus class="h-4 w-4" />
                Add planned payment
            </Button>
        </div>

        <RecurringSuggestions
            :suggestions="suggestions"
            @create="creatingFrom = $event"
        />

        <DismissedSuggestions :dismissed="dismissedSuggestions" />

        <div
            v-if="current.length > 0"
            class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3"
        >
            <Card
                v-for="rule in current"
                :key="rule.id"
                :class="rule.status === 'paused' ? 'bg-muted/50' : ''"
                hover
            >
                <CardContent class="pt-6">
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex min-w-0 items-center gap-3">
                            <div
                                :class="[
                                    'flex h-12 w-12 shrink-0 items-center justify-center rounded-xl',
                                    rule.status === 'active'
                                        ? 'bg-primary/10 text-primary'
                                        : 'bg-muted text-muted-foreground',
                                ]"
                            >
                                <RefreshCw class="h-6 w-6" />
                            </div>
                            <div class="min-w-0">
                                <Link
                                    :href="showRecurringPayment.url(rule)"
                                    class="block truncate font-semibold text-foreground hover:text-primary"
                                >
                                    {{ rule.name }}
                                </Link>
                                <p class="text-sm text-muted-foreground">
                                    {{ scheduleLabel(rule) }}
                                </p>
                            </div>
                        </div>
                        <Badge
                            :variant="
                                rule.status === 'active'
                                    ? 'success'
                                    : 'secondary'
                            "
                            class="shrink-0"
                        >
                            {{ rule.status === 'active' ? 'Active' : 'Paused' }}
                        </Badge>
                    </div>

                    <div class="mt-4">
                        <AmountDisplay
                            :amount="rule.amount"
                            :currency="rule.currency"
                            :type="
                                rule.category?.type === 'income'
                                    ? 'income'
                                    : 'expense'
                            "
                            size="lg"
                            :show-sign="false"
                        />
                    </div>

                    <div class="mt-4 space-y-2">
                        <CategoryBadge
                            v-if="rule.category"
                            :category="rule.category"
                            size="sm"
                        />
                        <div
                            v-if="rule.next_due_date"
                            class="flex items-center gap-2 text-sm text-muted-foreground"
                        >
                            <Calendar class="h-4 w-4" />
                            Next {{ formatDate(rule.next_due_date) }}
                        </div>
                        <div
                            v-if="rule.account"
                            class="text-sm text-muted-foreground"
                        >
                            {{
                                rule.category?.type === 'income'
                                    ? 'To'
                                    : 'From'
                            }}:
                            {{ rule.account.name }}
                        </div>
                        <div
                            v-if="rule.price_change"
                            class="text-sm text-amber-700 dark:text-amber-400"
                        >
                            Price changed: was
                            {{
                                formatCurrency(
                                    rule.price_change.rule_amount,
                                    rule.currency,
                                )
                            }}, last paid
                            {{
                                formatCurrency(
                                    rule.price_change.last_paid_amount,
                                    rule.currency,
                                )
                            }}
                        </div>
                        <div
                            v-if="progress(rule)"
                            class="text-sm text-muted-foreground"
                        >
                            {{ progress(rule) }}
                        </div>
                    </div>

                    <div
                        class="mt-4 flex flex-wrap gap-2 border-t border-border pt-4"
                    >
                        <Button
                            :as="Link"
                            :href="showRecurringPayment.url(rule)"
                            variant="outline"
                            size="sm"
                            class="min-w-24 flex-1"
                        >
                            Details
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            @click="editingRule = rule"
                        >
                            Edit
                        </Button>
                        <Button
                            variant="ghost"
                            size="sm"
                            class="text-destructive hover:bg-destructive/10 hover:text-destructive"
                            @click="deletePlannedPayment(rule)"
                        >
                            Delete
                        </Button>
                    </div>
                </CardContent>
            </Card>
        </div>

        <EmptyState
            v-else
            title="No planned payments"
            description="Add the bills and subscriptions you pay, so you always know what is coming"
            :icon="RefreshCw"
        >
            <template #action>
                <Button @click="showCreateModal = true">
                    <Plus class="h-4 w-4" />
                    Add planned payment
                </Button>
            </template>
        </EmptyState>

        <div v-if="finished.length > 0" class="space-y-3">
            <button
                type="button"
                class="flex items-center gap-2 text-sm font-medium text-muted-foreground hover:text-foreground"
                :aria-expanded="showFinished"
                @click="showFinished = !showFinished"
            >
                <ChevronDown
                    :class="[
                        'h-4 w-4 transition-transform',
                        showFinished && 'rotate-180',
                    ]"
                />
                Finished ({{ finished.length }})
            </button>

            <div
                v-if="showFinished"
                class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3"
            >
                <Card
                    v-for="rule in finished"
                    :key="rule.id"
                    class="bg-muted/50"
                >
                    <CardContent
                        class="flex items-center justify-between gap-3 py-4"
                    >
                        <div class="min-w-0">
                            <Link
                                :href="showRecurringPayment.url(rule)"
                                class="block truncate font-medium text-foreground hover:text-primary"
                            >
                                {{ rule.name }}
                            </Link>
                            <p class="text-sm text-muted-foreground">
                                {{ scheduleLabel(rule) }} ·
                                {{ rule.payments_count }} paid or skipped
                            </p>
                        </div>
                        <Button
                            variant="ghost"
                            size="sm"
                            class="text-destructive hover:bg-destructive/10 hover:text-destructive"
                            @click="deletePlannedPayment(rule)"
                        >
                            Delete
                        </Button>
                    </CardContent>
                </Card>
            </div>
        </div>

        <Modal
            :open="showCreateModal"
            title="Add planned payment"
            description="A bill, a subscription or a one-off you want to remember"
            size="lg"
            @close="showCreateModal = false"
        >
            <RecurringPaymentForm
                :accounts="accounts"
                :categories="categories"
                :action="recurringPaymentStore.url()"
                @success="showCreateModal = false"
                @cancel="showCreateModal = false"
            />
        </Modal>

        <Modal
            :open="!!creatingFrom"
            title="Add planned payment"
            description="Review what we found before you plan it"
            size="lg"
            @close="creatingFrom = null"
        >
            <RecurringPaymentForm
                v-if="lastCreatingFrom"
                :key="lastCreatingFrom.key"
                :prefill="suggestionPrefill"
                :accounts="accounts"
                :categories="categories"
                :action="recurringPaymentStore.url()"
                @success="creatingFrom = null"
                @cancel="creatingFrom = null"
            />
        </Modal>

        <Modal
            :open="!!editingRule"
            title="Edit planned payment"
            size="lg"
            @close="editingRule = null"
        >
            <RecurringPaymentForm
                v-if="lastEditingRule"
                :key="lastEditingRule.id"
                :recurring-payment="lastEditingRule"
                :accounts="accounts"
                :categories="categories"
                :action="recurringPaymentUpdate.url(lastEditingRule)"
                @success="editingRule = null"
                @cancel="editingRule = null"
            />
        </Modal>
    </div>
</template>
