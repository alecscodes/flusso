<script setup lang="ts">
import { cn } from '@/lib/utils';
import { computed, useAttrs, useId } from 'vue';

interface Props {
    modelValue?: string;
    error?: string;
    class?: string;
}

const props = defineProps<Props>();

const emit = defineEmits<{
    'update:modelValue': [value: string];
}>();

defineOptions({ inheritAttrs: false });

const attrs = useAttrs();
const errorId = useId();

const textareaClasses = computed(() =>
    cn(
        'flex min-h-[100px] w-full rounded-xl border bg-background px-4 py-3 text-base transition-all duration-200 md:text-sm',
        'placeholder:text-muted-foreground',
        'focus:border-primary focus:ring-2 focus:ring-ring focus:outline-none',
        'disabled:cursor-not-allowed disabled:opacity-50',
        'resize-none',
        props.error
            ? 'border-destructive focus:border-destructive focus:ring-destructive'
            : 'border-input hover:border-primary',
        props.class,
    ),
);

const handleInput = (event: Event) => {
    const target = event.target as HTMLTextAreaElement;
    emit('update:modelValue', target.value);
};
</script>

<template>
    <div class="w-full">
        <textarea
            :value="modelValue"
            :class="textareaClasses"
            v-bind="attrs"
            :aria-invalid="error !== undefined"
            :aria-describedby="error ? errorId : undefined"
            @input="handleInput"
        />
        <p v-if="error" :id="errorId" class="mt-1.5 text-sm text-destructive">
            {{ error }}
        </p>
    </div>
</template>
