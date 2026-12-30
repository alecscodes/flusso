import { destroy } from '@/routes/accounts';
import type { Account } from '@/types';
import { router } from '@inertiajs/vue3';

/** The parts of an account a select needs; the statement pages get no more than the first three. */
type SelectableAccount = Pick<Account, 'id' | 'name' | 'currency'> &
    Partial<Pick<Account, 'deleted_at'>>;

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

/** The accounts as the options of a select, e.g. "Main (EUR)". */
export function accountOptions(
    accounts: SelectableAccount[],
): { value: string; label: string }[] {
    return accounts.map((account) => ({
        value: String(account.id),
        label: `${account.name} (${account.currency})${account.deleted_at ? ' · archived' : ''}`,
    }));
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
