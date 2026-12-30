<script setup lang="ts">
import { useCurrency } from '@/composables';
import { cn } from '@/lib/utils';
import { computed } from 'vue';

interface Props {
    amount: number | string;
    currency?: string;
    type?: 'income' | 'expense' | 'transfer' | 'neutral';
    size?: 'sm' | 'md' | 'lg' | 'xl';
    showSign?: boolean;
    class?: string;
}

const props = withDefaults(defineProps<Props>(), {
    currency: 'EUR',
    type: 'neutral',
    size: 'md',
    showSign: true,
});

const { formatCurrency } = useCurrency();

const formattedAmount = computed(() => {
    const value = formatCurrency(props.amount, props.currency);

    if (
        props.showSign &&
        props.type !== 'neutral' &&
        props.type !== 'transfer'
    ) {
        return props.type === 'income' ? `+${value}` : `-${value}`;
    }
    return value;
});

const sizeClasses = {
    sm: 'text-sm',
    md: 'text-base',
    lg: 'text-xl font-semibold',
    xl: 'text-3xl font-semibold',
};

const typeColors = {
    income: 'text-emerald-700 dark:text-emerald-400',
    expense: 'text-rose-700 dark:text-rose-400',
    transfer: 'text-blue-600 dark:text-blue-400',
    neutral: 'text-foreground',
};

const classes = computed(() =>
    cn(
        sizeClasses[props.size],
        typeColors[props.type],
        'tabular-nums',
        props.class,
    ),
);
</script>

<template>
    <span :class="classes">{{ formattedAmount }}</span>
</template>
