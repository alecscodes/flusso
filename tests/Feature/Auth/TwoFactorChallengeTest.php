<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

test('two factor challenge redirects to login when not authenticated', function () {
    if (! Features::canManageTwoFactorAuthentication()) {
        $this->markTestSkipped('Two-factor authentication is not enabled.');
    }

    $response = $this->get(route('two-factor.login'));

    $response->assertRedirect(route('login'));
});

test('two factor challenge can be rendered', function () {
    if (! Features::canManageTwoFactorAuthentication()) {
        $this->markTestSkipped('Two-factor authentication is not enabled.');
    }

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->create();

    $user->forceFill([
        'two_factor_secret' => encrypt('test-secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code1', 'code2'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->get(route('two-factor.login'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Auth/TwoFactorChallenge')
        );
});

test('somebody who has the password cannot try more than 20 codes in an hour', function () {
    $this->freezeTime();
    $user = User::factory()->create(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()]);
    $try = fn () => $this->withSession(['login.id' => $user->id])->post(route('two-factor.login.store'), ['code' => '000000']);

    foreach (range(1, 4) as $minute) {
        foreach (range(1, 5) as $attempt) {
            $try()->assertRedirect(route('two-factor.login'));
        }

        $try()->assertTooManyRequests();
        $this->travel(61)->seconds();
    }

    $try()->assertTooManyRequests();
    $this->travel(1)->hours();
    $try()->assertRedirect(route('two-factor.login'));
});
