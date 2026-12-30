<?php

use App\Models\Account;
use App\Models\Transaction;
use App\Models\TransactionFile;
use App\Models\User;
use App\Services\FileUploadService;
use App\Services\TransactionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * A real upload: unlike a fake one, its type is read from the content.
 */
function attachmentsUpload(string $name, string $content): UploadedFile
{
    $path = (string) tempnam(sys_get_temp_dir(), 'attachment');
    file_put_contents($path, $content);

    return new UploadedFile($path, $name, null, null, true);
}

/**
 * @param  list<UploadedFile>  $files
 */
function attachmentsBook(Account $account, array $files): TestResponse
{
    return actingAs($account->user)->post(route('transactions.store'), [
        'type' => 'expense', 'account_id' => $account->id, 'amount' => 25, 'date' => '2026-04-12', 'files' => $files,
    ]);
}

/**
 * A stored attachment of a new transaction of the user.
 */
function attachmentsStored(User $user): TransactionFile
{
    $transaction = Transaction::factory()->create(['user_id' => $user->id, 'account_id' => Account::factory()->create(['user_id' => $user->id])->id]);
    $file = TransactionFile::factory()->create(['transaction_id' => $transaction->id]);
    Storage::disk('local')->put($file->path, 'the invoice');

    return $file;
}

beforeEach(function () {
    Storage::fake('local');
});

test('a file sent with a transaction is stored and can be downloaded by its owner', function () {
    $account = Account::factory()->create(['user_id' => User::factory()->create()->id, 'balance' => 100]);
    $content = "%PDF-1.4\n%%EOF";

    attachmentsBook($account, [attachmentsUpload('Factura mai.pdf', $content)])->assertSessionHasNoErrors();

    $file = Transaction::sole()->files()->sole();

    expect($file)->original_filename->toBe('Factura mai.pdf')->mime_type->toBe('application/pdf')->size->toBe(14)
        ->path->toBe("transaction-files/{$file->filename}")
        ->and(Storage::disk('local')->get($file->path))->toBe($content)
        ->and($account->fresh()->balance)->toBe('75.00');

    $download = actingAs($account->user)->get(route('transactions.files.download', [$file->transaction_id, $file]))
        ->assertOk()
        ->assertDownload('Factura mai.pdf');

    expect($download->streamedContent())->toBe($content);
});

test('files that are not allowed refuse the whole transaction', function (Closure $files, string $errorKey) {
    $account = Account::factory()->create(['user_id' => User::factory()->create()->id, 'balance' => 100]);

    attachmentsBook($account, $files())->assertSessionHasErrors($errorKey);

    expect(Transaction::count())->toBe(0)
        ->and(TransactionFile::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();
})->with([
    'a script named pdf' => [fn () => [attachmentsUpload('invoice.pdf', '<?php echo 1;')], 'files.0'],
    'more than 10 MB' => [fn () => [UploadedFile::fake()->create('invoice.pdf', 10241, 'application/pdf')], 'files.0'],
    'a sixth file' => [fn () => array_fill(0, 6, UploadedFile::fake()->create('invoice.pdf', 1, 'application/pdf')), 'files'],
]);

test('when the second file cannot be saved neither the transaction nor the first file stays', function () {
    $account = Account::factory()->create(['user_id' => User::factory()->create()->id, 'balance' => 100]);
    TransactionFile::creating(function () {
        throw_if(TransactionFile::count() === 1, RuntimeException::class, 'The second row fails.');
    });

    attachmentsBook($account, [attachmentsUpload('one.pdf', "%PDF-1.4\n1"), attachmentsUpload('two.pdf', "%PDF-1.4\n2")])->assertServerError();

    expect(Transaction::count())->toBe(0)
        ->and(TransactionFile::count())->toBe(0)
        ->and($account->fresh()->balance)->toBe('100.00')
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();
});

test('an attachment is closed to other users', function () {
    $file = attachmentsStored(User::factory()->create());

    actingAs(User::factory()->create())->get(route('transactions.files.download', [$file->transaction_id, $file]))->assertForbidden();
});

test('an attachment is only found under its own transaction', function () {
    $user = User::factory()->create();
    $file = attachmentsStored($user);
    $other = attachmentsStored($user);

    actingAs($user)->get(route('transactions.files.download', [$other->transaction_id, $file]))->assertNotFound();
});

test('an attachment whose file is gone from the disk is not found', function () {
    $user = User::factory()->create();
    $file = attachmentsStored($user);
    Storage::disk('local')->delete($file->path);

    actingAs($user)->get(route('transactions.files.download', [$file->transaction_id, $file]))->assertNotFound();
});

test('a stored copy is removed when the booking it belongs to rolls back', function () {
    $account = Account::factory()->create(['user_id' => User::factory()->create()->id, 'balance' => 100]);
    Storage::disk('local')->put('receipt.jpg', 'x');

    expect(fn () => DB::transaction(function () use ($account) {
        $transaction = app(TransactionService::class)->createTransaction($account->user, ['type' => 'expense', 'account_id' => $account->id, 'amount' => 5]);
        app(FileUploadService::class)->attachStoredCopy($transaction, 'receipt.jpg', 'receipt.jpg');
        expect(Storage::disk('local')->allFiles())->toHaveCount(2);

        throw new RuntimeException('Second line failed');
    }))->toThrow(RuntimeException::class, 'Second line failed');

    expect(Storage::disk('local')->allFiles())->toBe(['receipt.jpg']);
});

test('an attachment survives a permanent deletion that rolls back, and one another transaction uses is kept', function () {
    $account = Account::factory()->create(['user_id' => User::factory()->create()->id, 'balance' => 100]);
    $service = app(TransactionService::class);
    $transaction = $service->createTransaction($account->user, ['type' => 'expense', 'account_id' => $account->id, 'amount' => 5]);
    $other = $service->createTransaction($account->user, ['type' => 'expense', 'account_id' => $account->id, 'amount' => 5]);

    foreach ([[$transaction, 'own.pdf'], [$transaction, 'shared.pdf'], [$other, 'shared.pdf']] as [$owner, $path]) {
        Storage::disk('local')->put($path, 'x');
        $owner->files()->create(['filename' => $path, 'original_filename' => $path, 'mime_type' => 'application/pdf', 'size' => 1, 'path' => $path]);
    }

    expect(fn () => DB::transaction(function () use ($transaction) {
        Transaction::findOrFail($transaction->id)->forceDelete();

        throw new RuntimeException('Rolled back');
    }))->toThrow(RuntimeException::class, 'Rolled back');

    expect(TransactionFile::count())->toBe(3);
    Storage::disk('local')->assertExists(['own.pdf', 'shared.pdf']);

    $transaction->forceDelete();

    expect(TransactionFile::pluck('path')->all())->toBe(['shared.pdf']);
    Storage::disk('local')->assertMissing('own.pdf')->assertExists('shared.pdf');
});
