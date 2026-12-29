import type { Appearance, ResolvedAppearance } from '@/types/ui';
import { usePreferredDark } from '@vueuse/core';
import { computed, ref, watchEffect } from 'vue';

const appearance = ref(
    (localStorage.getItem('appearance') as Appearance | null) ?? 'system',
);
const systemIsDark = usePreferredDark();

const resolvedAppearance = computed<ResolvedAppearance>(() => {
    if (appearance.value === 'system') {
        return systemIsDark.value ? 'dark' : 'light';
    }

    return appearance.value;
});

const isDark = computed(() => resolvedAppearance.value === 'dark');

const updateAppearance = (value: Appearance): void => {
    appearance.value = value;
    localStorage.setItem('appearance', value);
    // The server reads the cookie to render the first paint in the right theme.
    document.cookie = `appearance=${value};path=/;max-age=${365 * 24 * 60 * 60};SameSite=Lax`;
};

const toggleTheme = (): void =>
    updateAppearance(isDark.value ? 'light' : 'dark');

/** Keeps the page in the chosen theme, also when the system switches its own. */
export function initializeTheme(): void {
    watchEffect(() =>
        document.documentElement.classList.toggle('dark', isDark.value),
    );
}

export function useAppearance() {
    return {
        appearance,
        resolvedAppearance,
        isDark,
        updateAppearance,
        toggleTheme,
    };
}
