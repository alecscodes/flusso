import { destroy } from '@/routes/planned-payments';
import type { RecurringPayment } from '@/types';
import { router } from '@inertiajs/vue3';

export function deletePlannedPayment(rule: RecurringPayment): void {
    if (
        confirm(
            `Delete "${rule.name}"? Unpaid payments are removed, what you already paid stays in your transactions.`,
        )
    ) {
        router.delete(destroy.url(rule));
    }
}
