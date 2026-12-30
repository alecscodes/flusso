import { useDate } from '@/composables';

const { formatDate } = useDate();

/** The badge of a statement line, by its match status. */
export const lineStatuses: Record<
    string,
    { label: string; variant: 'success' | 'warning' | 'secondary' | 'outline' }
> = {
    unmatched: { label: 'Not in Flusso', variant: 'warning' },
    matched: { label: 'Matched', variant: 'success' },
    imported: { label: 'Imported', variant: 'secondary' },
    ignored: { label: 'Ignored', variant: 'outline' },
};

export function statementPeriod(statement: {
    period_start: string | null;
    period_end: string | null;
}): string {
    return statement.period_start && statement.period_end
        ? `${formatDate(statement.period_start)} to ${formatDate(statement.period_end)}`
        : 'Period unknown';
}

export function statementOrigin(statement: {
    institution: string | null;
    account_name: string | null;
    account_label: string | null;
}): string {
    return (
        [
            statement.institution,
            statement.account_name ?? statement.account_label,
        ]
            .filter(Boolean)
            .join(' · ') || 'Unlabeled account'
    );
}
