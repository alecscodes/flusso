<?php

namespace App\Services;

use App\Models\Statement;
use App\Models\TransactionFile;
use App\Models\User;
use App\Services\Ai\ChatGptConnection;
use App\Services\Receipts\ReceiptFileStore;
use App\Services\Statements\StatementSearchIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Removes a user with everything the database cascade does not reach: the files on
 * disk, the full-text index of their statements, their notifications, app tokens and ChatGPT session.
 */
class UserDeletionService
{
    public function __construct(
        private readonly StatementSearchIndex $searchIndex,
        private readonly ReceiptFileStore $receipts,
        private readonly ChatGptConnection $chatGpt,
    ) {}

    public function delete(User $user): void
    {
        $paths = $user->statements()->pluck('path')
            ->concat(TransactionFile::query()
                ->whereIn('transaction_id', $user->transactions()->withTrashed()->select('id'))
                ->pluck('path'))
            ->all();

        DB::transaction(function () use ($user) {
            $user->statements()->select(['id', 'user_id'])->eachById(fn (Statement $statement) => $this->searchIndex->forget($statement));
            $user->notifications()->delete();
            $user->tokens()->delete();
            $user->delete();
        });

        $this->chatGpt->forgetUser($user);

        // Files last: they cannot be brought back if the deletion fails.
        Storage::disk('local')->delete($paths);
        $this->receipts->discardAll($user);
    }
}
