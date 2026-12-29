<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Statement;
use App\Models\TransactionFile;
use App\Models\User;
use App\Services\Ai\AiSettings;
use App\Services\Ai\ChatGptConnection;
use App\Services\Receipts\ReceiptFileStore;
use App\Services\Statements\StatementSearchIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\AuthCode;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

/**
 * Removes a user with everything the database cascade does not reach: the files on
 * disk, the full-text index of their statements, their notifications, sessions, password reset token,
 * app tokens and ChatGPT session, and the AI settings when they owned the instance.
 */
class UserDeletionService
{
    /**
     * Create a new user deletion service instance.
     */
    public function __construct(
        private readonly StatementSearchIndex $searchIndex,
        private readonly ReceiptFileStore $receipts,
        private readonly ChatGptConnection $chatGpt,
    ) {}

    /**
     * Delete a user and everything that is theirs.
     */
    public function delete(User $user): void
    {
        $ownsInstance = $user->can('manage-instance');
        $paths = $user->statements()->pluck('path')
            ->concat(TransactionFile::query()
                ->whereIn('transaction_id', $user->transactions()->withTrashed()->select('id'))
                ->pluck('path'))
            ->all();

        DB::transaction(function () use ($user, $ownsInstance) {
            $user->statements()->select(['id', 'user_id'])->eachById(fn (Statement $statement) => $this->searchIndex->forget($statement));
            $user->notifications()->delete();
            Password::broker()->deleteToken($user);
            DB::table('sessions')->where('user_id', $user->id)->delete();
            RefreshToken::whereIn('access_token_id', Token::where('user_id', $user->id)->select('id'))->delete();
            Token::where('user_id', $user->id)->delete();
            AuthCode::where('user_id', $user->id)->delete();

            // The next user becomes the owner, but must not go on using this one's API key.
            if ($ownsInstance) {
                Setting::where('key', AiSettings::KEY)->delete();
            }

            $user->delete();
        });

        $this->chatGpt->forgetUser($user);

        // Files last: they cannot be brought back if the deletion fails.
        Storage::disk('local')->delete($paths);
        $this->receipts->discardAll($user);
    }
}
