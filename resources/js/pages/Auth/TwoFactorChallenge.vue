<script setup lang="ts">
import { Button, Input, Label } from '@/components/ui';
import { store } from '@/routes/two-factor/login';
import { Form, Head } from '@inertiajs/vue3';
import { Shield } from '@lucide/vue';
import { computed, ref } from 'vue';

const recovery = ref(false);

const field = computed(() =>
    recovery.value
        ? {
              name: 'recovery_code',
              label: 'Recovery code',
              placeholder: 'xxxxx-xxxxx',
              hint: 'Enter one of your emergency recovery codes.',
              other: 'Use an authentication code',
          }
        : {
              name: 'code',
              label: 'Authentication code',
              placeholder: '000000',
              inputmode: 'numeric' as const,
              hint: 'Enter the authentication code from your authenticator app.',
              other: 'Use a recovery code',
          },
);

const toggleRecovery = (clearErrors: () => void): void => {
    recovery.value = !recovery.value;
    clearErrors();
};
</script>

<template>
    <Head title="Two-factor authentication" />

    <div class="text-center">
        <div
            class="mx-auto mb-6 flex h-16 w-16 items-center justify-center rounded-2xl bg-primary/10"
        >
            <Shield class="h-8 w-8 text-primary" />
        </div>

        <h1 class="text-2xl font-semibold text-foreground">
            Two-factor authentication
        </h1>
        <p class="mt-2 text-muted-foreground">
            {{ field.hint }}
        </p>
    </div>

    <Form
        v-bind="store.form()"
        reset-on-error
        v-slot="{ errors, processing, clearErrors }"
        class="mt-6 space-y-5"
    >
        <div class="space-y-2">
            <Label :for="field.name" required>{{ field.label }}</Label>
            <Input
                :id="field.name"
                :key="field.name"
                :name="field.name"
                type="text"
                :inputmode="field.inputmode"
                :placeholder="field.placeholder"
                autocomplete="one-time-code"
                :error="errors[field.name]"
                required
                autofocus
            />
        </div>

        <Button type="submit" class="w-full" :loading="processing">
            Verify
        </Button>

        <button
            type="button"
            class="w-full text-center text-sm text-primary hover:underline"
            @click="toggleRecovery(clearErrors)"
        >
            {{ field.other }}
        </button>
    </Form>
</template>
