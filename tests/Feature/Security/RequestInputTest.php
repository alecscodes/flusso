<?php

use App\Models\Account;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

test('text that is not UTF-8 is refused before it is stored', function () {
    $user = User::factory()->create(['name' => 'Ana']);

    $this->get("/login?next=a\xff")->assertBadRequest();
    $this->get("/login?a\xff=next")->assertBadRequest();
    actingAs($user)->patch(route('profile.update'), ['name' => "a\xff", 'email' => $user->email])->assertBadRequest();
    actingAs($user)->patch(route('profile.update'), ['name' => 'Ștefan', 'email' => $user->email])->assertRedirect(route('profile.edit'));

    expect($user->refresh()->name)->toBe('Ștefan');
});

test('a file whose name is not UTF-8 is refused', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id]);

    actingAs($user)->post(route('transactions.store'), [
        'type' => 'expense', 'account_id' => $account->id, 'amount' => 5, 'date' => '2026-03-10',
        'files' => [UploadedFile::fake()->image("a\xff.jpg")],
    ])->assertBadRequest();

    expect(DB::table('transactions')->count())->toBe(0);
});

test('a list where a sign-in page expects text is a client error', function (string $route, array $input) {
    $this->post(route($route), $input)->assertBadRequest();
})->with([
    'login' => ['login.store', ['email' => ['x'], 'password' => 'x']],
    'register' => ['register.store', ['email' => ['x']]],
    'forgot password' => ['password.email', ['email' => ['x']]],
    'reset password email' => ['password.update', ['email' => ['x'], 'token' => 'x', 'password' => 'x']],
    'reset password token' => ['password.update', ['email' => 'me@example.test', 'token' => ['x'], 'password' => 'x']],
]);

test('an unknown appearance cookie falls back to the system one', function (mixed $cookie, string $appearance) {
    $this->call('GET', '/', cookies: ['appearance' => $cookie])
        ->assertOk()
        ->assertSee("const appearance = '{$appearance}';", escape: false);
})->with([
    'a list' => [['x'], 'system'],
    'an unknown value' => ['blue', 'system'],
    'a known value' => ['dark', 'dark'],
]);
