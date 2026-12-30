<script setup lang="ts">
import { useCategoryIcons } from '@/composables/useCategoryIcons';
import { cn } from '@/lib/utils';
import type { Category } from '@/types';
import { computed } from 'vue';

interface Props {
    category: Pick<Category, 'name' | 'icon' | 'color'>;
    size?: 'sm' | 'md';
    class?: string;
}

const props = withDefaults(defineProps<Props>(), {
    size: 'md',
});

const categoryIcons = useCategoryIcons();

const iconComponent = computed(() =>
    categoryIcons.value?.getCategoryIconComponent(props.category.icon),
);

const sizeClasses = {
    sm: 'px-2 py-0.5 text-xs gap-1',
    md: 'px-2.5 py-1 text-sm gap-1.5',
};

const iconSizes = {
    sm: 'h-3 w-3',
    md: 'h-3.5 w-3.5',
};

const badgeClasses = computed(() =>
    cn(
        'inline-flex items-center rounded-full font-medium',
        sizeClasses[props.size],
        props.class,
    ),
);

const badgeStyle = computed(() => {
    const color = props.category.color || '#7c3aed';
    return {
        backgroundColor: `${color}15`,
        // Half the text colour of the theme, so a light category colour stays readable.
        color: `color-mix(in srgb, ${color} 50%, var(--foreground))`,
    };
});
</script>

<template>
    <span :class="badgeClasses" :style="badgeStyle">
        <component
            :is="iconComponent"
            v-if="iconComponent"
            :class="iconSizes[size]"
        />
        <span
            v-else-if="category.icon"
            :class="iconSizes[size]"
            aria-hidden="true"
        />
        {{ category.name }}
    </span>
</template>
