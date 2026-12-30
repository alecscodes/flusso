<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

test('password update page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('user-password.edit'));

    $response->assertStatus(200)
        ->assertInertia(fn ($page) => $page
            ->component('Settings/Password')
            ->has('passwordRules'));
});

test('password can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('user-password.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('user-password.edit'));

    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
});

test('correct password must be provided to update password', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('user-password.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    $response
        ->assertSessionHasErrors('current_password')
        ->assertRedirect(route('user-password.edit'));
});

test('changing the password signs out the other sessions and keeps this one', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    $signIn = fn () => $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('dashboard'));

    $signIn();
    $this->get(route('dashboard'))->assertOk();
    $otherSession = session()->all();

    $this->put(route('user-password.update'), [
        'current_password' => 'password', 'password' => 'new-password', 'password_confirmation' => 'new-password',
    ])->assertInertiaFlash('toast.message', 'Password updated.');
    $this->get(route('dashboard'))->assertOk();

    auth()->forgetGuards();
    session()->flush();
    $this->withSession($otherSession)->get(route('dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
});
