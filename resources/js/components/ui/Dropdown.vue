<script setup lang="ts">
import { cn } from '@/lib/utils';
import { onClickOutside } from '@vueuse/core';
import { computed, ref } from 'vue';

interface Props {
    align?: 'left' | 'right';
    width?: 'auto' | 'md';
    placement?: 'above' | 'below';
    class?: string;
    wrapperClass?: string;
}

const props = withDefaults(defineProps<Props>(), {
    align: 'right',
    width: 'auto',
    placement: 'above',
});

const open = ref(false);
const dropdownRef = ref<HTMLElement | null>(null);
const triggerRef = ref<HTMLElement | null>(null);

const widthClasses = {
    auto: 'w-auto',
    md: 'w-56',
};

const contentClasses = computed(() =>
    cn(
        'absolute z-50 rounded-xl border border-border bg-card p-1 shadow-lg',
        'animate-in duration-150 fade-in-0 zoom-in-95',
        props.placement === 'above' ? 'bottom-full mb-2' : 'top-full mt-2',
        props.align === 'right' ? 'right-0' : 'left-0',
        widthClasses[props.width],
        props.class,
    ),
);

onClickOutside(dropdownRef, () => {
    open.value = false;
});

const toggle = () => {
    open.value = !open.value;
};

const close = () => {
    open.value = false;
};

/** Escape closes only an open menu (otherwise it belongs to whatever contains this) and returns focus to the trigger. */
const closeOnEscape = (event: KeyboardEvent) => {
    if (!open.value) return;

    event.stopPropagation();
    close();
    triggerRef.value?.querySelector<HTMLElement>('button, a[href]')?.focus();
};
</script>

<template>
    <div
        ref="dropdownRef"
        :class="cn('relative inline-block', props.wrapperClass)"
        @keydown.esc="closeOnEscape"
    >
        <div ref="triggerRef" @click.stop="toggle">
            <slot name="trigger" :open="open" />
        </div>
        <Transition
            enter-active-class="duration-150 ease-out"
            enter-from-class="opacity-0 scale-95"
            enter-to-class="opacity-100 scale-100"
            leave-active-class="duration-100 ease-in"
            leave-from-class="opacity-100 scale-100"
            leave-to-class="opacity-0 scale-95"
        >
            <div v-if="open" :class="contentClasses">
                <slot :close="close" />
            </div>
        </Transition>
    </div>
</template>
