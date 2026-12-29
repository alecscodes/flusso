import type { User } from '@/types';

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: { user: User | null; canManageInstance: boolean };
            /** Currencies left out of the page's totals because no exchange rate is available. */
            missingRates: string[];
            /** The HTML `passwordrules` attribute for password inputs. */
            passwordRules: string;
        };
    }
}
