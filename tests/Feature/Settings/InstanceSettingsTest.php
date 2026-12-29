<?php

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->member = User::factory()->create();
});

test('registration and banned IPs are managed by the owner only', function () {
    actingAs($this->owner)->get(route('settings.registration.edit'))->assertOk();
    actingAs($this->owner)->get(route('settings.banned-ips.index'))->assertOk();

    actingAs($this->member)->get(route('settings.registration.edit'))->assertForbidden();
    actingAs($this->member)->patch(route('settings.registration.update'), ['registration_enabled' => true])->assertForbidden();
    actingAs($this->member)->get(route('settings.banned-ips.index'))->assertForbidden();
    actingAs($this->member)->delete(route('settings.banned-ips.destroy'), ['ip' => '203.0.113.9'])->assertForbidden();

    expect(Setting::isRegistrationAllowed())->toBeFalse();
});

test('the owner can open registration', function () {
    actingAs($this->owner)->patch(route('settings.registration.update'), ['registration_enabled' => true])
        ->assertRedirect(route('settings.registration.edit'))
        ->assertInertiaFlash('toast.message', 'Registration settings saved.');

    expect(Setting::isRegistrationAllowed())->toBeTrue();
    actingAs($this->owner)->get(route('settings.registration.edit'))->assertInertia(fn (Assert $page) => $page->where('registrationEnabled', true));
});

test('every user can manage their own connected apps and finance settings', function () {
    actingAs($this->member)->get(route('settings.connected-apps.index'))->assertOk();
    actingAs($this->member)->get(route('settings.finance.edit'))->assertOk();
    actingAs($this->member)->patch(route('settings.finance.update'), ['reset_date' => 15])->assertInertiaFlash('toast.message', 'Finance settings saved.');
    expect($this->member->fresh()->reset_date)->toBe(15);
});

test('an IP can be unbanned from the settings, and the address is validated', function () {
    DB::table('banned_ips')->insert(['ip' => '203.0.113.9', 'reason' => 'probe', 'created_at' => now(), 'updated_at' => now()]);

    actingAs($this->owner)->from(route('settings.banned-ips.index'))->delete(route('settings.banned-ips.destroy'), ['ip' => 'not-an-ip'])
        ->assertSessionHasErrors('ip');
    expect(DB::table('banned_ips')->count())->toBe(1);

    actingAs($this->owner)->delete(route('settings.banned-ips.destroy'), ['ip' => '203.0.113.9'])->assertRedirect(route('settings.banned-ips.index'));
    expect(DB::table('banned_ips')->count())->toBe(0);
});

test('only the owner is told they can manage the instance', function () {
    actingAs($this->owner)->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('auth.canManageInstance', true));

    actingAs($this->member)->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('auth.canManageInstance', false));
});

test('a missing or odd answer does not close the registration', function (array $input) {
    Setting::set('registration_enabled', '1');

    actingAs($this->owner)->patch(route('settings.registration.update'), $input)->assertSessionHasErrors('registration_enabled');

    expect(Setting::isRegistrationAllowed())->toBeTrue();
})->with(['missing' => [[]], 'not a boolean' => [['registration_enabled' => 'abc']]]);

test('banned IPs are listed fifty a page, the newest first', function () {
    foreach (range(1, 51) as $number) {
        DB::table('banned_ips')->insert(['ip' => "203.0.113.{$number}", 'reason' => 'probe', 'created_at' => '2026-07-01 10:00:00', 'updated_at' => now()]);
    }

    actingAs($this->owner)->get(route('settings.banned-ips.index'))->assertInertia(fn (Assert $page) => $page
        ->has('bannedIps.data', 50)
        ->where('bannedIps.total', 51)
        ->where('bannedIps.data.0', ['ip' => '203.0.113.51', 'reason' => 'probe', 'banned_at' => '2026-07-01T10:00:00+02:00']));

    actingAs($this->owner)->get(route('settings.banned-ips.index', ['page' => 2]))->assertInertia(fn (Assert $page) => $page
        ->has('bannedIps.data', 1)
        ->where('bannedIps.data.0.ip', '203.0.113.1'));
});

test('a finance setting that is not sent stays as it is', function () {
    $this->member->update(['reset_date' => 15, 'count_advances_until_settled' => false]);

    actingAs($this->member)->patch(route('settings.finance.update'), ['count_advances_until_settled' => 1])->assertSessionHasNoErrors();
    expect($this->member->refresh())->reset_date->toBe(15)->count_advances_until_settled->toBeTrue();

    actingAs($this->member)->patch(route('settings.finance.update'), ['reset_date' => null])->assertSessionHasNoErrors();
    expect($this->member->refresh())->reset_date->toBeNull()->count_advances_until_settled->toBeTrue();
});
