<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\EmploymentStatus;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\PersonalServiceSession;
use App\Models\User;
use App\Services\DashboardManagement;
use App\Services\EstablishmentChanges;
use App\Services\PersonalServiceSessions;
use App\Services\RoleAdministration;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->employee = User::factory()->create();
    $this->restaurant = app(CreateTeam::class)->handle($this->employee, 'Casa Verde');
    $this->branch = $this->restaurant->branches()->create(['name' => 'Centro', 'slug' => 'centro', 'is_active' => true]);
    $this->withCredentials()->withSession(['_token' => str_repeat('c', 40)])->withHeaders([
        'Origin' => 'https://localhost', 'X-CSRF-TOKEN' => str_repeat('c', 40), 'Sec-Fetch-Site' => 'same-origin',
    ]);
});

it('shows only effective active tables to an owner before and after a resource cutoff', function () {
    $branch = $this->branch;
    $branch->forceFill(['resource_period_started_at' => now()->subDay()])->save();
    $table = $branch->tables()->create(['name' => '10']);
    $table->forceFill(['applied_at' => now()->subDay(), 'is_active' => true, 'capacity' => 6])->save();
    $credential = app(PersonalServiceSessions::class)->authenticateWithPassword($this->employee->email, 'password');
    $this->withCookie('__Host-mechero_personal_service', $credential);
    $url = "https://localhost/service/{$this->restaurant->slug}/branches/$branch->id";
    $this->get($url)->assertInertia(fn ($page) => $page->where('sections', [])->missing('tables'));
    $branch->forceFill(['table_service' => true])->save();
    $table->saveCapacityDraft($branch, 8);
    $table->confirmCapacity($branch, true);
    $table->saveDraft($branch, 'Draft name', null);
    $new = $branch->tables()->make();
    $new->saveDraft($branch, '2', null);
    $branch->changeTableQueue($new, false);
    $this->get($url)->assertInertia(fn ($page) => $page->where('sections', ['Mesas'])
        ->where('tables', [['id' => $table->id, 'name' => '10', 'capacity' => 6, 'zone' => null, 'seatingVersion' => 0]]));

    $apply = fn () => app(EstablishmentChanges::class)->applyResourceCutoff($this->restaurant, $branch,
        new DashboardManagement($this->restaurant, $this->employee, true), $branch->fresh()->cutoffRevision());
    expect($apply())->toBeTrue();
    $this->get($url)->assertInertia(fn ($page) => $page->where('tables', [
        ['id' => $new->id, 'name' => '2', 'capacity' => null, 'zone' => null, 'seatingVersion' => 1],
        ['id' => $table->id, 'name' => '10', 'capacity' => 8, 'zone' => null, 'seatingVersion' => 0],
    ]));
    foreach ($branch->tables()->get() as $active) {
        $branch->saveAvailabilityDraft($active, false);
        $branch->changeTableQueue($active, false);
    }
    $this->get($url)->assertInertia(fn ($page) => $page->has('tables', 2));
    expect($apply())->toBeTrue();
    $this->get($url)->assertInertia(fn ($page) => $page->where('sections', ['Mesas'])->where('tables', [])
        ->where('hiddenTableVersions', [$table->id => 1, $new->id => 2]));
});

