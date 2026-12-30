<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

use function Pest\Laravel\actingAs;

test('using up one limit leaves the others alone', function () {
    $user = User::factory()->create();

    foreach (range(1, 6) as $attempt) {
        actingAs($user)->post(route('settings.ai.test'))->assertRedirect();
    }

    actingAs($user)->post(route('settings.ai.test'))->assertTooManyRequests();
    actingAs($user)->post(route('password.confirm.store'), ['password' => 'wrong'])->assertSessionHasErrors('password');
    actingAs($user)->put(route('user-password.update'), [
        'current_password' => 'password', 'password' => 'new-password', 'password_confirmation' => 'new-password',
    ])->assertSessionHasNoErrors()->assertRedirect(route('user-password.edit'));

    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
});

test('a password cannot be guessed by deleting the account', function () {
    $user = User::factory()->create();

    foreach (range(1, 6) as $attempt) {
        actingAs($user)->delete(route('profile.destroy'), ['password' => 'wrong'])->assertSessionHasErrors('password');
    }

    actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])->assertTooManyRequests();

    expect($user->fresh())->not->toBeNull();
});

test('registration and password resets are limited per visitor', function (string $route) {
    foreach (range(1, 30) as $attempt) {
        $this->post(route($route))->assertSessionHasErrors('email');
    }

    $this->post(route($route))->assertTooManyRequests();
})->with(['register.store', 'password.email', 'password.update']);
