import { destroy } from '@/routes/accounts';
import type { Account } from '@/types';
import { router } from '@inertiajs/vue3';

const currencyGradients: Record<string, string> = {
    EUR: 'from-blue-500 to-indigo-600',
    USD: 'from-emerald-500 to-teal-600',
    GBP: 'from-purple-500 to-pink-600',
    CHF: 'from-red-500 to-orange-600',
    PLN: 'from-rose-500 to-red-600',
};

export function accountGradient(account: Account): string {
    return currencyGradients[account.currency] ?? 'from-primary to-accent';
}

export function archiveAccount(account: Account): void {
    if (
        confirm(
            `Archive "${account.name}"? Its history stays, but it disappears from your accounts and its planned payments stop.`,
        )
    ) {
        router.delete(destroy.url(account));
    }
}
