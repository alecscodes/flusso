<script setup lang="ts">
import { CategoryBadge } from '@/components/data-display';
import { CategoryForm } from '@/components/forms';
import {
    Button,
    Card,
    CardContent,
    CardHeader,
    CardTitle,
    EmptyState,
    Modal,
} from '@/components/ui';
import { useLastValue } from '@/composables';
import {
    store as categoryStore,
    update as categoryUpdate,
    destroy as destroyCategory,
} from '@/routes/categories';
import type { Category } from '@/types';
import { Head, router } from '@inertiajs/vue3';
import { ArrowUp, Plus, Tag } from '@lucide/vue';
import { computed, ref } from 'vue';

interface Props {
    categories: Category[];
}

const props = defineProps<Props>();

const showCreateModal = ref(false);
const showEditModal = ref(false);
const editingCategory = ref<Category | null>(null);
// A closing dialog keeps its content until it has faded out.
const lastEditingCategory = useLastValue(editingCategory);
const createType = ref<'income' | 'expense'>('expense');

const groups = computed(() => [
    {
        type: 'income' as const,
        title: 'Income categories',
        dot: 'bg-emerald-500',
        icon: ArrowUp,
        emptyTitle: 'No income categories',
        emptyDescription: 'Add categories to organize your income',
        categories: props.categories.filter((c) => c.type === 'income'),
    },
    {
        type: 'expense' as const,
        title: 'Expense categories',
        dot: 'bg-rose-500',
        icon: Tag,
        emptyTitle: 'No expense categories',
        emptyDescription: 'Add categories to organize your expenses',
        categories: props.categories.filter((c) => c.type === 'expense'),
    },
]);

const openCreateModal = (type: 'income' | 'expense') => {
    createType.value = type;
    showCreateModal.value = true;
};

const openEditModal = (category: Category) => {
    editingCategory.value = category;
    showEditModal.value = true;
};

const closeEditModal = () => {
    showEditModal.value = false;
    editingCategory.value = null;
};

const deleteCategory = (category: Category) => {
    if (confirm(`Are you sure you want to delete "${category.name}"?`)) {
        router.delete(destroyCategory.url(category));
    }
};
</script>

<template>
    <Head title="Categories" />

    <div class="space-y-8">
        <div
            class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between"
        >
            <div>
                <h1
                    class="text-3xl font-semibold tracking-tight text-foreground"
                >
                    Categories
                </h1>
                <p class="mt-1 text-muted-foreground">
                    Organize your transactions with custom categories
                </p>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <Card v-for="group in groups" :key="group.type">
                <CardHeader class="flex flex-row items-center justify-between">
                    <CardTitle class="flex items-center gap-2">
                        <div :class="['h-3 w-3 rounded-full', group.dot]" />
                        {{ group.title }}
                    </CardTitle>
                    <Button size="sm" @click="openCreateModal(group.type)">
                        <Plus class="h-4 w-4" />
                        Add
                    </Button>
                </CardHeader>
                <CardContent>
                    <div v-if="group.categories.length > 0" class="space-y-2">
                        <div
                            v-for="category in group.categories"
                            :key="category.id"
                            class="group flex items-center justify-between rounded-xl p-3 transition-colors hover:bg-muted/50"
                        >
                            <CategoryBadge :category="category" size="md" />
                            <div
                                class="flex gap-1 transition-opacity [@media(hover:hover)]:opacity-0 [@media(hover:hover)]:group-focus-within:opacity-100 [@media(hover:hover)]:group-hover:opacity-100"
                            >
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    @click="openEditModal(category)"
                                >
                                    Edit
                                </Button>
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    class="text-destructive hover:bg-destructive/10 hover:text-destructive"
                                    @click="deleteCategory(category)"
                                >
                                    Delete
                                </Button>
                            </div>
                        </div>
                    </div>
                    <EmptyState
                        v-else
                        :title="group.emptyTitle"
                        :description="group.emptyDescription"
                        :icon="group.icon"
                        class="py-8"
                    >
                        <template #action>
                            <Button
                                size="sm"
                                @click="openCreateModal(group.type)"
                            >
                                <Plus class="h-4 w-4" />
                                Add category
                            </Button>
                        </template>
                    </EmptyState>
                </CardContent>
            </Card>
        </div>

        <Modal
            :open="showCreateModal"
            title="Add category"
            :description="`Add a new ${createType} category`"
            @close="showCreateModal = false"
        >
            <CategoryForm
                :type="createType"
                :action="categoryStore.url()"
                method="post"
                @success="showCreateModal = false"
                @cancel="showCreateModal = false"
            />
        </Modal>

        <Modal
            :open="showEditModal"
            title="Edit category"
            description="Update category details"
            @close="closeEditModal"
        >
            <CategoryForm
                v-if="lastEditingCategory"
                :key="lastEditingCategory.id"
                :category="lastEditingCategory"
                :type="lastEditingCategory.type"
                :action="categoryUpdate.url(lastEditingCategory)"
                method="patch"
                @success="closeEditModal"
                @cancel="closeEditModal"
            />
        </Modal>
    </div>
</template>
