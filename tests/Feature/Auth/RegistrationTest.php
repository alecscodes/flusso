<?php

use App\Actions\Fortify\CreateNewUser;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

test('registration screen can be rendered', function () {
    $response = $this->get(route('register'));

    $response->assertStatus(200)
        ->assertInertia(fn ($page) => $page
            ->component('Auth/Register')
            ->has('passwordRules'));
});

test('new users can register', function () {
    $response = $this->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => '1',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('an email typed with capitals is registered in lowercase', function () {
    $this->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'Test@Example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => '1',
    ])->assertSessionHasNoErrors();

    expect(User::sole()->email)->toBe('test@example.com');
});

test('the password rules are shared with every page, not passed one by one', function () {
    $this->actingAs(User::factory()->create())->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page->where('passwordRules', Password::defaults()->toPasswordRulesString()));
});

test('the registration rules themselves require a lowercase email', function () {
    expect(fn () => app(CreateNewUser::class)->create([
        'name' => 'Test User', 'email' => 'Test@Example.com', 'password' => 'password', 'password_confirmation' => 'password', 'terms' => '1',
    ]))->toThrow(ValidationException::class);
});

test('a closed registration refuses everybody, without saying which emails exist', function (string $email) {
    User::factory()->create(['email' => 'taken@example.com']);

    $this->post(route('register.store'), [
        'name' => 'Test User', 'email' => $email, 'password' => 'password', 'password_confirmation' => 'password', 'terms' => '1',
    ])->assertSessionHasErrors(['email' => 'Registration is currently disabled.']);

    $this->assertGuest();
    expect(User::count())->toBe(1);
})->with(['new@example.com', 'taken@example.com']);

test('of two people who open a new instance at the same moment only one gets in', function () {
    // The other one is there once this request may write, after it saw an empty instance.
    Event::listen(fn (TransactionBeginning $event) => User::exists() || User::factory()->create(['email' => 'first@example.com']));

    $this->post(route('register.store'), [
        'name' => 'Test User', 'email' => 'second@example.com', 'password' => 'password', 'password_confirmation' => 'password', 'terms' => '1',
    ])->assertSessionHasErrors(['email' => 'Registration is currently disabled.']);

    $this->assertGuest();
    expect(User::where('email', 'second@example.com')->exists())->toBeFalse();
});

test('a password with a NUL byte is refused', function () {
    $this->post(route('register.store'), [
        'name' => 'Test User', 'email' => 'test@example.com', 'password' => "pass\0word", 'password_confirmation' => "pass\0word", 'terms' => '1',
    ])->assertSessionHasErrors('password');

    expect(User::count())->toBe(0);
});

test('nobody registers without accepting the license and the disclaimer', function (array $terms) {
    $this->post(route('register.store'), [
        'name' => 'Test User', 'email' => 'test@example.com', 'password' => 'password', 'password_confirmation' => 'password', ...$terms,
    ])->assertSessionHasErrors('terms');

    $this->assertGuest();
    expect(User::count())->toBe(0);
})->with([
    'not sent' => [[]],
    'not ticked' => [['terms' => '0']],
]);
