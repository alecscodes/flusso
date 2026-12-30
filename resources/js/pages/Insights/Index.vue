<script setup lang="ts">
import { AmountDisplay, StatCard } from '@/components/data-display';
import {
    Button,
    Card,
    CardContent,
    CardHeader,
    CardTitle,
    EmptyState,
} from '@/components/ui';
import { useCurrency, useDate } from '@/composables';
import { index as insightsIndex } from '@/routes/insights';
import { index as paymentsIndex } from '@/routes/payments';
import type { Insights, InsightsNarrative } from '@/types';
import { Deferred, Head, Link } from '@inertiajs/vue3';
import {
    AlertCircle,
    ArrowDownLeft,
    ArrowUpRight,
    ChevronLeft,
    ChevronRight,
    Sparkles,
    TrendingUp,
} from '@lucide/vue';
import { computed } from 'vue';

interface Props {
    insights: Insights;
    narrative?: InsightsNarrative;
}

const props = defineProps<Props>();

const { formatCurrency } = useCurrency();
const { formatDate } = useDate();

const periodUrl = (date: string): string => {
    return insightsIndex({ query: { date } }).url;
};

const percent = (value: number | null): string => {
    if (value === null) {
        return 'new';
    }

    return `${value > 0 ? '+' : ''}${value}%`;
};

const changeClass = (amount: number): string => {
    if (amount === 0) {
        return 'text-muted-foreground';
    }

    return amount > 0
        ? 'text-rose-700 dark:text-rose-400'
        : 'text-emerald-700 dark:text-emerald-400';
};

// A running period is compared with the same days of the one before it.
const previousLabel = computed(() =>
    props.insights.period.is_current ? 'same days last period' : 'last period',
);

// The most urgent few; the Payments page has them all.
const payments = computed(() =>
    [
        ...props.insights.payments.overdue.map((payment) => ({
            ...payment,
            isOverdue: true,
        })),
        ...props.insights.payments.upcoming.map((payment) => ({
            ...payment,
            isOverdue: false,
        })),
    ].slice(0, 5),
);

const money = (amount: number, currency = props.insights.currency) =>
    formatCurrency(amount, currency);
</script>

