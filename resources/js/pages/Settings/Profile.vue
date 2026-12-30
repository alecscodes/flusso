<script setup lang="ts">
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import { Button, Input, Label } from '@/components/ui';
import { Form, Head } from '@inertiajs/vue3';
</script>

<template>
    <Head title="Profile" />

    <div class="space-y-8">
        <div>
            <h2 class="text-xl font-semibold text-foreground">
                Profile information
            </h2>
            <p class="mt-1 text-sm text-muted-foreground">
                Update your account's profile information and email address.
            </p>
        </div>

        <Form
            v-bind="ProfileController.update.form()"
            :options="{ preserveScroll: true }"
            class="space-y-4"
            v-slot="{ errors, processing, recentlySuccessful }"
        >
            <div class="space-y-2">
                <Label for="name" required>Name</Label>
                <Input
                    id="name"
                    name="name"
                    type="text"
                    autocomplete="name"
                    :default-value="$page.props.auth.user!.name"
                    :error="errors.name"
                    required
                />
            </div>

            <div class="space-y-2">
                <Label for="email" required>Email</Label>
                <Input
                    id="email"
                    name="email"
                    type="email"
                    autocomplete="email"
                    :default-value="$page.props.auth.user!.email"
                    :error="errors.email"
                    required
                />
            </div>

            <div class="flex items-center justify-end gap-4">
                <p
                    v-show="recentlySuccessful"
                    role="status"
                    class="text-sm text-muted-foreground"
                >
                    Saved.
                </p>
                <Button type="submit" :loading="processing">
                    Save changes
                </Button>
            </div>
        </Form>

        <div class="border-t border-border pt-8">
            <h2 class="text-xl font-semibold text-destructive">Danger zone</h2>
            <p class="mt-1 text-sm text-muted-foreground">
                Once you delete your account, all of your data will be
                permanently removed.
            </p>

            <Form
                v-bind="ProfileController.destroy.form()"
                class="mt-4 space-y-4"
                v-slot="{ errors, processing }"
            >
                <div class="space-y-2">
                    <Label for="delete-password" required
                        >Confirm password</Label
                    >
                    <Input
                        id="delete-password"
                        name="password"
                        type="password"
                        placeholder="Enter your password to confirm"
                        :error="errors.password"
                        required
                    />
                </div>

                <Button
                    type="submit"
                    variant="destructive"
                    :loading="processing"
                >
                    Delete account
                </Button>
            </Form>
        </div>
    </div>
</template>
