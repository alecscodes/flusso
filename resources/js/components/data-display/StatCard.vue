<script setup lang="ts">
import { cn } from '@/lib/utils';
import { computed, type Component } from 'vue';

interface Props {
    title: string;
    value: string | number;
    subtitle?: string;
    icon?: Component;
    /** Overrides the default primary tint of the icon. */
    iconClass?: string;
    class?: string;
}

const props = defineProps<Props>();

const cardClasses = computed(() =>
    cn(
        '@container relative min-w-0 overflow-hidden rounded-2xl border border-border bg-card p-4 sm:p-6',
        'transition-all duration-300 hover:-translate-y-1 hover:shadow-lg hover:shadow-primary/5',
        props.class,
    ),
);
</script>

<template>
    <div :class="cardClasses">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0 space-y-1">
                <p
                    class="text-xs font-medium text-muted-foreground @[10rem]:text-sm"
                >
                    {{ title }}
                </p>
                <!-- Money is never cut off: the size follows the card's width and, at worst, the value wraps. -->
                <p
                    class="text-base font-semibold tracking-tight break-words text-foreground tabular-nums @[10rem]:text-lg @[14rem]:text-xl @[20rem]:text-2xl @[24rem]:text-3xl"
                >
                    {{ value }}
                </p>
                <p v-if="subtitle" class="text-sm text-muted-foreground">
                    {{ subtitle }}
                </p>
            </div>
            <div
                v-if="icon"
                :class="
                    cn(
                        'hidden shrink-0 rounded-xl bg-primary/10 p-2.5 text-primary sm:p-3 @[14rem]:block',
                        iconClass,
                    )
                "
            >
                <component :is="icon" class="h-6 w-6" />
            </div>
        </div>
        <div
            class="absolute -top-8 -right-8 h-32 w-32 rounded-full bg-primary/5"
        />
    </div>
</template>