<template>
    <Head title="Insights" />

    <div class="space-y-6">
        <div
            class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between"
        >
            <div>
                <h1
                    class="text-3xl font-semibold tracking-tight text-foreground"
                >
                    Insights
                </h1>
                <p class="mt-1 text-muted-foreground">
                    {{ formatDate(insights.period.start) }} to
                    {{ formatDate(insights.period.end) }}
                    <span v-if="insights.is_estimate">
                        · totals are an estimate at today's rates
                    </span>
                </p>
            </div>
            <div class="flex items-center gap-2">
                <Button
                    :as="Link"
                    :href="periodUrl(insights.navigation.previous)"
                    variant="outline"
                    size="sm"
                >
                    <ChevronLeft class="h-4 w-4" />
                    Previous
                </Button>
                <Button
                    v-if="insights.navigation.next"
                    :as="Link"
                    :href="periodUrl(insights.navigation.next)"
                    variant="outline"
                    size="sm"
                >
                    Next
                    <ChevronRight class="h-4 w-4" />
                </Button>
            </div>
        </div>

        <Card>
            <CardHeader>
                <CardTitle class="flex items-center gap-2">
                    <Sparkles class="h-5 w-5 text-primary" />
                    In short
                </CardTitle>
            </CardHeader>
            <CardContent>
                <Deferred data="narrative">
                    <template #fallback>
                        <div class="animate-pulse space-y-2" aria-busy="true">
                            <div class="h-4 w-full rounded bg-muted" />
                            <div class="h-4 w-5/6 rounded bg-muted" />
                            <div class="h-4 w-2/3 rounded bg-muted" />
                        </div>
                    </template>
                    <p class="text-sm text-foreground">
                        {{ narrative?.text ?? insights.sentence }}
                    </p>
                    <p
                        v-if="narrative?.source === 'ai'"
                        class="mt-2 text-xs text-muted-foreground"
                    >
                        Written by AI from the figures below.
                    </p>
                </Deferred>
            </CardContent>
        </Card>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <StatCard
                title="Income"
                :value="money(insights.summary.income)"
                :icon="ArrowDownLeft"
            />
            <StatCard
                title="Expenses"
                :value="money(insights.summary.expenses)"
                :subtitle="`${money(insights.previous_summary.expenses)} ${previousLabel}`"
                :icon="ArrowUpRight"
            />
            <StatCard
                title="Net"
                :value="money(insights.summary.net)"
                :icon="TrendingUp"
            />
        </div>

        <Card v-if="insights.liquidity" class="border-amber-200">
            <CardContent class="flex items-start gap-2 pt-6">
                <AlertCircle class="mt-0.5 h-5 w-5 text-amber-500" />
                <p class="text-sm font-medium text-foreground">
                    {{ insights.liquidity }}
                </p>
            </CardContent>
        </Card>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <Card>
                <CardHeader>
                    <CardTitle>Top categories</CardTitle>
                </CardHeader>
                <CardContent>
                    <ul
                        v-if="insights.top_categories.length > 0"
                        class="divide-y divide-border"
                    >
                        <li
                            v-for="category in insights.top_categories"
                            :key="category.category_id"
                            class="flex items-center justify-between gap-3 py-2"
                        >
                            <div class="flex min-w-0 items-center gap-2">
                                <div
                                    class="h-3 w-3 shrink-0 rounded-full"
                                    :style="{
                                        backgroundColor:
                                            category.color || '#7c3aed',
                                    }"
                                />
                                <span class="truncate text-sm font-medium">
                                    {{ category.name }}
                                </span>
                            </div>
                            <div class="text-right text-sm">
                                <AmountDisplay
                                    :amount="category.total"
                                    :currency="insights.currency"
                                    type="expense"
                                    size="sm"
                                    :show-sign="false"
                                />
                                <p
                                    class="text-xs"
                                    :class="changeClass(category.change_amount)"
                                >
                                    {{ percent(category.change_percent) }}
                                    ({{ money(category.change_amount) }}) vs
                                    {{ previousLabel }}
                                </p>
                            </div>
                        </li>
                    </ul>
                    <EmptyState
                        v-else
                        title="No spending"
                        description="No categorised expenses in this period"
                        class="py-8"
                    />
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Higher than usual</CardTitle>
                </CardHeader>
                <CardContent>
                    <ul
                        v-if="insights.unusual_categories.length > 0"
                        class="divide-y divide-border"
                    >
                        <li
                            v-for="category in insights.unusual_categories"
                            :key="category.category_id"
                            class="flex items-center justify-between gap-3 py-2 text-sm"
                        >
                            <span class="truncate font-medium">
                                {{ category.name }}
                            </span>
                            <span class="text-right text-muted-foreground">
                                {{ money(category.total) }} · usually
                                {{ money(category.average) }} ({{
                                    category.ratio
                                }}x)
                            </span>
                        </li>
                    </ul>
                    <EmptyState
                        v-else
                        title="Nothing unusual"
                        description="No category is far above its recent average"
                        class="py-8"
                    />
                </CardContent>
            </Card>
        </div>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <Card>
                <CardHeader>
                    <CardTitle>Biggest expenses</CardTitle>
                </CardHeader>
                <CardContent>
                    <ul
                        v-if="insights.biggest_expenses.length > 0"
                        class="divide-y divide-border"
                    >
                        <li
                            v-for="expense in insights.biggest_expenses"
                            :key="expense.id"
                            class="flex items-center justify-between gap-3 py-2 text-sm"
                        >
                            <div class="min-w-0">
                                <p class="truncate font-medium">
                                    {{
                                        expense.description ||
                                        expense.category ||
                                        'Expense'
                                    }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ formatDate(expense.date) }}
                                    <span v-if="expense.category">
                                        · {{ expense.category }}
                                    </span>
                                </p>
                            </div>
                            <AmountDisplay
                                :amount="expense.amount"
                                :currency="expense.currency"
                                type="expense"
                                size="sm"
                                :show-sign="false"
                            />
                        </li>
                    </ul>
                    <EmptyState
                        v-else
                        title="No expenses"
                        description="Nothing was spent in this period"
                        class="py-8"
                    />
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>
                        Due in the next {{ insights.payments.days }} days
                    </CardTitle>
                    <p class="text-sm text-muted-foreground">
                        <span
                            v-if="insights.payments.overdue.length > 0"
                            class="font-medium text-destructive"
                        >
                            {{ money(insights.payments.overdue_total) }}
                            overdue ·
                        </span>
                        {{ money(insights.payments.upcoming_total) }} coming up
                    </p>
                </CardHeader>
                <CardContent>
                    <ul v-if="payments.length > 0" class="text-sm">
                        <li
                            v-for="payment in payments"
                            :key="payment.id"
                            class="flex items-center gap-3 py-1.5"
                        >
                            <span
                                class="w-14 shrink-0 text-xs"
                                :class="
                                    payment.isOverdue
                                        ? 'font-medium text-destructive'
                                        : 'text-muted-foreground'
                                "
                            >
                                {{
                                    formatDate(payment.due_date, {
                                        year: undefined,
                                    })
                                }}
                            </span>
                            <span class="min-w-0 flex-1 truncate">
                                {{ payment.name }}
                            </span>
                            <AmountDisplay
                                :amount="payment.amount"
                                :currency="payment.currency"
                                :type="payment.type"
                                size="sm"
                            />
                        </li>
                    </ul>
                    <EmptyState
                        v-else
                        title="No payments due"
                        description="You're all caught up!"
                        class="py-8"
                    />
                    <Link
                        v-if="payments.length > 0"
                        :href="paymentsIndex.url()"
                        class="mt-3 inline-block text-sm font-medium text-primary hover:underline"
                    >
                        All payments
                    </Link>
                </CardContent>
            </Card>
        </div>
    </div>
</template>
