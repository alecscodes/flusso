<script setup lang="ts">
import { getInitials } from '@/lib/utils';

defineProps<{ name: string }>();
</script>

<template>
    <div
        class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-primary/10 text-xs font-semibold text-primary"
    >
        {{ getInitials(name) }}
    </div>
</template>
