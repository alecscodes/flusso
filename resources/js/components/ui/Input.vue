<script setup lang="ts">
import { cn } from '@/lib/utils';
import { computed, useAttrs, useId } from 'vue';

interface Props {
    modelValue?: string | number;
    defaultValue?: string | number;
    type?: string;
    error?: string;
    class?: string;
}

const props = withDefaults(defineProps<Props>(), {
    type: 'text',
});

const emit = defineEmits<{
    'update:modelValue': [value: string | number];
}>();

defineOptions({ inheritAttrs: false });

const attrs = useAttrs();
const errorId = useId();

// Without v-model only the default is bound: binding `value` would undo what was typed on every re-render.
const inputAttrs = computed(() => ({
    ...attrs,
    ...(props.modelValue === undefined
        ? { defaultValue: props.defaultValue }
        : { value: props.modelValue }),
}));

const describedBy = computed(
    () =>
        [attrs['aria-describedby'], props.error && errorId]
            .filter(Boolean)
            .join(' ') || undefined,
);

const inputClasses = computed(() =>
    cn(
        'flex h-11 w-full rounded-xl border bg-background px-4 py-2 text-base transition-all duration-200 md:text-sm',
        'placeholder:text-muted-foreground',
        'focus:border-primary focus:ring-2 focus:ring-ring focus:outline-none',
        'disabled:cursor-not-allowed disabled:opacity-50',
        'file:border-0 file:bg-transparent file:text-sm file:font-medium',
        props.error
            ? 'border-destructive focus:border-destructive focus:ring-destructive'
            : 'border-input hover:border-primary',
        props.class,
    ),
);

const handleInput = (event: Event) => {
    const target = event.target as HTMLInputElement;
    emit('update:modelValue', target.value);
};
</script>

<template>
    <div class="w-full">
        <input
            :type="type"
            v-bind="inputAttrs"
            :class="inputClasses"
            :aria-invalid="error !== undefined"
            :aria-describedby="describedBy"
            @input="handleInput"
        />
        <p v-if="error" :id="errorId" class="mt-1.5 text-sm text-destructive">
            {{ error }}
        </p>
    </div>
</template>
