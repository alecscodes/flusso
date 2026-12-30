<script setup lang="ts">
import { Button } from '@/components/ui';
import type { PaginatedData } from '@/types';
import { Link } from '@inertiajs/vue3';

interface Props {
    paginator: PaginatedData<unknown>;
    /** What is listed, as a plural noun: "transactions". */
    label: string;
}

defineProps<Props>();
</script>

<template>
    <nav
        v-if="paginator.last_page > 1"
        :aria-label="`Pages of ${label}`"
        class="flex items-center justify-between gap-3 border-t border-border pt-4"
    >
        <p class="text-sm text-muted-foreground">
            Showing {{ paginator.from }} to {{ paginator.to }} of
            {{ paginator.total }} {{ label }}
        </p>
        <div class="flex gap-2">
            <Button
                v-if="paginator.prev_page_url"
                :as="Link"
                :href="paginator.prev_page_url"
                preserve-scroll
                preserve-state
                variant="outline"
                size="sm"
            >
                Previous
            </Button>
            <Button
                v-if="paginator.next_page_url"
                :as="Link"
                :href="paginator.next_page_url"
                preserve-scroll
                preserve-state
                variant="outline"
                size="sm"
            >
                Next
            </Button>
        </div>
    </nav>
</template>
