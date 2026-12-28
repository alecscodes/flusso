<?php

use App\Models\User;
use App\Services\IpBanService;
use App\Support\TrustedProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

const FORGED_CLOUDFLARE = ['CF-Connecting-IP' => '8.8.4.4', 'CF-Ray' => 'x', 'X-Forwarded-For' => '9.9.9.9'];

beforeEach(function () {
    $this->owner = User::factory()->create();
    Route::get('/_client-ip', fn (Request $request) => $request->ip());
    Route::get('/_ban', fn (Request $request) => app(IpBanService::class)->ban($request, 'test'));
});

test('without Cloudflare its headers do not change who the visitor is', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.5'])->withHeaders(FORGED_CLOUDFLARE);
    $this->get('/_client-ip')->assertSeeText('8.8.4.4');

    TrustedProxies::setBehindCloudflare(false);
    $this->get('/_client-ip')->assertSeeText('9.9.9.9');
    $this->get('/_ban');
    expect(DB::table('banned_ips')->pluck('ip')->all())->toBe(['9.9.9.9']);
});

test('without Cloudflare its addresses are not trusted proxies', function () {
    TrustedProxies::setBehindCloudflare(false);

    $this->withServerVariables(['REMOTE_ADDR' => '104.16.0.1'])->withHeaders(FORGED_CLOUDFLARE)
        ->get('/_client-ip')->assertSeeText('104.16.0.1');
});

test('the owner turns it off and on, and sees how they came in', function () {
    actingAs($this->owner)->patch(route('settings.banned-ips.cloudflare'), ['enabled' => false])->assertInertiaFlash('toast.type', 'success');
    expect(TrustedProxies::behindCloudflare())->toBeFalse();

    actingAs($this->owner)->get(route('settings.banned-ips.index'))->assertInertia(fn (Assert $page) => $page
        ->where('access.behind_cloudflare', false)
        ->where('access.through_cloudflare', false)
        ->where('access.unknown_proxy', null));

    actingAs($this->owner)->patch(route('settings.banned-ips.cloudflare'), ['enabled' => true]);
    expect(TrustedProxies::behindCloudflare())->toBeTrue();
});

test('it cannot be turned off while visiting through Cloudflare', function () {
    actingAs($this->owner)->withServerVariables(['REMOTE_ADDR' => '10.0.1.5'])->withHeaders(FORGED_CLOUDFLARE)
        ->patch(route('settings.banned-ips.cloudflare'), ['enabled' => false])->assertInertiaFlash('toast.type', 'error');

    expect(TrustedProxies::behindCloudflare())->toBeTrue();
});

test('a proxy that is not trusted is pointed out', function () {
    actingAs($this->owner)->withServerVariables(['REMOTE_ADDR' => '9.9.9.1'])->withHeaders(['X-Forwarded-For' => '8.8.8.8'])
        ->get(route('settings.banned-ips.index'))
        ->assertInertia(fn (Assert $page) => $page->where('access.unknown_proxy', '9.9.9.1')->where('access.your_ip', '9.9.9.1'));
});

test('only the owner changes it', function () {
    actingAs(User::factory()->create())->patch(route('settings.banned-ips.cloudflare'), ['enabled' => false])->assertForbidden();
});

test('a wrong choice never bans a Cloudflare address, and the page says to turn it on', function (string $peer, string $forwarded) {
    TrustedProxies::setBehindCloudflare(false);
    $this->withServerVariables(['REMOTE_ADDR' => $peer])->withHeaders([...FORGED_CLOUDFLARE, 'X-Forwarded-For' => $forwarded]);

    $this->get('/_ban');
    expect(DB::table('banned_ips')->count())->toBe(0);

    actingAs($this->owner)->get(route('settings.banned-ips.index'))->assertInertia(fn (Assert $page) => $page
        ->where('access.through_cloudflare', true)
        ->where('access.unknown_proxy', null));
})->with(['directly' => ['104.16.0.1', '9.9.9.9'], 'through a local proxy' => ['10.0.1.5', '104.16.0.1']]);