it('requires a separate Service sign-in even when the account and Dashboard are open', function () {
    $this->post('https://localhost/login', ['email' => $this->employee->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($this->employee, 'web');
    $this->withCookie(config('session.cookie'), session()->getId())->withHeader('X-CSRF-TOKEN', csrf_token());
    $this->get('https://localhost/dashboard')->assertOk();
    Inertia\Inertia::flushShared();
    $this->get('https://localhost/service')->assertRedirect('/service-login');
    $this->get('https://localhost/service-login')->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/service-login')->missing('auth')->missing('dashboard')->missing('currentTeam'));
    $this->get('http://localhost/service')->assertBadRequest();
    $this->postJson('https://localhost/service-auth/password', [], ['Origin' => 'https://other.test'])->assertForbidden();
    $this->postJson('https://localhost/service-auth/password', [], ['X-CSRF-TOKEN' => 'wrong'])->assertStatus(419);
});

it('keeps personal Service available after Fortify logout without restoring the account', function () {
    $this->post('https://localhost/login', ['email' => $this->employee->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($this->employee, 'web');
    $credential = app(PersonalServiceSessions::class)->authenticateWithPassword($this->employee->email, 'password');
    $this->withCookie('__Host-mechero_personal_service', $credential)->withCookie(config('session.cookie'), session()->getId())
        ->post('https://localhost/logout')->assertRedirect()->assertCookieMissing('__Host-mechero_personal_service');
    $this->assertGuest('web');
    $this->get('https://localhost/service')->assertOk()->assertInertia(fn ($page) => $page->component('auth/service-branches'));
    $this->assertGuest('web');
});

it('signs into personal Service over local HTTP while still checking the origin and page token', function () {
    $this->app['env'] = 'local';
    $this->withHeader('Origin', 'http://localhost');
    $this->get('http://localhost/service-login')->assertOk()->assertInertia(fn ($page) => $page->component('auth/service-login')->where('localHttp', true));
    $password = 'http://localhost/service-auth/password';
    $input = ['email' => $this->employee->email, 'password' => 'password'];
    $this->postJson($password, $input, ['Origin' => 'http://other.test'])->assertForbidden();
    $this->postJson($password, $input, ['X-CSRF-TOKEN' => 'wrong'])->assertStatus(419);
    $pending = $this->postJson($password, $input)->assertOk();
    $this->withCookie('mechero_personal_service_pending_local', $pending->getCookie('mechero_personal_service_pending_local')->getValue());
    $complete = $this->postJson('http://localhost/service-auth/complete', ['attempt_id' => $pending->json('attempt_id')])
        ->assertNoContent()->assertCookieExpired('mechero_personal_service_pending_local')->assertCookieMissing('__Host-mechero_personal_service');
    $this->withCookie('mechero_personal_service_local', $complete->getCookie('mechero_personal_service_local')->getValue());
    $this->get('http://localhost/service')->assertOk()->assertInertia(fn ($page) => $page->component('auth/service-branches')->where('localHttp', true));
    $this->get('https://localhost/service-login')->assertInertia(fn ($page) => $page->where('localHttp', false));
    $this->get('https://localhost/service')->assertRedirect('/service-login');
});

it('preserves only explicit area destinations in each sign-in page without sharing a return URL', function () {
    $url = "/service/{$this->restaurant->slug}/branches/{$this->branch->id}";
    $signIn = $this->get('https://localhost'.$url)->assertRedirectToRoute('service-sign-in', ['restaurant' => $this->restaurant->slug, 'branch' => $this->branch->id]);
    $this->get($signIn->headers->get('Location'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('destination', $url)->missing('restaurants')->missing('currentTeam')->missing('auth'));
    foreach (['/service-login' => '/service', '/login?dashboard=1' => '/dashboard'] as $login => $picker) {
        $this->get('https://localhost'.$login.(str_contains($login, '?') ? '&' : '?').'restaurant=//example.test&next=/other')->assertInertia(fn (AssertableInertia $page) => $page->where('destination', $picker));
        $this->get('https://localhost'.$login)->assertInertia(fn (AssertableInertia $page) => $page->where('destination', $picker));
    }
    expect(session()->has('url.intended'))->toBeFalse();
});

it('shows only eligible branches for the chosen restaurant and offers alternatives if it is unavailable', function () {
    $other = app(CreateTeam::class)->handle($this->employee, 'Casa Sur');
    $other->branches()->create(['name' => 'Sur', 'slug' => 'sur', 'is_active' => true]);
    $credential = app(PersonalServiceSessions::class)->authenticateWithPassword($this->employee->email, 'password');
    $this->withCookie('__Host-mechero_personal_service', $credential);
    $url = "https://localhost/service/restaurants/{$this->restaurant->slug}/branches";
    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->component('auth/service-branches')
        ->has('restaurants', 1)->where('restaurants.0.name', 'Casa Verde')->where('canSwitch', true)->where('unavailable', false));
    $this->branch->update(['is_active' => false]);
    $this->get($url)->assertDontSee('Casa Verde')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('restaurants', 1)->where('restaurants.0.name', 'Casa Sur')->where('unavailable', true));
});

it('asks returning employees to sign in again for their requested restaurant or branch only', function () {
    $owner = User::factory()->create();
    $restaurant = app(CreateTeam::class)->handle($owner, 'Casa Sur');
    $branch = $restaurant->branches()->create(['name' => 'Sur', 'slug' => 'sur', 'is_active' => true]);
    $member = $restaurant->memberships()->create(['user_id' => $this->employee->id]);
    $roles = app(RoleAdministration::class);
    $definition = new RoleDefinition($restaurant->id, 'Service', RoleTemplate::ServiceAccess, PermissionScope::AllBranches);
    $role = $roles->create($restaurant, $owner, $definition, $definition->revision(), (string) Str::uuid());
    $roles->assign($restaurant, $owner, $this->employee, $role);
    $login = fn () => app(PersonalServiceSessions::class)->authenticateWithPassword($this->employee->email, 'password');
    $this->withCookie('__Host-mechero_personal_service', $login());
    $picker = "https://localhost/service/restaurants/{$restaurant->slug}/branches";
    $direct = "https://localhost/service/{$restaurant->slug}/branches/{$branch->id}";
    $member->update(['status' => EmploymentStatus::Inactive]);
    $this->get($direct)->assertRedirect('/service?unavailable=1');
    $this->get($picker)->assertInertia(fn ($page) => $page->where('unavailable', true));

    $member->update(['status' => EmploymentStatus::Active]);
    $this->get($picker)->assertRedirectToRoute('service-sign-in', ['restaurant' => $restaurant->slug]);
    $this->get($direct)->assertRedirectToRoute('service-sign-in', ['restaurant' => $restaurant->slug, 'branch' => $branch->id]);
    $this->get('https://localhost/service')->assertInertia(fn ($page) => $page->has('restaurants', 1)->where('restaurants.0.name', 'Casa Verde'));
    $this->withCookie('__Host-mechero_personal_service', $login());
    $this->get($picker)->assertInertia(fn ($page) => $page->where('restaurants.0.name', 'Casa Sur'));
    $this->get($direct)->assertInertia(fn ($page) => $page->where('branch', 'Sur'));
});

it('issues the Service cookie only after configured MFA and rejects reused proof', function () {
    $this->employee->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['existing-recovery-code'])), ])->save();
    $pending = $this->postJson('https://localhost/service-auth/password', ['email' => $this->employee->email, 'password' => 'password'])
        ->assertOk()->assertJsonPath('requires_mfa', true)->assertCookieMissing('__Host-mechero_personal_service');
    $this->withCookie('__Host-mechero_personal_service_pending', $pending->getCookie('__Host-mechero_personal_service_pending')->getValue());
    $attempt = ['attempt_id' => $pending->json('attempt_id')];
    $this->postJson('https://localhost/service-auth/complete', $attempt)->assertUnprocessable();
    $this->postJson('https://localhost/service-auth/complete', [...$attempt, 'recovery_code' => 'existing-recovery-code'])
        ->assertNoContent()->assertCookie('__Host-mechero_personal_service');
    $this->assertGuest('web');
    $this->postJson('https://localhost/service-auth/complete', $attempt)->assertConflict();
});

