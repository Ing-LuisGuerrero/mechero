<?php

use App\Http\PersonalServiceCookies;
use App\Models\User;
use App\Services\PersonalServiceSessions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->employee = User::factory()->create();
});

it('allows a separate Service identity without accepting account proof for personal Service', function () {
    $actor = User::factory()->create();
    $secret = app(PersonalServiceSessions::class)->authenticateWithPassword($actor->email, 'password');
    $cookie = '__Host-mechero_personal_service';
    Route::get('_guard/service-cookie', fn (Request $request, PersonalServiceCookies $cookies) => response()->noContent()
        ->withCookie($cookies->issue($request, $secret)))->middleware('web');
    Route::get('_guard/service', fn (Request $request) => response()->json([
        'service' => $request->user()->id, 'account' => $request->user('web')->id,
    ]))->middleware(['web', 'auth:personal_service']);
    $this->post('https://localhost/login', ['email' => $this->employee->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($this->employee, 'web');
    $this->withCookie($cookie, session()->getId())
        ->get('https://localhost/_guard/service', ['Accept' => 'application/json'])->assertUnauthorized();
    $issued = $this->get('https://localhost/_guard/service-cookie')->assertCookie($cookie, $secret)->getCookie($cookie, decrypt: false);
    expect($issued->isSecure())->toBeTrue()->and($issued->isHttpOnly())->toBeTrue()->and($issued->getDomain())->toBeNull();
    $this->withUnencryptedCookie($cookie, $issued->getValue())->get('https://localhost/_guard/service')
        ->assertExactJson(['service' => $actor->id, 'account' => $this->employee->id]);
});

it('does not accept a pending login or password confirmation as web authentication', function () {
    $this->withSession(['auth.password_confirmed_at' => time(), 'login.id' => $this->employee->id])
        ->get('https://localhost/dashboard')->assertRedirectToRoute('login', ['dashboard' => 1]);
    $this->getJson('https://localhost/settings/profile')->assertUnauthorized();
    $this->assertGuest('web');
});

it('does not restore a remembered login for Dashboard or Settings', function (string $path) {
    $this->withCookie(Auth::guard('web')->getRecallerName(), $this->employee->id.'|'.$this->employee->remember_token.'|'.$this->employee->password)
        ->get('https://localhost/'.$path)->assertRedirectToRoute('login', $path === 'dashboard' ? ['dashboard' => 1] : []);
    $this->assertGuest('web');
})->with(['dashboard', 'settings/profile']);

it('requires email verification for Dashboard after Fortify login', function () {
    $user = User::factory()->unverified()->create();
    $this->post('https://localhost/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($user, 'web');
    $this->get('https://localhost/dashboard')->assertRedirectToRoute('verification.notice');
    $this->getJson('https://localhost/dashboard')->assertForbidden();
});

it('refreshes and expires both areas on the native Laravel session lifetime', function () {
    $this->post('https://localhost/login', ['email' => $this->employee->email, 'password' => 'password'])->assertRedirect();
    $this->withCookie(config('session.cookie'), session()->getId());
    $lifetime = config('session.lifetime');

    foreach (['settings/profile', 'dashboard'] as $path) {
        $this->travel($lifetime - 1)->minutes();
        session()->flush();
        Auth::forgetGuards();
        $this->get('https://localhost/'.$path)->assertOk();
    }

    $this->travel($lifetime + 1)->minutes();
    session()->flush();
    Auth::forgetGuards();
    $this->get('https://localhost/dashboard')->assertRedirectToRoute('login', ['dashboard' => 1]);
    $this->get('https://localhost/settings/profile')->assertRedirectToRoute('login');
    $this->assertGuest('web');
});

it('invalidates only the current browser on Fortify logout', function () {
    $input = ['email' => $this->employee->email, 'password' => 'password'];
    $this->post('https://localhost/login', $input)->assertRedirect();
    $phone = session()->getId();
    session()->flush();
    Auth::forgetGuards();
    $this->post('https://localhost/login', $input)->assertRedirect();
    $this->assertAuthenticatedAs($this->employee, 'web');
    $browser = session()->getId();
    $this->withCookie(config('session.cookie'), $browser)->post('https://localhost/logout')->assertRedirect();
    $this->assertGuest('web');
    expect(session()->getId())->not->toBe($browser);

    Auth::forgetGuards();
    $this->get('https://localhost/dashboard')->assertRedirectToRoute('login', ['dashboard' => 1]);
    $this->getJson('https://localhost/settings/profile')->assertUnauthorized();
    $this->assertGuest('web');
    $this->withCookie(config('session.cookie'), $phone)->get('https://localhost/dashboard')->assertOk();
    $this->assertAuthenticatedAs($this->employee, 'web');
});
