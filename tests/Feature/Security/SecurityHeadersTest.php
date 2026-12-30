<?php

use App\Models\Account;
use App\Models\Transaction;
use App\Models\TransactionFile;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

function assertSecurityHeaders(TestResponse $response): void
{
    $response->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'same-origin')
        ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
}

test('pages, refusals and connector addresses cannot be framed or sniffed', function (string $path, int $status) {
    assertSecurityHeaders($this->get($path)->assertStatus($status));
})->with([
    'a page' => ['/login', 200],
    'an unknown address' => ['/build/missing.js', 404],
    'malformed input' => ["/login?next=a\xff", 400],
    'a connector address' => ['/.well-known/oauth-protected-resource', 200],
]);

test('a download carries the headers and still arrives', function () {
    Storage::fake('local')->put('transaction-files/a.jpg', 'picture');
    $user = User::factory()->create();
    $transaction = Transaction::factory()->create(['user_id' => $user->id, 'account_id' => Account::factory()->create(['user_id' => $user->id])->id]);
    $file = TransactionFile::query()->create(['transaction_id' => $transaction->id, 'path' => 'transaction-files/a.jpg', 'filename' => 'a.jpg', 'original_filename' => 'a.jpg', 'mime_type' => 'image/jpeg', 'size' => 7]);

    $response = actingAs($user)->get(route('transactions.files.download', [$transaction, $file]))->assertDownload('a.jpg');

    assertSecurityHeaders($response);
    expect($response->streamedContent())->toBe('picture');
});
