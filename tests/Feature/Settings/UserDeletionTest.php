<?php

use App\Models\Account;
use App\Models\Statement;
use App\Models\Transaction;
use App\Models\TransactionFile;
use App\Models\User;
use App\Services\Statements\StatementSearchIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;

/**
 * A user with a file of every kind, an indexed statement and a notification.
 *
 * @return array{0: User, 1: list<string>}
 */
function userDeletionSetup(): array
{
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id]);
    $paths = ["statements/{$user->id}/a.pdf", "transaction-files/{$user->id}.jpg", "receipt-uploads/{$user->id}/x.jpg"];

    foreach ($paths as $path) {
        Storage::disk('local')->put($path, 'x');
    }

    $statement = Statement::factory()->create(['user_id' => $user->id, 'path' => $paths[0], 'extracted_text' => 'private words']);
    app(StatementSearchIndex::class)->index($statement);

    $transaction = Transaction::factory()->create(['user_id' => $user->id, 'account_id' => $account->id]);
    TransactionFile::query()->create(['transaction_id' => $transaction->id, 'path' => $paths[1], 'filename' => 'a.jpg', 'original_filename' => 'a.jpg', 'mime_type' => 'image/jpeg', 'size' => 1]);
    $transaction->delete(); // also the files of what is in the trash

    DB::table('notifications')->insert(['id' => Str::uuid()->toString(), 'type' => 'x', 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id, 'data' => '{}']);

    return [$user, $paths];
}

test('deleting an account leaves no file, indexed text or notification behind, and touches nobody else', function () {
    Storage::fake('local');
    [$user, $paths] = userDeletionSetup();
    [$other, $otherPaths] = userDeletionSetup();

    actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect('/');

    foreach ($paths as $path) {
        Storage::disk('local')->assertMissing($path);
    }

    foreach ($otherPaths as $path) {
        Storage::disk('local')->assertExists($path);
    }

    expect($user->fresh())->toBeNull()
        ->and($other->fresh())->not->toBeNull()
        ->and(DB::table('notifications')->pluck('notifiable_id')->map(fn ($id) => (int) $id)->all())->toBe([$other->id]);

    if (app(StatementSearchIndex::class)->isAvailable()) {
        expect(DB::table('statement_search')->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all())->toBe([$other->id]);
    }
});
