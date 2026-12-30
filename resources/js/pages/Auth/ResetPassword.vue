<script setup lang="ts">
import { Button, Input, Label } from '@/components/ui';
import { update } from '@/routes/password';
import { Form, Head, setLayoutProps } from '@inertiajs/vue3';

setLayoutProps({
    title: 'Reset your password',
    description: 'Enter your new password below',
});

interface Props {
    email: string;
    token: string;
}

defineProps<Props>();
</script>

<template>
    <Head title="Reset password" />

    <Form
        v-bind="update.form()"
        :transform="(data) => ({ ...data, token })"
        :reset-on-success="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
        class="space-y-5"
    >
        <div class="space-y-2">
            <Label for="email" required>Email</Label>
            <Input
                id="email"
                name="email"
                type="email"
                autocomplete="email"
                :default-value="email"
                :error="errors.email"
                required
                readonly
            />
        </div>

        <div class="space-y-2">
            <Label for="password" required>New password</Label>
            <Input
                id="password"
                name="password"
                type="password"
                placeholder="••••••••"
                autocomplete="new-password"
                :passwordrules="$page.props.passwordRules"
                :error="errors.password"
                required
                autofocus
            />
        </div>

        <div class="space-y-2">
            <Label for="password_confirmation" required>Confirm password</Label>
            <Input
                id="password_confirmation"
                name="password_confirmation"
                type="password"
                placeholder="••••••••"
                autocomplete="new-password"
                :passwordrules="$page.props.passwordRules"
                :error="errors.password_confirmation"
                required
            />
        </div>

        <Button type="submit" class="w-full" :loading="processing">
            Reset password
        </Button>
    </Form>
</template>
