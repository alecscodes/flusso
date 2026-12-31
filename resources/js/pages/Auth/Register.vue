<script setup lang="ts">
import { Button, Checkbox, Input, Label } from '@/components/ui';
import { GITHUB_REPO_URL } from '@/lib/constants';
import { login } from '@/routes';
import { store } from '@/routes/register';
import { Form, Head, Link, setLayoutProps } from '@inertiajs/vue3';
import { ref } from 'vue';

setLayoutProps({
    title: 'Create your account',
    description: 'Start managing your finances today',
});

const terms = ref(false);
</script>

<template>
    <Head title="Create account" />

    <Form
        v-bind="store.form()"
        :reset-on-success="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
        class="space-y-5"
    >
        <div class="space-y-2">
            <Label for="name" required>Full name</Label>
            <Input
                id="name"
                name="name"
                type="text"
                placeholder="John Doe"
                autocomplete="name"
                :error="errors.name"
                required
                autofocus
            />
        </div>

        <div class="space-y-2">
            <Label for="email" required>Email</Label>
            <Input
                id="email"
                name="email"
                type="email"
                placeholder="you@example.com"
                autocomplete="email"
                :error="errors.email"
                required
            />
        </div>

        <div class="space-y-2">
            <Label for="password" required>Password</Label>
            <Input
                id="password"
                name="password"
                type="password"
                placeholder="••••••••"
                autocomplete="new-password"
                :passwordrules="$page.props.passwordRules"
                :error="errors.password"
                required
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

        <div class="space-y-2">
            <div class="flex items-start gap-2">
                <Checkbox id="terms" v-model="terms" />
                <Label for="terms" class="cursor-pointer leading-normal">
                    I have read the
                    <a
                        :href="`${GITHUB_REPO_URL}/blob/main/LICENSE`"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="text-primary underline"
                        >license</a
                    >
                    and the
                    <a
                        :href="`${GITHUB_REPO_URL}/blob/main/DISCLAIMER.md`"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="text-primary underline"
                        >disclaimer</a
                    >, I have checked the code, and I accept them
                </Label>
                <input v-if="terms" type="hidden" name="terms" value="1" />
            </div>
            <p v-if="errors.terms" class="text-sm text-destructive">
                {{ errors.terms }}
            </p>
        </div>

        <Button type="submit" class="w-full" :loading="processing">
            Create account
        </Button>
    </Form>

    <div class="mt-6 text-center">
        <p class="text-sm text-muted-foreground">
            Already have an account?
            <Link
                :href="login().url"
                class="font-medium text-primary hover:underline"
            >
                Sign in
            </Link>
        </p>
    </div>
</template>