it('limits Service to the selected restaurant and rejects stale activity when a branch closes', function () {
    $other = app(CreateTeam::class)->handle($this->employee, 'Casa Sur');
    $credential = app(PersonalServiceSessions::class)->authenticateWithPassword($this->employee->email, 'password');
    $this->withCookie('__Host-mechero_personal_service', $credential);
    $picker = $this->get('https://localhost/service')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('auth/service-branches')->has('restaurants', 1)->where('restaurants.0.branches.0.name', 'Centro')->missing('currentTeam')->missing('auth'));
    $this->withHeaders(['X-Service-Session' => $picker->inertiaProps('session'), 'X-Service-Destinations' => $picker->inertiaProps('revision')]);
    $url = "https://localhost/service/{$this->restaurant->slug}/branches/{$this->branch->id}";
    $this->get("https://localhost/service/{$other->slug}/branches/{$this->branch->id}")->assertRedirect('/service?unavailable=1');
    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->component('auth/service-branch')
        ->where('restaurant', 'Casa Verde')->where('branch', 'Centro')->where('employee', $this->employee->name)->where('sections', []));
    $this->postJson('https://localhost/service-auth/session')->assertOk();
    $expiry = PersonalServiceSession::query()->sole()->idle_expires_at;
    $this->branch->update(['is_active' => false]);
    $this->getJson('https://localhost/service-auth/session')->assertStatus(412);
    $this->postJson('https://localhost/service-auth/session')->assertStatus(412);
    expect(PersonalServiceSession::query()->sole()->idle_expires_at->equalTo($expiry))->toBeTrue();
    $this->get($url)->assertRedirect('/service?unavailable=1');
    $this->get('https://localhost/service')->assertInertia(fn (AssertableInertia $page) => $page->has('restaurants', 0));
    $this->deleteJson('https://localhost/service-auth/session', [], ['X-Service-Session' => 'stale'])->assertConflict();
    $this->deleteJson('https://localhost/service-auth/session')->assertNoContent()->assertCookieExpired('__Host-mechero_personal_service');
});
