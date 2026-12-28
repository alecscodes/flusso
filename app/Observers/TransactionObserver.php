<?php

namespace App\Observers;

use App\Enums\StatementLineStatus;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Payment;
use App\Models\StatementLine;
use App\Models\Transaction;
use RuntimeException;

/**
 * Keeps the ledger invariant: every create/update/delete/restore recalculates the
 * balance of each account the transaction touches (now and before the change).
 */
class TransactionObserver
{
    public function saving(Transaction $transaction): void
    {
        $account = Account::withTrashed()->findOrFail($transaction->account_id);
        $transaction->currency = $account->currency;

        // Only an expense can be an advance, only for someone, and a transfer is nobody's.
        if ($transaction->type === TransactionType::Transfer) {
            $transaction->counterparty_id = null;
        }

        if ($transaction->type !== TransactionType::Expense || $transaction->counterparty_id === null) {
            $transaction->is_advance = false;
        }

        if ($transaction->type !== TransactionType::Transfer) {
            $transaction->to_account_id = null;
            $transaction->to_amount = null;

            return;
        }

        $transaction->category_id = null;

        $toAccount = Account::withTrashed()->findOrFail($transaction->to_account_id);

        // Between accounts of one currency exactly what left arrives.
        if ($toAccount->currency === $account->currency) {
            $transaction->to_amount = $transaction->amount;

            return;
        }

        throw_if(
            $transaction->to_amount === null,
            RuntimeException::class,
            'A cross-currency transfer needs the amount received.',
        );
    }

    public function created(Transaction $transaction): void
    {
        $this->recalculate($transaction);
    }

    /**
     * Only a change to what the ledger sums needs the balances redone, and on the accounts it used to touch as well.
     */
    public function updated(Transaction $transaction): void
    {
        if ($transaction->wasChanged(['account_id', 'to_account_id', 'type', 'amount', 'to_amount'])) {
            $this->recalculate($transaction, [
                $transaction->getOriginal('account_id'),
                $transaction->getOriginal('to_account_id'),
            ]);
        }
    }

    /**
     * Before the row goes, while the foreign key still says which lines point at it: a statement
     * line that was imported as this transaction or matched to it is open again.
     */
    public function deleting(Transaction $transaction): void
    {
        StatementLine::where('matched_transaction_id', $transaction->id)
            ->whereIn('match_status', [StatementLineStatus::Imported->value, StatementLineStatus::Matched->value])
            ->update(['match_status' => StatementLineStatus::Unmatched->value, 'matched_transaction_id' => null]);
    }

    /**
     * Fires for soft and force deletes: a payment whose transaction is gone is open again.
     */
    public function deleted(Transaction $transaction): void
    {
        Payment::where('transaction_id', $transaction->id)->update(['transaction_id' => null]);

        $this->recalculate($transaction);
    }

    /**
     * Its settlements count again as they were: any over-settlement this causes is
     * shown to the owner (see CounterpartyService::overSettled), never fixed silently.
     */
    public function restored(Transaction $transaction): void
    {
        $this->recalculate($transaction);
    }

    /**
     * @param  array<int, int|null>  $previousAccountIds
     */
    private function recalculate(Transaction $transaction, array $previousAccountIds = []): void
    {
        $ids = array_filter([$transaction->account_id, $transaction->to_account_id, ...$previousAccountIds]);

        Account::withTrashed()->whereKey(array_unique($ids))->get()
            ->each(fn (Account $account) => $account->recalculateBalance());
    }
}
