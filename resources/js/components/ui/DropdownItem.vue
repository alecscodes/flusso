<script setup lang="ts">
import { cn } from '@/lib/utils';
import { computed, type Component } from 'vue';

interface Props {
    as?: string | Component;
    destructive?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
    as: 'button',
    destructive: false,
});

const classes = computed(() =>
    cn(
        'flex w-full items-center gap-2 rounded-lg px-3 py-2 text-sm transition-colors',
        props.destructive
            ? 'text-destructive hover:bg-destructive/10'
            : 'text-foreground hover:bg-accent hover:text-accent-foreground',
    ),
);
</script>

<template>
    <component :is="as" :class="classes">
        <slot />
    </component>
</template>
