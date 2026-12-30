<?php

namespace App\Services\Receipts;

use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Models\User;
use App\Services\FileUploadService;
use App\Services\TransactionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Books what the owner confirmed from a scanned receipt: one expense per entry,
 * through the TransactionService (so balances stay right), each with its own copy
 * of the receipt image attached. All or nothing.
 */
class ReceiptTransactionCreator
{
    /**
     * Create a new receipt transaction creator instance.
     */
    public function __construct(
        private readonly TransactionService $transactions,
        private readonly FileUploadService $files,
        private readonly ReceiptFileStore $store,
    ) {}

    /**
     * Book the confirmed entries and use up the scan, so it cannot be confirmed twice.
     *
     * @param  array{account_id: int, date: string, token: string, transactions: list<array{amount: numeric, category_id?: int|null, description?: string|null}>}  $data
     * @return Collection<int, Transaction>
     */
    public function create(User $user, array $data): Collection
    {
        return DB::transaction(function () use ($user, $data) {
            $disk = Storage::disk('local');
            $source = $this->store->path($user, $data['token']);
            $claimed = dirname((string) $source).'/claimed-'.$data['token'];

            // Renamed before anything is booked: a second confirmation of the same scan finds nothing.
            if ($source === null || ! $disk->move($source, $claimed)) {
                throw ValidationException::withMessages(['token' => 'The receipt is no longer available. Scan it again.']);
            }

            DB::afterRollBack(fn () => $disk->move($claimed, $source));
            DB::afterCommit(fn () => $disk->delete($claimed));

            return collect($data['transactions'])->map(function (array $entry) use ($user, $data, $claimed) {
                $transaction = $this->transactions->createTransaction($user, [
                    'account_id' => $data['account_id'],
                    'type' => TransactionType::Expense,
                    'amount' => $entry['amount'],
                    'date' => $data['date'],
                    'description' => $entry['description'] ?? null,
                    'category_id' => $entry['category_id'] ?? null,
                ]);

                $this->files->attachStoredCopy($transaction, $claimed, 'receipt.'.pathinfo($claimed, PATHINFO_EXTENSION));

                return $transaction;
            });
        });
    }
}
