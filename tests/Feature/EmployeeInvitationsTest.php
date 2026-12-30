<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\AccessPermission as Permission;
use App\Enums\EmploymentStatus;
use App\Enums\PermissionScope as Scope;
use App\Enums\ReactivationAction;
use App\Enums\RoleTemplate as Template;
use App\Models\EmployeeInvitation;
use App\Models\EmployeeReactivation;
use App\Models\RoleSnapshot;
use App\Models\User;
use App\Services\DatabaseClock;
use App\Services\EffectivePermissions;
use App\Services\EmployeeInvitations;
use App\Services\EmployeeReactivations;
use App\Services\PersonalServiceSessions;
use App\Services\RoleAdministration;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;

beforeEach(function () {
    $this->time = CarbonImmutable::parse('2026-12-30 23:50:00.123456', 'UTC');
    $clock = Mockery::mock(DatabaseClock::class);
    $clock->allows('now')->andReturnUsing(fn () => $this->time);
    $this->app->instance(DatabaseClock::class, $clock);
    $this->invitations = app(EmployeeInvitations::class);
    $this->roles = app(RoleAdministration::class);
    $this->permissions = app(EffectivePermissions::class);
    $this->owner = User::factory()->make();
    $this->owner->save();
    $this->recipient = User::factory()->make(['email' => 'elena@example.test']);
    $this->recipient->save();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'Casa Norte');
    $this->branch = $this->restaurant->branches()->create(['name' => 'Centro', 'slug' => 'centro', 'is_active' => false]);
    $create = function (Template $template, Scope $scope, array $ids = []) {
        $definition = new RoleDefinition($this->restaurant->id, $template->label(), $template, $scope, $ids);

        return $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    };
    $this->named = $create(Template::ServiceAccess, Scope::NamedBranches, [$this->branch->id]);
    $this->all = $create(Template::ServiceAccess, Scope::AllBranches);
    $this->personnel = $create(Template::EmployeeAdministrator, Scope::Restaurant);
    $this->delegate = function (User $actor, array $ids) {
        $revision = $this->roles->delegationList($this->restaurant, $this->owner, $actor)['revision'];
        $this->roles->setDelegationList($this->restaurant, $this->owner, $actor, $ids, $revision);
    };
    $this->admin = function (Permission $action, array $ids) {
        $actor = User::factory()->make();
        $actor->save();
        $this->restaurant->memberships()->create(['user_id' => $actor->id]);
        $role = RoleSnapshot::query()->create([
            'restaurant_id' => $this->restaurant->id, 'name' => $action->value, 'template' => Template::EmployeeAdministrator,
            'grants' => array_intersect_key($this->personnel->grants, array_flip([Permission::AccessDashboard->value, $action->value])),
            'creation_attempt' => (string) Str::uuid(), 'reviewed_revision' => hash('sha256', $action->value),
        ]);
        $this->roles->assign($this->restaurant, $this->owner, $actor, $role);
        if ($ids) {
            ($this->delegate)($actor, $ids);
        }

        return $actor;
    };
    $this->issue = fn () => $this->invitations->issue($this->restaurant, $this->owner, $this->recipient->email, $this->named->id, (string) Str::uuid());
    $this->review = fn (int $id) => $this->invitations->review($this->restaurant, $this->recipient, $id);
    $this->accept = fn (int $id, string $revision) => $this->invitations->respond($this->restaurant, $this->recipient, $id, $revision, accept: true);
});

it('reviews and accepts a custom floor grant without inferring entry or delegation', function () {
    $definition = new RoleDefinition($this->restaurant->id, 'Reader', Template::CustomService, [
        'floor:view' => ['scope' => 'all_branches', 'branches' => []],
    ]);
    $role = $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $id = $this->invitations->issue($this->restaurant, $this->owner, $this->recipient->email, $role->id, (string) Str::uuid());
    $review = ($this->review)($id);
    expect($review['role']['template'])->toBe('custom_service')->and($review['role']['grants'])->toBe(['floor:view' => ['scope' => 'all_branches', 'branches' => []]])
        ->and($review['dashboard'])->toBeFalse()->and($review['service'])->toBeFalse();
    ($this->accept)($id, $review['revision']);
    $future = $this->restaurant->branches()->create(['name' => 'Future', 'slug' => 'future']);
    expect($this->permissions->has($this->restaurant, $this->recipient, Permission::ViewFloor, $future))->toBeTrue()
        ->and($this->permissions->has($this->restaurant, $this->recipient, Permission::AccessService, $future))->toBeFalse();
});

it('rolls back the grant and notice if the invitation expires during acceptance', function () {
    $id = ($this->issue)();
    $review = ($this->review)($id);
    $this->time = $this->time->addDays(3)->subMicrosecond();
    EmployeeInvitation::updated(function () {
        $this->time = $this->time->addMicrosecond();
    });
    expect(fn () => ($this->accept)($id, $review['revision']))->toThrow(DomainException::class);
    expect(($this->review)($id)['status'])->toBe('expired');
    $this->assertDatabaseMissing('team_members', ['user_id' => $this->recipient->id]);
    $this->assertDatabaseMissing('employee_invitation_notices', ['event' => 'accepted']);
});

it('keeps independently reauthorized offers when their original inviter deletes their account', function () {
    $actor = ($this->admin)(Permission::InviteEmployees, [$this->named->id]);
    $issue = fn (string $email) => $this->invitations->issue($this->restaurant, $actor, $email, $this->named->id, (string) Str::uuid());
    $current = $issue('current@example.test');
    $other = $issue($this->recipient->email);
    $this->invitations->replaceRole($this->restaurant, $this->owner, $other, 1, $this->all->id);
    $review = $this->actingAs($actor)->get(route('profile.edit'))->inertiaProps('deletion');
    expect($review['pending'])->toBe(1);
    $this->withCookie(config('session.cookie'), session()->getId())->delete(route('profile.destroy'), $review + ['password' => 'password'])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('employee_invitations', ['id' => $current, 'status' => 'cancelled', 'authorizer_id' => null]);
    $this->assertDatabaseEmpty('role_delegations');
    $review = ($this->review)($other);
    expect($review['inviter'])->toBe('Deleted account')->and($review['authorizer'])->toBe($this->owner->name);
    expect(($this->accept)($other, $review['revision']))->toBe('accepted');
});

it('requires a fresh invitation for a new account using a deleted recipient’s email', function () {
    $id = ($this->issue)();
    $review = $this->actingAs($this->recipient)->get(route('profile.edit'))->inertiaProps('deletion');
    $this->withCookie(config('session.cookie'), session()->getId())->delete(route('profile.destroy'), $review + ['password' => 'password'])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('employee_invitations', ['id' => $id, 'status' => 'cancelled', 'email' => 'Deleted account']);
    $this->artisan('employees:deliver')->assertSuccessful();
    expect(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty();
    $this->recipient = User::factory()->create(['email' => $this->recipient->email]);
    expect(fn () => ($this->review)($id))->toThrow(AuthorizationException::class);
    $new = ($this->issue)();
    expect(($this->accept)($new, ($this->review)($new)['revision']))->toBe('accepted');
});

it('prunes delivery records before an untouched invitation expires from history and never reissues a retired attempt', function () {
    $attempt = (string) Str::uuid();
    $issue = fn () => $this->invitations->issue($this->restaurant, $this->owner, $this->recipient->email, $this->named->id, $attempt);
    $id = $issue();
    $this->time = $this->time->addDays(30)->subMicrosecond();
    $this->artisan('employees:prune')->assertSuccessful();
    $this->assertDatabaseCount('employee_invitation_notices', 1);
    $this->time = $this->time->addMicrosecond();
    $this->artisan('employees:prune')->assertSuccessful();
    $this->assertDatabaseEmpty('employee_invitation_notices');
    $this->assertDatabaseHas('employee_invitations', ['id' => $id]);
    $this->time = $this->time->addDays(3);
    $this->artisan('employees:prune')->assertSuccessful();
    expect($issue)->toThrow(DomainException::class);
    $this->assertDatabaseEmpty('employee_invitations');
    $this->assertDatabaseEmpty('employee_invitation_notices');
});

it('keeps accepted employment and current grants after erasing the offer and its delivery history', function () {
    $id = ($this->issue)();
    ($this->accept)($id, ($this->review)($id)['revision']);
    $this->time = $this->time->addDays(30);
    $this->artisan('employees:prune')->assertSuccessful();
    $this->assertDatabaseEmpty('employee_invitations');
    $this->assertDatabaseEmpty('employee_invitation_notices');
    expect($this->permissions->roles($this->restaurant, $this->recipient)->modelKeys())->toBe([$this->named->id]);
});

describe('reactivation', function () {
    beforeEach(function () {
        $this->member = $this->restaurant->memberships()->create(['user_id' => $this->recipient->id]);
        $this->roles->assign($this->restaurant, $this->owner, $this->recipient, $this->all);
        $this->roles->assign($this->restaurant, $this->owner, $this->recipient, $this->personnel);
        ($this->delegate)($this->recipient, [$this->all->id]);
        $this->member->update(['status' => EmploymentStatus::Inactive]);
        $this->manage = route('reactivation.edit', [$this->restaurant, $this->member->id]);
        $this->dashboardAs($this->owner, $this->restaurant);
        $this->change = function (string $action, ?array $roles = null) {
            $page = $this->get($this->manage)->assertOk();

            return $this->post($this->manage, ['action' => $action, 'revision' => $page->inertiaProps('revision'), 'attempt' => $page->inertiaProps('attempt')] + ($roles === null ? [] : ['roles' => $roles]));
        };
        $this->send = function () {
            ($this->change)('send', [$this->named->id])->assertSessionHasNoErrors();
            $offer = EmployeeReactivation::where('membership_id', $this->member->id)->sole();
            $this->url = route('reactivation-response.show', $offer->id);

            return $this->freshAccountAs($this->recipient)->get($this->url)->assertOk()->inertiaProps('revision');
        };
    });

    it('hides reactivation independently of termination and checks the owner before lookup or validation', function () {
        $employees = route('employees', $this->restaurant);
        $this->restaurant->memberships()->create(['user_id' => User::factory()->create()->id, 'status' => EmploymentStatus::Terminated]);
        $this->get($employees)->assertInertia(fn ($page) => $page->where('reactivationTargets', [$this->member->id]));
        Gate::before(fn (User $user, string $ability) => $ability === 'manageEmployeeReactivations' ? false : null);

        $this->get($employees)->assertInertia(fn ($page) => $page->where('reactivationTargets', [])->where('canManageEmployment', true));
        $this->get(route('reactivation.edit', [$this->restaurant, 0]))->assertForbidden();
        $this->post($this->manage)->assertForbidden();
        $this->get(route('termination.review', [$this->restaurant, $this->member->id]))->assertOk();
    });

    it('rejects a reviewed proposal outside Dashboard after :dataset', function (string $change) {
        $successor = User::factory()->create();
        $this->restaurant->members()->attach($successor);
        $this->actingAs($this->recipient);
        $reactivations = app(EmployeeReactivations::class);
        $review = $reactivations->prepare($this->restaurant, $this->owner, $this->member->id);
        match ($change) {
            'ownership' => $this->restaurant->fresh()->update(['owner_id' => $successor->id]),
            'employment' => $this->permissions->activeEmployment($this->restaurant, $this->owner)->update(['status' => EmploymentStatus::Inactive]),
            'withdrawal' => $this->restaurant->fresh()->update(['withdrawn_at' => $this->time]),
            'policy' => Gate::before(fn (User $user, string $ability) => $user->is($this->owner) && $ability === 'manageEmployeeReactivations' ? false : null),
        };

        expect(fn () => $reactivations->prepare($this->restaurant, $this->owner, $this->member->id))->toThrow(AuthorizationException::class);
        expect(fn () => $reactivations->manage($this->restaurant, $this->owner, $this->member->id, ReactivationAction::Send,
            $review['revision'], $review['attempt'], [$this->named->id]))->toThrow(AuthorizationException::class);
        $this->assertDatabaseEmpty('employee_reactivations');
        $this->assertDatabaseEmpty('reactivation_notices');
    })->with(['ownership transfer' => 'ownership', 'owner suspension' => 'employment', 'restaurant withdrawal' => 'withdrawal', 'policy denial' => 'policy']);

    it('rejects a suspended owner even with an active membership for another account or restaurant', function () {
        ($this->send)();
        $other = app(CreateTeam::class)->handle($this->owner, 'Casa Sur');
        $colleague = $this->restaurant->memberships()->create(['user_id' => User::factory()->create()->id, 'status' => EmploymentStatus::Active]);
        // Keep the request pending so the listing must check the owner's employment itself.
        $this->restaurant->memberships()->where('user_id', $this->owner->id)->update(['status' => EmploymentStatus::Inactive]);

        expect($this->owner->can('manageEmployeeReactivations', [$this->restaurant, $other->memberships()->sole()]))->toBeFalse()
            ->and($this->owner->can('manageEmployeeReactivations', [$this->restaurant, $colleague]))->toBeFalse()
            ->and(app(EmployeeReactivations::class)->pendingFor($this->recipient))->toBe([]);
    });

    it('hides a pending request linked to another inactive employee at the same restaurant', function () {
        ($this->send)();
        $other = $this->restaurant->memberships()->create(['user_id' => User::factory()->create()->id, 'status' => EmploymentStatus::Inactive]);
        EmployeeReactivation::sole()->forceFill(['membership_id' => $other->id])->save();

        $this->get(route('teams.index'))->assertInertia(fn ($page) => $page->where('reactivations', []));
        $this->get($this->url)->assertInertia(fn ($page) => $page->where('status', 'cancelled')->missing('roles'));
    });

    it('hides a pending request when the recipient is already active', function () {
        ($this->send)();
        $this->member->update(['status' => EmploymentStatus::Active]);

        expect(EmployeeReactivation::sole()->status)->toBe('pending');
        $this->get(route('teams.index'))->assertInertia(fn ($page) => $page->where('reactivations', []));
        $this->get($this->url)->assertInertia(fn ($page) => $page->where('status', 'cancelled')->missing('roles'));
    });

    it('lists links without extra queries per restaurant and rechecks the owner for delivery and acceptance', function () {
        $south = app(CreateTeam::class)->handle($this->owner, 'Casa Sur');
        $member = $south->memberships()->create(['user_id' => $this->recipient->id, 'status' => EmploymentStatus::Inactive]);
        $definition = new RoleDefinition($south->id, 'Service', Template::ServiceAccess, Scope::AllBranches);
        $role = $this->roles->create($south, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
        $reactivations = app(EmployeeReactivations::class);
        $review = $reactivations->prepare($south, $this->owner, $member->id);
        $reactivations->manage($south, $this->owner, $member->id, ReactivationAction::Send, $review['revision'], $review['attempt'], [$role->id]);
        $southId = EmployeeReactivation::sole()->id;
        $queriesFor = function (array $expected) use ($reactivations) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $links = $reactivations->pendingFor($this->recipient);
            DB::disableQueryLog();
            expect($links)->toBe($expected);

            return count(DB::getQueryLog());
        };
        $southLink = ['id' => $southId, 'name' => 'Casa Sur'];
        $single = $queriesFor([$southLink]);
        $this->time = $this->time->addHour();
        $revision = ($this->send)();
        $northId = EmployeeReactivation::where('restaurant_id', $this->restaurant->id)->sole()->id;

        $both = [$southLink, ['id' => $northId, 'name' => 'Casa Norte']];
        expect($queriesFor($both))->toBe($single);
        $this->get(route('teams.index'))->assertInertia(fn ($page) => $page->where('reactivations', $both));
        Gate::before(fn (User $user, string $ability, array $arguments) => $user->is($this->owner)
            && $ability === 'manageEmployeeReactivations' && $arguments[0]->is($this->restaurant) ? false : null);

        $this->get(route('teams.index'))->assertInertia(fn ($page) => $page->where('reactivations', [$southLink]));
        $this->get($this->url)->assertInertia(fn ($page) => $page->where('status', 'cancelled')->missing('roles'));
        $this->artisan('employees:deliver')->assertSuccessful();
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        expect($messages)->toHaveCount(1)->and($messages->sole()->getOriginalMessage()->getTextBody())->toContain(route('reactivation-response.show', $southId));
        $this->post($this->url, ['decision' => 'accept', 'revision' => $revision])->assertRedirect($this->url);
        expect($this->member->fresh()->status)->toBe(EmploymentStatus::Inactive);
        $this->assertDatabaseMissing('reactivation_notices', ['event' => 'accepted']);
    });

    it('enforces the recipient policy on links, decisions and delivery without using the signed-in owner', function () {
        $revision = ($this->send)();
        $offer = EmployeeReactivation::sole();
        $reactivations = app(EmployeeReactivations::class);
        $this->actingAs($this->owner);
        expect($this->recipient->can('accessAsRecipient', $offer))->toBeTrue()
            ->and($this->owner->can('accessAsRecipient', $offer))->toBeFalse()
            ->and($reactivations->review($this->recipient, $offer->id)['status'])->toBe('pending');
        Gate::before(fn (User $user, string $ability) => $user->is($this->recipient) && $ability === 'accessAsRecipient' ? false : null);

        expect(fn () => $reactivations->review($this->recipient, $offer->id))->toThrow(AuthorizationException::class)
            ->and(fn () => $reactivations->respond($this->recipient, $offer->id, $revision, true))->toThrow(AuthorizationException::class);
        $this->freshAccountAs($this->recipient)->get(route('teams.index'))->assertInertia(fn ($page) => $page->where('reactivations', []));
        $this->get($this->url)->assertForbidden();
        $this->post($this->url, ['decision' => 'decline', 'revision' => $revision])->assertForbidden();
        $this->artisan('employees:deliver')->assertSuccessful();
        expect(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty()
            ->and($offer->fresh()->status)->toBe('pending')->and($this->member->fresh()->status)->toBe(EmploymentStatus::Inactive);
        $this->assertDatabaseCount('reactivation_notices', 1);
    });

    it('withholds the employee’s response if the owner loses permission before delivery', function () {
        $revision = ($this->send)();
        $this->actingAs($this->owner);
        app(EmployeeReactivations::class)->respond($this->recipient, EmployeeReactivation::sole()->id, $revision, accept: false);
        $this->assertDatabaseHas('reactivation_notices', ['event' => 'declined']);
        Gate::before(fn (User $user, string $ability) => $user->is($this->owner) && $ability === 'manageEmployeeReactivations' ? false : null);

        $this->artisan('employees:deliver')->assertSuccessful();
        expect(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty();
    });

    it('queues one notice per resend attempt and refuses to reuse it for a new request', function () {
        ($this->change)('send', [$this->named->id])->assertSessionHasNoErrors();
        $page = $this->get($this->manage)->assertOk();
        $resend = ['action' => 'resend', 'revision' => $page->inertiaProps('revision'), 'attempt' => $page->inertiaProps('attempt')];
        $this->post($this->manage, $resend)->assertRedirect($this->manage)->assertSessionHasNoErrors();
        $this->post($this->manage, $resend)->assertRedirect($this->manage)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('reactivation_notices', ['event' => 'resend', 'attempt' => $resend['attempt']]);
        $this->assertDatabaseCount('reactivation_notices', 2);

        ($this->change)('cancel')->assertSessionHasNoErrors();
        $revision = $this->get($this->manage)->assertOk()->inertiaProps('revision');
        $this->post($this->manage, ['action' => 'send', 'roles' => [$this->named->id], 'revision' => $revision, 'attempt' => $resend['attempt']])->assertConflict();
        expect(EmployeeReactivation::sole()->status)->toBe('cancelled');
        $this->assertDatabaseCount('reactivation_notices', 2);
    });

    it('rolls back a reactivation that reaches the exact deadline during the write', function () {
        $revision = ($this->send)();
        $this->time = $this->time->addDays(3)->subMicrosecond();
        $this->freshAccountAs($this->recipient);
        EmployeeReactivation::updated(function () {
            $this->time = $this->time->addMicrosecond();
        });
        $this->post($this->url, ['decision' => 'accept', 'revision' => $revision])->assertSessionHasErrors('decision');
        expect($this->member->refresh()->status)->toBe(EmploymentStatus::Inactive);
        $this->assertDatabaseMissing('reactivation_notices', ['event' => 'accepted']);
        $this->assertDatabaseMissing('role_assignments', ['membership_id' => $this->member->id, 'role_snapshot_id' => $this->named->id]);
    });

    it('erases old reactivation details without clearing inactive employment or the previous assignments', function () {
        ($this->send)();
        $this->time = $this->time->addMonths(18);
        $this->artisan('employees:prune')->assertSuccessful();
        $this->assertDatabaseEmpty('employee_reactivations');
        $this->assertDatabaseEmpty('reactivation_notices');
        expect($this->member->fresh()->status)->toBe(EmploymentStatus::Inactive);
        $this->assertDatabaseCount('role_assignments', 2);
    });

    it('requires a fresh Service sign-in after accepting reactivation without ending access elsewhere', function () {
        $this->branch->update(['is_active' => true]);
        $other = app(CreateTeam::class)->handle($this->recipient, 'Other restaurant');
        $otherBranch = $other->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
        $service = app(PersonalServiceSessions::class);
        $login = fn () => $service->authenticateWithPassword($this->recipient->email, 'password');
        $whileInactive = $login();
        $response = ['decision' => 'accept', 'revision' => ($this->send)()];
        $this->post($this->url, $response)->assertSessionHasNoErrors();

        expect($service->destinations($whileInactive))->toBe([[
            'name' => $other->name, 'slug' => $other->slug, 'branches' => [$otherBranch->only('id', 'name')],
        ]])->and($service->withAccess($other, $otherBranch, $whileInactive, fn ($actor) => $actor->id))->toBe($this->recipient->id);
        $enter = fn ($session) => $service->withAccess($this->restaurant, $this->branch, $session, fn ($actor) => $actor->id);
        expect(fn () => $enter($whileInactive))->toThrow(AuthorizationException::class);

        $fresh = $login();
        $this->post($this->url, $response)->assertRedirect($this->url);
        expect($enter($fresh))->toBe($this->recipient->id);
    });

    it('hides an old decline from both parties without reviving the original send form', function () {
        $original = $this->get($this->manage);
        $revision = ($this->send)();
        $this->time = $this->time->addDay();
        $this->freshAccountAs($this->recipient)->post($this->url, ['decision' => 'decline', 'revision' => $revision])->assertSessionHasNoErrors();
        $this->time = $this->time->addDays(30)->subMicrosecond();
        $this->freshAccountAs($this->recipient)->get($this->url)->assertInertia(fn ($page) => $page->where('status', 'declined'));
        $this->time = $this->time->addMicrosecond();
        $this->get($this->url)->assertNotFound();
        $this->post($this->url, ['decision' => 'accept', 'revision' => $revision])->assertNotFound();
        $this->dashboardAs($this->owner, $this->restaurant)->get($this->manage)->assertInertia(fn ($page) => $page->where('status', null));
        $this->post($this->manage, ['action' => 'send', 'roles' => [$this->named->id], 'revision' => $original->inertiaProps('revision'),
            'attempt' => $original->inertiaProps('attempt')])->assertSessionHasErrors('request');
        ($this->change)('send', [$this->named->id])->assertSessionHasNoErrors();
        expect($this->member->refresh()->status)->toBe(EmploymentStatus::Inactive);
        $this->assertDatabaseCount('employee_reactivations', 2);
    });

    it('restores only reviewed roles once and clears delegation even for returning administrators', function () {
        $this->get($this->manage)->assertInertia(fn ($page) => $page->where('previous', [$this->all->id, $this->personnel->id])->where('pending', null));
        $old = ($this->send)();
        $deadline = $this->time->addDays(3);
        $this->time = $this->time->addDays(2);
        $this->dashboardAs($this->owner, $this->restaurant);
        ($this->change)('resend')->assertSessionHasNoErrors();
        ($this->change)('replace', [$this->personnel->id, $this->named->id])->assertSessionHasNoErrors();
        expect(EmployeeReactivation::sole()->expires_at->equalTo($deadline))->toBeTrue();
        $this->freshAccountAs($this->recipient)->post($this->url, ['decision' => 'accept', 'revision' => $old])->assertSessionHasErrors('decision');
        expect($this->member->refresh()->status)->toBe(EmploymentStatus::Inactive);
        $this->recipient->forceFill(['email' => 'changed@example.test', 'email_verified_at' => now()])->save();
        $this->artisan('employees:deliver')->assertSuccessful();
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        expect($messages)->toHaveCount(2);
        foreach ($messages as $sent) {
            expect($sent->getOriginalMessage()->getTo()[0]->getAddress())->toBe('changed@example.test')
                ->and($sent->getOriginalMessage()->getTextBody())->toContain($this->personnel->name, $deadline->format('Y-m-d H:i:s.u'));
        }
        $this->time = $deadline->subMicrosecond();
        $data = ['decision' => 'accept', 'revision' => $this->freshAccountAs($this->recipient)->get($this->url)->inertiaProps('revision')];
        $this->post($this->url, $data)->assertSessionHasNoErrors();
        expect($this->member->refresh()->status)->toBe(EmploymentStatus::Active)
            ->and($this->permissions->roles($this->restaurant, $this->recipient)->modelKeys())->toEqualCanonicalizing([$this->named->id, $this->personnel->id]);
        $this->assertDatabaseMissing('role_delegations', ['membership_id' => $this->member->id]);
        $this->roles->remove($this->restaurant, $this->owner, $this->recipient, $this->named);
        $this->post($this->url, $data)->assertRedirect($this->url);
        expect($this->permissions->roles($this->restaurant, $this->recipient)->modelKeys())->toBe([$this->personnel->id]);
        $this->artisan('employees:deliver')->assertSuccessful();
        expect($messages)->toHaveCount(3)->and($messages->last()->getOriginalMessage()->getTo()[0]->getAddress())->toBe($this->owner->email);
    });

    it('rejects empty, duplicate and foreign role selections and denies personnel administrators', function () {
        $other = app(CreateTeam::class)->handle($this->owner, 'Other');
        $definition = new RoleDefinition($other->id, 'Other', Template::ServiceAccess, Scope::AllBranches, []);
        $foreign = $this->roles->create($other, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
        foreach ([[], [$this->all->id, $this->all->id], [$foreign->id]] as $ids) {
            ($this->change)('send', $ids)->assertSessionHasErrors();
        }
        $admin = ($this->admin)(Permission::InviteEmployees, [$this->named->id]);
        $this->dashboardAs($admin, $this->restaurant)->get($this->manage)->assertForbidden();
        $this->post($this->manage)->assertForbidden();
        $this->assertDatabaseCount('employee_reactivations', 0);
    });

    it('keeps a request bound to the verified employee and blocks closed scopes until corrected', function () {
        $revision = ($this->send)();
        $data = ['decision' => 'accept', 'revision' => $revision];
        $this->freshAccountAs($this->owner)->post($this->url, $data)->assertNotFound();
        $stale = $this->recipient->fresh();
        $this->recipient->forceFill(['email_verified_at' => null])->save();
        $this->freshAccountAs($this->recipient)->post($this->url, $data)->assertRedirect(route('verification.notice'));
        $offer = EmployeeReactivation::sole();
        $reactivations = app(EmployeeReactivations::class);
        expect($this->recipient->can('accessAsRecipient', $offer))->toBeFalse()
            ->and($reactivations->pendingFor($stale))->toBe([])
            ->and(fn () => $reactivations->review($stale, $offer->id))->toThrow(AuthorizationException::class)
            ->and(fn () => $reactivations->respond($stale, $offer->id, $revision, true))->toThrow(AuthorizationException::class);
        $this->recipient->markEmailAsVerified();
        $deadline = EmployeeReactivation::sole()->expires_at;
        $this->time = $this->time->addMinute();
        $this->dashboardAs($this->owner, $this->restaurant)->closeBranch($this->restaurant, $this->branch);
        $this->freshAccountAs($this->recipient)->post($this->url, $data)->assertSessionHasErrors('decision');
        $this->dashboardAs($this->owner, $this->restaurant)->reopenBranch($this->restaurant, $this->branch);
        $this->get($this->manage)->assertInertia(fn ($page) => $page->where('pending.needs_replacement', true));
        ($this->change)('resend')->assertSessionHasErrors('roles');
        $this->freshAccountAs($this->recipient)->post($this->url, $data)->assertSessionHasErrors('decision');
        expect($offer->fresh()->status)->toBe('pending')
            ->and($reactivations->pendingFor($this->recipient))->toBe([['id' => $offer->id, 'name' => 'Casa Norte']]);
        $this->dashboardAs($this->owner, $this->restaurant);
        ($this->change)('replace', [$this->all->id])->assertSessionHasNoErrors();
        expect(EmployeeReactivation::sole()->expires_at)->toEqual($deadline);
        $this->freshAccountAs($this->recipient);
        $this->post($this->url, ['decision' => 'accept', 'revision' => $this->get($this->url)->inertiaProps('revision')])->assertSessionHasNoErrors();
        expect($this->permissions->roles($this->restaurant, $this->recipient)->modelKeys())->toBe([$this->all->id]);
    });

    it('requires a new termination review when the pending reactivation changes roles', function () {
        ($this->change)('send', [$this->named->id])->assertSessionHasNoErrors();
        $url = route('termination.review', [$this->restaurant, $this->member->id]);
        $review = $this->get($url)->assertInertia(fn ($page) => $page->where('employee.reactivation', true))->inertiaProps('employee');
        $confirmation = ['confirmed' => true, 'password' => 'password'];

        ($this->change)('replace', [$this->all->id])->assertSessionHasNoErrors();
        $this->post($url, $review + $confirmation)->assertSessionHasErrors('employment');
        expect($this->member->refresh()->status)->toBe(EmploymentStatus::Inactive)
            ->and(EmployeeReactivation::sole()->status)->toBe('pending');
        $this->assertDatabaseEmpty('employment_changes');

        $this->post($url, $this->get($url)->inertiaProps('employee') + $confirmation)->assertSessionHasNoErrors();
        expect($this->member->refresh()->status)->toBe(EmploymentStatus::Terminated)
            ->and(EmployeeReactivation::sole()->status)->toBe('cancelled');
    });

    it('prevents stale acceptance after :dataset', function (string $reason, string $expected) {
        $revision = ($this->send)();
        if ($reason === 'termination') {
            $this->dashboardAs($this->owner, $this->restaurant);
            $url = route('termination.review', [$this->restaurant, $this->member->id]);
            $this->post($url, $this->get($url)->inertiaProps('employee') + ['password' => 'password', 'confirmed' => true])->assertSessionHasNoErrors();
        } elseif ($reason === 'departure') {
            $url = route('teams.leave', $this->restaurant);
            $review = $this->get($url)->assertInertia(fn ($page) => $page->where('employee.reactivation', true))->inertiaProps('employee');
            $this->withCookie(config('session.cookie'), session()->getId());
            $this->delete($url, $review + ['password' => 'password', 'confirmed' => true])->assertSessionHasNoErrors();
        } elseif ($reason === 'expiry') {
            $this->time = $this->time->addDays(3);
        } elseif ($reason === 'decline') {
            $this->post($this->url, ['decision' => 'decline', 'revision' => $revision])->assertSessionHasNoErrors();
        } elseif ($reason === 'owner suspension') {
            $owner = $this->permissions->activeEmployment($this->restaurant, $this->owner);
            $owner->update(['status' => EmploymentStatus::Inactive]);
            $owner->update(['status' => EmploymentStatus::Active]);
        } else {
            $this->dashboardAs($this->owner, $this->restaurant);
            ($this->change)('cancel')->assertSessionHasNoErrors();
        }
        if (in_array($reason, ['termination', 'expiry', 'cancellation'])) {
            $this->freshAccountAs($this->recipient);
        }
        $this->post($this->url, ['decision' => 'accept', 'revision' => $revision])->assertRedirect($this->url);
        $this->get($this->url)->assertInertia(fn ($page) => $page->where('status', $expected)->missing('roles'));
        $this->get(route('teams.index'))->assertInertia(fn ($page) => $page->where('reactivations', []));
        expect($this->member->refresh()->status)->toBe(in_array($reason, ['termination', 'departure']) ? EmploymentStatus::Terminated : EmploymentStatus::Inactive);
        if ($reason === 'expiry') {
            $this->dashboardAs($this->owner, $this->restaurant);
            ($this->change)('send', [$this->named->id])->assertSessionHasNoErrors();
            expect(EmployeeReactivation::where('status', 'pending')->sole()->expires_at->equalTo($this->time->addDays(3)))->toBeTrue();
        }
    })->with([['termination', 'cancelled'], ['departure', 'cancelled'], ['expiry', 'expired'], ['decline', 'declined'], ['owner suspension', 'cancelled'], ['cancellation', 'cancelled']]);
});

it('stops showing a :dataset invitation exactly thirty days after it ends', function (string $status) {
    $id = ($this->issue)();
    $revision = ($this->review)($id)['revision'];
    $this->time = $this->time->addDay();
    match ($status) {
        'accepted' => ($this->accept)($id, $revision),
        'declined' => $this->invitations->respond($this->restaurant, $this->recipient, $id, $revision, false),
        'cancelled' => $this->restaurant->update(['withdrawn_at' => $this->time]),
        'expired' => $this->time = $this->time->addDays(2),
    };
    $this->time = $this->time->addDays(30)->subMicrosecond();
    expect($this->invitations->directory($this->restaurant, $this->owner)[0]['status'])->toBe($status)
        ->and(($this->review)($id))->toBe(['status' => $status]);
    $this->time = $this->time->addMicrosecond();
    expect($this->invitations->directory($this->restaurant, $this->owner))->toBeEmpty()
        ->and(fn () => $this->invitations->cancel($this->restaurant, $this->owner, $id, 1))->toThrow(ModelNotFoundException::class);
    $this->actingAs($this->recipient)->get(route('offers.show', $id))->assertNotFound();
    expect($this->permissions->activeEmployment($this->restaurant, $this->recipient) !== null)->toBe($status === 'accepted');
})->with(['accepted', 'declined', 'cancelled', 'expired']);

it('allows a new invitation after an unseen expiry without exposing the old invitation again', function () {
    $old = ($this->issue)();
    $this->time = $this->time->addDays(33);
    expect($this->invitations->directory($this->restaurant, $this->owner))->toBeEmpty();
    $new = ($this->issue)();
    expect(array_column($this->invitations->directory($this->restaurant, $this->owner), 'id'))->toBe([$new])
        ->and(fn () => ($this->review)($old))->toThrow(ModelNotFoundException::class);
});

it('emails the current offer and original deadline once per issuance or explicit resend', function () {
    $messages = Mail::mailer()->getSymfonyTransport()->messages();
    $id = ($this->issue)();
    $this->time = $this->time->addDays(2);
    $this->invitations->replaceRole($this->restaurant, $this->owner, $id, 1, $this->all->id);
    expect($messages)->toBeEmpty();
    $this->artisan('employees:deliver')->assertSuccessful();
    expect($messages)->toHaveCount(1);
    $attempt = (string) Str::uuid();
    foreach ([1, 2] as $submission) {
        $this->invitations->resend($this->restaurant, $this->owner, $id, 2, $attempt);
        $this->artisan('employees:deliver')->assertSuccessful();
    }
    expect($messages)->toHaveCount(2);
    foreach ($messages as $sent) {
        $email = $sent->getOriginalMessage();
        expect($email->getTo())->toHaveCount(1)->and($email->getTo()[0]->getAddress())->toBe('elena@example.test')
            ->and($email->getTextBody())->toContain('Casa Norte', "Service access #{$this->all->id}", '2027-01-02 23:50:00.123456 UTC', route('offers.show', $id))
            ->not->toContain($attempt, ($this->review)($id)['revision'], $this->owner->email);
    }
});

it('sends only the employee name and outcome once to the current verified owner', function (bool $accept, string $status) {
    $id = ($this->issue)();
    $revision = ($this->review)($id)['revision'];
    $this->invitations->respond($this->restaurant, $this->recipient, $id, $revision, $accept);
    $newOwner = User::factory()->create();
    $this->restaurant->memberships()->create(['user_id' => $newOwner->id]);
    $this->restaurant->update(['owner_id' => $newOwner->id]);
    $this->artisan('employees:deliver')->assertSuccessful();
    $this->invitations->respond($this->restaurant, $this->recipient, $id, $revision, $accept);
    $this->artisan('employees:deliver')->assertSuccessful();
    $email = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($email->getTo())->toHaveCount(1)->and($email->getTo()[0]->getAddress())->toBe($newOwner->email)
        ->and($email->getTextBody())->toBe("{$this->recipient->name} {$status} the invitation.");
})->with([[true, 'accepted'], [false, 'declined']]);

it('suppresses undeliverable invitations without changing their stored state', function (string $reason) {
    $id = ($this->issue)();
    match ($reason) {
        'expired' => $this->time = $this->time->addDays(3),
        'cancelled' => $this->invitations->cancel($this->restaurant, $this->owner, $id, 1),
        'closed branch' => DB::table('branches')->where('id', $this->branch->id)->update(['closed_at' => now()]),
        'employed' => $this->restaurant->memberships()->create(['user_id' => $this->recipient->id]),
        'lost authority' => $this->restaurant->memberships()->update(['status' => 'inactive']),
    };
    $before = EmployeeInvitation::find($id)->status;
    $this->artisan('employees:deliver')->assertSuccessful();
    expect(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty()
        ->and(EmployeeInvitation::find($id)->status)->toBe($before);
})->with(['expired', 'cancelled', 'closed branch', 'employed', 'lost authority']);

it('rechecks the owner after delivery fails and never replays acceptance', function () {
    $id = ($this->issue)();
    ($this->accept)($id, ($this->review)($id)['revision']);
    $calls = 0;
    Event::listen(MessageSending::class, function () use (&$calls) {
        if (++$calls === 1) {
            throw new TransportException('Private provider diagnostic');
        }
    });
    $this->artisan('employees:deliver')->doesntExpectOutputToContain('Private provider diagnostic')->assertFailed();
    expect(EmployeeInvitation::find($id)->status)->toBe('accepted');
    $this->roles->remove($this->restaurant, $this->owner, $this->recipient, $this->named);
    $this->artisan('employees:deliver')->assertSuccessful();
    expect($calls)->toBe(1);
    $this->owner->update(['email' => 'updated@example.test']);
    $this->time = $this->time->addMinutes(5);
    $this->artisan('employees:deliver')->assertSuccessful();
    $email = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($email->getTo()[0]->getAddress())->toBe('updated@example.test');
    $this->assertDatabaseCount('role_assignments', 0);
});

it('never forwards an outcome to an unverified or inactive owner or after the delivery window', function (string $reason) {
    $id = ($this->issue)();
    ($this->accept)($id, ($this->review)($id)['revision']);
    match ($reason) {
        'unverified' => $this->owner->forceFill(['email_verified_at' => null])->save(),
        'inactive' => $this->restaurant->memberships()->where('user_id', $this->owner->id)->update(['status' => 'inactive']),
        'too late' => $this->time = $this->time->addDays(30),
    };
    $this->artisan('employees:deliver')->assertSuccessful();
    expect(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty();
})->with(['unverified', 'inactive', 'too late']);

it('stops retrying after three failed sends without extending the offer', function () {
    $id = ($this->issue)();
    $deadline = EmployeeInvitation::find($id)->expires_at;
    Event::listen(MessageSending::class, fn () => false);
    foreach ([0, 5, 60] as $delay) {
        $this->time = $this->time->addMinutes($delay);
        $this->artisan('employees:deliver')->assertFailed();
    }
    $this->time = $this->time->addDay();
    $this->artisan('employees:deliver')->assertSuccessful();
    expect(EmployeeInvitation::find($id)->expires_at->equalTo($deadline))->toBeTrue();
});

it('suppresses a retry when the invitation was cancelled after an uncertain delivery', function () {
    $id = ($this->issue)();
    $messages = Mail::mailer()->getSymfonyTransport()->messages();
    Event::listen(MessageSent::class, fn () => throw new TransportException('Lost acknowledgment'));
    $this->artisan('employees:deliver')->assertFailed();
    expect($messages)->toHaveCount(1);
    $this->assertDatabaseHas('employee_invitation_notices', ['attempts' => 1, 'deliver_at' => $this->time->addMinutes(5)->format('Y-m-d H:i:s.u')]);

    $this->invitations->cancel($this->restaurant, $this->owner, $id, 1);
    $this->time = $this->time->addMinutes(5);
    $this->artisan('employees:deliver')->assertSuccessful();
    expect($messages)->toHaveCount(1);
    $this->assertDatabaseHas('employee_invitation_notices', ['invitation_id' => $id, 'deliver_at' => null]);
    $this->assertDatabaseHas('employee_invitations', ['id' => $id, 'status' => 'cancelled']);
    $this->assertDatabaseEmpty('role_assignments');
});

it('rejects unsafe employee mail configuration before using an attempt when given :dataset', function (array $settings) {
    ($this->issue)();
    config($settings);
    Event::listen(MessageSending::class, fn () => throw new LogicException('Delivery must not start.'));
    $this->artisan('employees:deliver')->doesntExpectOutputToContain('private-setting')
        ->doesntExpectOutputToContain($this->recipient->email)->assertFailed();
    $this->assertDatabaseHas('employee_invitation_notices', ['attempts' => 0]);
})->with([
    'a log transport' => [['mail.default' => 'log']],
    'a failover transport' => [['mail.default' => 'failover']],
    'a round-robin transport' => [['mail.default' => 'roundrobin']],
    'an unknown mailer' => [['mail.default' => 'private-setting']],
    'an invalid SMTP scheme' => [['mail.default' => 'smtp', 'mail.mailers.smtp.scheme' => 'private-setting']],
    'an invalid sender' => [['mail.from.address' => 'private-setting']],
    'a missing mailer-specific sender' => [['mail.mailers.array.from' => []]],
    'a recipient override' => [['mail.to' => ['address' => 'private-setting@example.test']]],
    'a mailer-specific override' => [['mail.mailers.array.to' => ['address' => 'private-setting@example.test']]],
]);

it('holds delivery until account links use HTTPS and keeps the original offer deadline', function () {
    $id = ($this->issue)();
    $deadline = EmployeeInvitation::find($id)->expires_at;
    config(['mail.default' => 'smtp', 'mail.from.address' => 'sender@example.test']);
    $messages = [];
    Event::listen(MessageSending::class, function (MessageSending $event) use (&$messages) {
        $messages[] = $event->message;

        return false; // Stop before making any network connection.
    });
    URL::forceScheme('http');
    $this->artisan('employees:deliver')->expectsOutputToContain('HTTPS')->assertFailed();
    $this->assertDatabaseHas('employee_invitation_notices', ['attempts' => 0]);
    expect($messages)->toBeEmpty();

    $this->time = $this->time->addDay();
    URL::forceScheme('https');
    $this->artisan('employees:deliver')->expectsOutputToContain('could not be sent')->assertFailed();
    expect($messages)->toHaveCount(1)
        ->and($messages[0]->getTextBody())->toContain('https://', route('offers.show', $id))
        ->and($messages[0]->getFrom()[0]->getAddress())->toBe('sender@example.test')
        ->and(EmployeeInvitation::find($id)->expires_at->equalTo($deadline))->toBeTrue();
});

it('shows the latest role when a recipient signs in from an older invitation email', function () {
    $id = ($this->issue)();
    $url = route('offers.show', $id);
    $this->get($url)->assertRedirectToRoute('login');
    $this->invitations->replaceRole($this->restaurant, $this->owner, $id, 1, $this->all->id);
    $this->post(route('login.store'), ['email' => $this->recipient->email, 'password' => 'password'])->assertRedirect($url);
    $this->get($url)->assertInertia(fn ($page) => $page->where('offer.status', 'pending')->where('offer.role.id', $this->all->id));
    expect($this->recipient->teams()->exists())->toBeFalse();
});

it('returns a new recipient to the invitation after email verification without accepting it', function () {
    Notification::fake();
    $email = 'new@example.test';
    $id = $this->invitations->issue($this->restaurant, $this->owner, $email, $this->named->id, (string) Str::uuid());
    $url = route('offers.show', $id);
    $this->get($url)->assertRedirectToRoute('login');
    $this->get(route('register'))->assertOk();
    $this->post(route('register.store'), [
        'name' => 'New recipient', 'email' => $email, 'password' => 'password', 'password_confirmation' => 'password',
    ])->assertRedirect($url);
    $this->get($url)->assertRedirectToRoute('verification.notice');
    $user = User::whereEmail($email)->firstOrFail();
    $verification = Notification::sent($user, VerifyEmail::class)->sole()->toMail($user)->actionUrl;
    $this->get($verification)->assertRedirect($url);
    $this->get($url)->assertInertia(fn ($page) => $page->component('settings/employment-offer')
        ->where('id', $id)->where('offer.status', 'pending')->where('offer.role.grants.service:access.branches.0.name', 'Centro'));
    expect($user->teams()->exists())->toBeFalse();
});

it('requires the invited verified personal account to review or answer an invitation', function () {
    $id = ($this->issue)();
    $url = route('offers.show', $id);
    $answer = ['decision' => 'accept', 'revision' => ($this->review)($id)['revision']];
    $this->get($url)->assertRedirect(route('login'));
    $this->post($url, $answer)->assertRedirect(route('login'));
    $this->actingAs($this->owner)->get(route('teams.index'))->assertInertia(fn ($page) => $page->has('employmentOffers', 0));
    $this->get($url)->assertNotFound();
    $this->post($url, $answer)->assertNotFound();
    $this->recipient->forceFill(['email_verified_at' => null])->save();
    $this->freshAccountAs($this->recipient)->get($url)->assertRedirect(route('verification.notice'));
    $this->post($url, $answer)->assertRedirect(route('verification.notice'));
    expect(EmployeeInvitation::find($id)->status)->toBe('pending');
});

it('lists invitations only for the current verified email when the request holds a stale account', function () {
    $old = ($this->issue)();
    $new = $this->invitations->issue($this->restaurant, $this->owner, 'new@example.test', $this->all->id, (string) Str::uuid());
    $account = $this->recipient->fresh();
    $account->forceFill(['email' => 'new@example.test', 'email_verified_at' => null])->save();

    expect($this->invitations->pendingFor($this->recipient))->toBe([]);
    $account->markEmailAsVerified();
    expect($this->invitations->pendingFor($this->recipient))->toBe([['id' => $new, 'name' => 'Casa Norte']]);
    $this->assertDatabaseHas('employee_invitations', ['id' => $old, 'status' => 'pending']);
});

it('keeps other invitations visible when the inviter loses permission in one restaurant', function () {
    $south = app(CreateTeam::class)->handle($this->owner, 'Casa Sur');
    $definition = new RoleDefinition($south->id, 'Service', Template::ServiceAccess, Scope::AllBranches);
    $role = $this->roles->create($south, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $southId = $this->invitations->issue($south, $this->owner, $this->recipient->email, $role->id, (string) Str::uuid());
    $this->time = $this->time->addHour();
    $northId = ($this->issue)();

    expect($this->invitations->pendingFor($this->recipient))->toBe([
        ['id' => $southId, 'name' => 'Casa Sur'],
        ['id' => $northId, 'name' => 'Casa Norte'],
    ]);
    Gate::before(fn (User $user, string $ability, array $arguments) => $user->is($this->owner)
        && $ability === 'inviteEmployees' && $arguments[0]->is($south) ? false : null);

    expect($this->invitations->pendingFor($this->recipient))->toBe([['id' => $northId, 'name' => 'Casa Norte']]);
});

it('keeps completed offers private when a different account verifies the same email', function () {
    $id = ($this->issue)();
    $revision = ($this->review)($id)['revision'];
    $this->invitations->respond($this->restaurant, $this->recipient, $id, $revision, false);
    $email = $this->recipient->email;
    $this->recipient->update(['email' => 'changed@example.test']);
    $other = User::factory()->create(['email' => $email]);

    $url = route('offers.show', $id);
    $this->actingAs($other)->get($url)->assertForbidden();
    expect(fn () => $this->invitations->respond($this->restaurant, $other, $id, $revision, true))->toThrow(AuthorizationException::class);
    $this->time = $this->time->addDays(30);
    $this->get($url)->assertNotFound();
});

it('checks the recipient policy for account links, reviews and decisions independently of the signed-in owner', function () {
    $id = ($this->issue)();
    $this->actingAs($this->owner);
    $revision = ($this->review)($id)['revision'];
    Gate::before(fn (User $user, string $ability) => $user->is($this->recipient) && $ability === 'accessAsRecipient' ? false : null);

    expect(fn () => ($this->review)($id))->toThrow(AuthorizationException::class)
        ->and(fn () => ($this->accept)($id, $revision))->toThrow(AuthorizationException::class)
        ->and($this->invitations->directory($this->restaurant, $this->owner)[0]['status'])->toBe('pending');
    $this->freshAccountAs($this->recipient)->get(route('teams.index'))->assertInertia(fn ($page) => $page->where('employmentOffers', []));
    $this->get(route('offers.show', $id))->assertForbidden();
    $this->post(route('offers.respond', $id), ['decision' => 'decline', 'revision' => $revision])->assertForbidden();
    $this->assertDatabaseHas('employee_invitations', ['id' => $id, 'status' => 'pending']);
    $this->assertDatabaseMissing('team_members', ['user_id' => $this->recipient->id]);
});

it('requires a fresh review after replacement and applies only the explicitly accepted role once', function () {
    $id = ($this->issue)();
    $url = route('offers.show', $id);
    $this->actingAs($this->recipient)->get(route('teams.index'))->assertInertia(fn ($page) => $page
        ->where('employmentOffers', [['id' => $id, 'name' => 'Casa Norte']]));
    $review = $this->get($url)->assertInertia(fn ($page) => $page->component('settings/employment-offer')
        ->where('offer.role.grants.service:access.branches.0.name', 'Centro'));
    $this->from($url)->post($url, ['revision' => $review->inertiaProps('offer.revision')])->assertSessionHasErrors('decision');
    $this->invitations->replaceRole($this->restaurant, $this->owner, $id, 1, $this->all->id);
    $this->post($url, ['decision' => 'accept', 'revision' => $review->inertiaProps('offer.revision')])->assertRedirect($url)->assertSessionHasErrors('decision');
    expect($this->restaurant->memberships()->where('user_id', $this->recipient->id)->exists())->toBeFalse();
    $answer = ['decision' => 'accept', 'revision' => $this->get($url)->inertiaProps('offer.revision')];
    $this->post($url, $answer)->assertRedirect($url);
    $this->post($url, $answer)->assertRedirect($url);
    $this->get($url)->assertInertia(fn ($page) => $page->where('offer.status', 'accepted')->missing('offer.role'));
    expect(DB::table('role_assignments')->pluck('role_snapshot_id')->all())->toBe([$this->all->id]);
});

it('removes declined and expired offers from settings without creating employment', function (string $status) {
    $id = ($this->issue)();
    $url = route('offers.show', $id);
    $revision = $this->actingAs($this->recipient)->get($url)->inertiaProps('offer.revision');
    if ($status === 'expired') {
        $this->time = $this->time->addDays(3);
        $this->freshAccountAs($this->recipient)->get(route('teams.index'))->assertInertia(fn ($page) => $page->has('employmentOffers', 0));
    } else {
        $this->post($url, ['decision' => 'decline', 'revision' => $revision])->assertRedirect($url);
    }
    $this->post($url, ['decision' => 'accept', 'revision' => $revision])->assertRedirect($url);
    $this->get($url)->assertInertia(fn ($page) => $page->where('offer.status', $status)->missing('offer.revision'));
    $this->get(route('teams.index'))->assertInertia(fn ($page) => $page->has('employmentOffers', 0));
    expect($this->restaurant->memberships()->where('user_id', $this->recipient->id)->exists())->toBeFalse();
})->with(['declined', 'expired']);

it('shows only delegated choices to an inviter without revealing the invitation directory', function () {
    $id = ($this->issue)();
    $issuer = ($this->admin)(Permission::InviteEmployees, []);
    $url = route('employee-invitations.index', $this->restaurant);
    $this->dashboardAs($issuer, $this->restaurant)->get($url)->assertOk()->assertInertia(fn ($page) => $page
        ->where('offers', null)->where('issueRoles', [])->where('choices', []));

    ($this->delegate)($issuer, [$this->all->id, $this->personnel->id]);
    $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertDontSee($this->recipient->email)->assertInertia(fn ($page) => $page->component('employee-invitations')
        ->missing('auth')->missing('teams')->where('offers', null)->where('manageRoles', null)
        ->where('issueRoles', [$this->all->id])->has('choices', 1)->where('choices.0.grants.service:access.scope', 'all_branches'));
    $data = ['email' => 'guest@example.test', 'role' => $this->all->id, 'attempt' => (string) Str::uuid()];
    $this->post($url, ['role' => $this->named->id] + $data)->assertForbidden();
    $this->post($url, $data)->assertRedirect($url)->assertSessionHasNoErrors();
    $this->delete("$url/$id", ['revision' => 1])->assertForbidden();
    $this->assertDatabaseCount('employee_invitations', 2);
});

it('denies invitation reads and changes without Dashboard entry even with invitation grants and delegation', function () {
    $id = ($this->issue)();
    $team = $this->restaurant;
    $actor = User::factory()->create();
    $team->memberships()->create(['user_id' => $actor->id]);
    $role = RoleSnapshot::query()->create([
        'restaurant_id' => $team->id, 'name' => 'Personnel without entry', 'template' => Template::EmployeeAdministrator,
        'grants' => array_diff_key($this->personnel->grants, [Permission::AccessDashboard->value => true]),
        'creation_attempt' => (string) Str::uuid(), 'reviewed_revision' => str_repeat('0', 64),
    ]);
    $this->roles->assign($team, $this->owner, $actor, $role);
    ($this->delegate)($actor, [$this->named->id]);

    expect(fn () => $this->roles->reviewInvitations($team, $actor))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->invitations->directory($team, $actor))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->invitations->issue($team, $actor, 'guest@example.test', $this->named->id, (string) Str::uuid()))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->invitations->cancel($team, $actor, $id, 1))->toThrow(AuthorizationException::class);
    $this->assertDatabaseHas('employee_invitations', ['id' => $id, 'status' => 'pending']);
    $this->assertDatabaseCount('employee_invitation_notices', 1);
});

it('hides history independently of creation and removes both invitation links when the policies deny access', function () {
    ($this->issue)();
    $team = $this->restaurant;
    $url = route('employee-invitations.index', $team);
    Gate::before(fn (User $user, string $ability) => $ability === 'viewInvitations' ? false : null);

    $this->dashboardAs($this->owner, $team)->get($url)->assertOk()->assertDontSee($this->recipient->email)
        ->assertInertia(fn ($page) => $page->where('offers', null)->where('manageRoles', null)->has('issueRoles', 3));
    expect(fn () => $this->invitations->directory($team, $this->owner))->toThrow(AuthorizationException::class);

    Gate::before(fn (User $user, string $ability) => $ability === 'inviteEmployees' ? false : null);
    $this->get(route('employees', $team))->assertInertia(fn ($page) => $page->where('canInvite', false)->where('dashboard.invitations', false));
    $this->get($url)->assertForbidden();
    expect(fn () => $this->roles->reviewInvitations($team, $this->owner))->toThrow(AuthorizationException::class);
});

it('checks administration before validating Dashboard input or looking up the invitation', function () {
    $id = ($this->issue)();
    $team = $this->restaurant;
    $url = route('employee-invitations.index', $team);
    Gate::before(fn (User $user, string $ability) => $ability === 'administerInvitations' ? false : null);

    $this->dashboardAs($this->owner, $team)->get($url)->assertInertia(fn ($page) => $page
        ->where('offers.0.id', $id)->where('manageRoles', null)->has('issueRoles', 3));
    $this->put("$url/0")->assertForbidden();
    $this->post("$url/0/resend")->assertForbidden();
    $this->delete("$url/0")->assertForbidden();
    expect(fn () => $this->invitations->cancel($team, $this->owner, $id, 1))->toThrow(AuthorizationException::class);
    $this->assertDatabaseHas('employee_invitations', ['id' => $id, 'status' => 'pending']);
});

it('checks the acting administrator for each role but allows cancellation when no role is authorized', function () {
    $id = ($this->issue)();
    $team = $this->restaurant;
    $admin = ($this->admin)(Permission::AdministerInvitations, [$this->named->id, $this->all->id]);
    $this->roles->assign($team, $this->owner, $admin, $this->personnel);
    Gate::before(fn (User $user, string $ability, array $arguments) => $user->is($admin) && $ability === 'administerInvitations' && isset($arguments[1]) ? false : null);

    $this->dashboardAs($admin, $team)->get(route('employee-invitations.index', $team))->assertInertia(fn ($page) => $page
        ->where('offers.0.status', 'pending')->where('manageRoles', [])->where('issueRoles', [$this->named->id, $this->all->id])->has('choices', 2));
    $this->actingAs($this->owner);
    expect(fn () => $this->invitations->resend($team, $admin, $id, 1, (string) Str::uuid()))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->invitations->replaceRole($team, $admin, $id, 1, $this->all->id))->toThrow(AuthorizationException::class)
        ->and($this->invitations->cancel($team, $admin, $id, 1))->toBe('cancelled');
    $this->assertDatabaseCount('employee_invitation_notices', 1);
});

it('keeps invitation viewing independent from issuing, resending and cancelling in Dashboard', function () {
    $id = ($this->issue)();
    $viewer = ($this->admin)(Permission::ViewInvitations, []);
    $url = route('employee-invitations.index', $this->restaurant);
    $this->dashboardAs($viewer, $this->restaurant)->get($url)->assertInertia(fn ($page) => $page->where('offers.0.email', $this->recipient->email)
        ->where('issueRoles', null)->where('manageRoles', null)->where('choices', [])->missing('offers.0.authorizer_id'));
    $this->post($url)->assertForbidden();
    $this->post($url, ['email' => 'another@example.test', 'role' => $this->named->id, 'attempt' => (string) Str::uuid()])->assertForbidden();
    $this->post("$url/$id/resend", ['revision' => 1, 'attempt' => (string) Str::uuid()])->assertForbidden();
    $this->delete("$url/$id", ['revision' => 1])->assertForbidden();
    $admin = ($this->admin)(Permission::AdministerInvitations, [$this->all->id]);
    $this->dashboardAs($admin, $this->restaurant)->get($url)->assertForbidden();
    $this->put("$url/$id", ['revision' => 1, 'role' => $this->all->id])->assertRedirectToRoute('dashboard', $this->restaurant);
    $this->assertDatabaseHas('employee_invitations', ['id' => $id, 'authorizer_id' => $admin->id, 'revision' => 2]);
});

it('rejects stale Dashboard actions after role replacement, a session change or restaurant withdrawal', function () {
    $id = ($this->issue)();
    $url = route('employee-invitations.index', $this->restaurant);
    $binding = $this->dashboardAs($this->owner, $this->restaurant)->get($url)->inertiaProps('dashboard.binding');
    $this->put("$url/$id", ['revision' => 1, 'role' => $this->all->id])->assertRedirect($url)->assertSessionHasNoErrors();
    $this->delete("$url/$id", ['revision' => 1])->assertSessionHasErrors('invitation');
    $this->dashboardAs($this->owner, $this->restaurant)->withHeader('X-Dashboard-Context', $binding)->delete("$url/$id", ['revision' => 2])->assertForbidden();
    $this->assertDatabaseHas('employee_invitations', ['id' => $id, 'status' => 'pending']);
    $this->restaurant->update(['withdrawn_at' => now()]);
    $this->dashboardAs($this->owner, $this->restaurant)->get($url)->assertInertia(fn ($page) => $page->where('offers.0.status', 'cancelled')
        ->where('issueRoles', null)->where('manageRoles', null));
    $this->post("$url/$id/resend", ['revision' => 2, 'attempt' => (string) Str::uuid()])->assertForbidden();
    $this->assertDatabaseCount('employee_invitation_notices', 1);
});

it('keeps the exact three-day deadline after resend and replacement', function (int $offset, string $expected) {
    $id = ($this->issue)();
    $original = ($this->review)($id);
    expect($original['expires_at']->toISOString())->toBe('2027-01-02T23:50:00.123456Z')
        ->and($original['role']['grants']['service:access']['branches'][0]['name'])->toBe('Centro')
        ->and($original['service'])->toBeTrue()->and($original['dashboard'])->toBeFalse();
    $this->time = $this->time->addDays(2);
    $this->invitations->replaceRole($this->restaurant, $this->owner, $id, 1, $this->all->id);
    $attempt = (string) Str::uuid();
    foreach ([1, 2] as $retry) {
        $this->invitations->resend($this->restaurant, $this->owner, $id, 2, $attempt);
    }
    $current = ($this->review)($id);
    expect($current['expires_at']->equalTo($original['expires_at']))->toBeTrue()
        ->and(fn () => ($this->accept)($id, $original['revision']))->toThrow(DomainException::class);
    $this->assertDatabaseCount('employee_invitation_notices', 2);
    $this->assertDatabaseCount('role_assignments', 0);
    $this->time = $this->time->addDay()->addMicroseconds($offset);
    expect(($this->accept)($id, $current['revision']))->toBe($expected);
    if ($expected === 'expired') {
        expect(($this->issue)())->not->toBe($id);
        $this->assertDatabaseCount('role_assignments', 0);
    } else {
        expect($this->permissions->roles($this->restaurant, $this->recipient)->modelKeys())->toBe([$this->all->id]);
    }
})->with([[-1, 'accepted'], [0, 'expired'], [1, 'expired']]);

it('requires the exact currently verified account without consuming a mismatched invitation', function () {
    $attempt = (string) Str::uuid();
    $issue = fn () => $this->invitations->issue($this->restaurant, $this->owner, 'ELENA@example.test', $this->named->id, $attempt);
    $id = $issue();
    $review = ($this->review)($id);
    expect($issue())->toBe($id)->and($this->issue)->toThrow(DomainException::class)
        ->and(fn () => $this->invitations->review($this->restaurant, $this->owner, $id))->toThrow(AuthorizationException::class);
    $this->recipient->forceFill(['email_verified_at' => null])->save();
    expect(fn () => ($this->accept)($id, $review['revision']))->toThrow(AuthorizationException::class);
    $this->recipient->forceFill(['email_verified_at' => now(), 'email' => 'elena+other@example.test'])->save();
    expect(fn () => ($this->accept)($id, $review['revision']))->toThrow(AuthorizationException::class);
    $this->recipient->update(['email' => 'elena@example.test']);
    $this->assertDatabaseCount('employee_invitation_notices', 1);
    $this->assertDatabaseCount('team_members', 1);
    expect(($this->accept)($id, $review['revision']))->toBe('accepted');
    $this->roles->remove($this->restaurant, $this->owner, $this->recipient, $this->named);
    expect(($this->accept)($id, $review['revision']))->toBe('accepted');
    $this->assertDatabaseCount('role_assignments', 0);
    $this->assertDatabaseCount('employee_invitation_notices', 2);
    $this->assertDatabaseHas('employee_invitation_notices', ['event' => 'accepted', 'recipient_id' => $this->owner->id]);
});

it('requires a fresh :dataset review when another authorizer replaces a pending offer', function (string $action, EmploymentStatus $status) {
    $issuer = ($this->admin)(Permission::InviteEmployees, [$this->named->id]);
    $issue = fn ($email) => $this->invitations->issue($this->restaurant, $issuer, $email, $this->named->id, (string) Str::uuid());
    $original = $issue($this->recipient->email);
    $replaced = $issue('other@example.test');
    $membership = $this->permissions->activeEmployment($this->restaurant, $issuer);
    $url = route($action.'.review', [$this->restaurant, $membership->id]);
    $confirmation = ['confirmed' => true, 'password' => 'password'];
    $review = $this->dashboardAs($this->owner, $this->restaurant)->get($url)->inertiaProps('employee');
    expect($review['pending'])->toBe(2);
    $this->invitations->replaceRole($this->restaurant, $this->owner, $replaced, 1, $this->all->id);
    $this->post($url, $review + $confirmation)->assertSessionHasErrors('employment');
    expect($membership->refresh()->status)->toBe(EmploymentStatus::Active);
    $review = $this->get($url)->inertiaProps('employee');
    expect($review['pending'])->toBe(1);
    $this->invitations->resend($this->restaurant, $this->owner, $original, 1, (string) Str::uuid());
    $this->post($url, $review + $confirmation)->assertRedirect(route('employees', $this->restaurant));
    expect($membership->refresh()->status)->toBe($status)
        ->and(EmployeeInvitation::find($original)->status)->toBe('cancelled')
        ->and(EmployeeInvitation::find($replaced)->status)->toBe('pending');
    $this->assertDatabaseMissing('role_delegations', ['membership_id' => $membership->id]);
})->with([['deactivation', EmploymentStatus::Inactive], ['termination', EmploymentStatus::Terminated]]);

it('transfers authority on replacement but never on resend and cancels only the affected offers', function () {
    $issuer = ($this->admin)(Permission::InviteEmployees, [$this->named->id, $this->personnel->id]);
    $editor = ($this->admin)(Permission::AdministerInvitations, [$this->all->id]);
    $issue = fn ($role) => $this->invitations->issue($this->restaurant, $issuer, $this->recipient->email, $role->id, (string) Str::uuid());
    expect(fn () => $issue($this->all))->toThrow(AuthorizationException::class)
        ->and(fn () => $issue($this->personnel))->toThrow(AuthorizationException::class);
    $id = $issue($this->named);
    $other = $this->invitations->issue($this->restaurant, $issuer, 'other@example.test', $this->named->id, (string) Str::uuid());
    $this->invitations->replaceRole($this->restaurant, $editor, $id, 1, $this->all->id);
    $this->invitations->resend($this->restaurant, $this->owner, $id, 2, (string) Str::uuid());
    ($this->delegate)($issuer, []);
    $review = ($this->review)($id);
    expect($review['inviter'])->toBe($issuer->name)->and($review['authorizer'])->toBe($editor->name)
        ->and(EmployeeInvitation::find($other)->status)->toBe('cancelled');
    ($this->delegate)($editor, []);
    ($this->delegate)($editor, [$this->all->id]);
    expect(($this->accept)($id, $review['revision']))->toBe('cancelled');
});

it('rechecks the stored authorizer’s :dataset policy for role selection, delivery and acceptance', function (Permission $action, string $ability) {
    $team = $this->restaurant;
    $actor = ($this->admin)($action, [$this->named->id, $this->all->id]);
    $this->actingAs($this->owner);
    $attempt = (string) Str::uuid();
    $issue = fn () => $this->invitations->issue($team, $actor, $this->recipient->email, $this->named->id, $attempt);
    if ($action === Permission::InviteEmployees) {
        $id = $issue();
    } else {
        $id = $this->invitations->issue($team, $this->owner, $this->recipient->email, $this->all->id, $attempt);
        $this->invitations->replaceRole($team, $actor, $id, 1, $this->named->id);
    }
    $revision = ($this->review)($id)['revision'];
    expect($this->invitations->pendingFor($this->recipient))->toBe([['id' => $id, 'name' => 'Casa Norte']]);
    Gate::before(fn (User $user, string $check, array $arguments) => $user->is($actor) && $check === $ability
        && ($arguments[1] ?? null)?->is($this->named) ? false : null);

    expect($this->roles->invitationRoleChoices($team, $actor, $action))->toBe([$this->all->id])
        ->and($this->invitations->directory($team, $this->owner)[0]['status'])->toBe('cancelled')
        ->and($this->invitations->pendingFor($this->recipient))->toBe([]);
    if ($action === Permission::InviteEmployees) {
        expect($issue)->toThrow(AuthorizationException::class);
    }
    $this->artisan('employees:deliver')->assertSuccessful();
    expect(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty()
        ->and(EmployeeInvitation::findOrFail($id)->status)->toBe('pending')
        ->and(($this->accept)($id, $revision))->toBe('cancelled');
    $this->assertDatabaseMissing('team_members', ['user_id' => $this->recipient->id]);
})->with([
    'initial invitation' => [Permission::InviteEmployees, 'inviteEmployees'],
    'replacement' => [Permission::AdministerInvitations, 'administerInvitations'],
]);

it('allows cancellation without delegation but denies resend and view-only administration', function () {
    $id = ($this->issue)();
    $viewer = ($this->admin)(Permission::ViewInvitations, []);
    $admin = ($this->admin)(Permission::AdministerInvitations, []);
    $directory = $this->invitations->directory($this->restaurant, $viewer);
    expect($directory[0]['email'])->toBe($this->recipient->email)
        ->and($directory[0]['status'])->toBe('pending')
        ->and($directory[0]['needsReplacement'])->toBeFalse()
        ->and(fn () => $this->invitations->directory($this->restaurant, $admin))->toThrow(AuthorizationException::class);
    expect(fn () => $this->invitations->cancel($this->restaurant, $viewer, $id, 1))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->invitations->resend($this->restaurant, $admin, $id, 1, (string) Str::uuid()))->toThrow(AuthorizationException::class)
        ->and($this->invitations->cancel($this->restaurant, $admin, $id, 1))->toBe('cancelled');
    $this->assertDatabaseCount('employee_invitation_notices', 1);
});

it('honors a previously reviewed all-branches offer without allowing Service at a closed branch', function () {
    $other = $this->restaurant->branches()->where('slug', 'main')->sole();
    $other->update(['is_active' => true]);
    $this->branch->update(['is_active' => true]);
    $id = $this->invitations->issue($this->restaurant, $this->owner, $this->recipient->email, $this->all->id, (string) Str::uuid());
    $review = ($this->review)($id);
    $this->dashboardAs($this->owner, $this->restaurant)->closeBranch($this->restaurant, $this->branch);
    expect(($this->accept)($id, $review['revision']))->toBe('accepted')
        ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->recipient, $other))->toBeTrue()
        ->and($this->permissions->hasAvailableServiceAccess($this->restaurant, $this->recipient, $this->branch))->toBeFalse();
});

it('requires a corrected offer after closure and a fresh review even after switching back', function () {
    $other = $this->restaurant->branches()->where('slug', 'main')->sole();
    $other->update(['is_active' => true]);
    $definition = new RoleDefinition($this->restaurant->id, 'Floor', Template::ServiceAccess, Scope::NamedBranches, [$other->id, $this->branch->id]);
    $mixed = $this->roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
    $id = $this->invitations->issue($this->restaurant, $this->owner, $this->recipient->email, $mixed->id, (string) Str::uuid());
    $deadline = EmployeeInvitation::sole()->expires_at;
    $original = ($this->review)($id);
    $this->invitations->replaceRole($this->restaurant, $this->owner, $id, 1, $this->all->id);
    $this->invitations->replaceRole($this->restaurant, $this->owner, $id, 2, $mixed->id);
    expect(fn () => ($this->accept)($id, $original['revision']))->toThrow(DomainException::class);
    $this->time = $this->time->addDay();
    $this->dashboardAs($this->owner, $this->restaurant)->closeBranch($this->restaurant, $this->branch);
    $review = ($this->review)($id);
    expect($review['selectable'])->toBeFalse()
        ->and($this->invitations->pendingFor($this->recipient))->toBe([['id' => $id, 'name' => 'Casa Norte']])
        ->and(fn () => ($this->accept)($id, $review['revision']))->toThrow(DomainException::class);
    $this->reopenBranch($this->restaurant, $this->branch);
    expect(($this->review)($id)['selectable'])->toBeFalse()
        ->and($this->invitations->pendingFor($this->recipient))->toBe([['id' => $id, 'name' => 'Casa Norte']])
        ->and(fn () => ($this->accept)($id, $review['revision']))->toThrow(DomainException::class)
        ->and(fn () => $this->invitations->resend($this->restaurant, $this->owner, $id, 3, (string) Str::uuid()))->toThrow(DomainException::class)
        ->and($this->invitations->canSendOffer($this->restaurant, EmployeeInvitation::sole()))->toBeFalse();
    $this->assertDatabaseMissing('team_members', ['user_id' => $this->recipient->id]);
    expect($this->invitations->directory($this->restaurant, $this->owner)[0]['needsReplacement'])->toBeTrue();
    $this->invitations->replaceRole($this->restaurant, $this->owner, $id, 3, $this->all->id);
    expect(EmployeeInvitation::sole()->expires_at)->toEqual($deadline)
        ->and($this->invitations->directory($this->restaurant, $this->owner)[0]['needsReplacement'])->toBeFalse()
        ->and(fn () => ($this->accept)($id, $review['revision']))->toThrow(DomainException::class);
    expect(($this->accept)($id, ($this->review)($id)['revision']))->toBe('accepted');
});

it('never revives an offer after the authorizer loses authority or the restaurant withdraws', function (string $loss) {
    $actor = ($this->admin)(Permission::InviteEmployees, [$this->named->id]);
    $id = $this->invitations->issue($this->restaurant, $actor, $this->recipient->email, $this->named->id, (string) Str::uuid());
    $review = ($this->review)($id);
    if ($loss === 'withdrawal') {
        $this->restaurant->update(['withdrawn_at' => now()]);
        $this->restaurant->update(['withdrawn_at' => null]);
    } elseif ($loss === 'employment') {
        $membership = $this->permissions->activeEmployment($this->restaurant, $actor);
        $membership->update(['status' => EmploymentStatus::Inactive]);
        $membership->update(['status' => EmploymentStatus::Active]);
    } else {
        $role = $this->permissions->roles($this->restaurant, $actor)->sole();
        $this->roles->remove($this->restaurant, $this->owner, $actor, $role);
        $this->roles->assign($this->restaurant, $this->owner, $actor, $role);
        ($this->delegate)($actor, [$this->named->id]);
    }
    expect(($this->accept)($id, $review['revision']))->toBe('cancelled');
})->with(['withdrawal', 'employment', 'role']);

it('blocks active and inactive employment and returns a terminated employee with only the new role', function () {
    $membership = $this->restaurant->memberships()->create(['user_id' => $this->recipient->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->recipient, $this->personnel);
    ($this->delegate)($this->recipient, [$this->all->id]);
    expect($this->issue)->toThrow(DomainException::class);
    $membership->update(['status' => EmploymentStatus::Inactive]);
    expect($this->issue)->toThrow(DomainException::class);
    $membership->update(['status' => EmploymentStatus::Terminated]);
    $id = ($this->issue)();
    expect(($this->accept)($id, ($this->review)($id)['revision']))->toBe('accepted')
        ->and($this->permissions->roles($this->restaurant, $this->recipient)->modelKeys())->toBe([$this->named->id]);
    $this->assertDatabaseCount('role_delegations', 0);
    $this->assertDatabaseCount('team_members', 2);
});

it('keeps pre-return Service sessions out of current and future branches after rehire', function () {
    $this->branch->update(['is_active' => true]);
    $member = $this->restaurant->memberships()->create(['user_id' => $this->recipient->id]);
    $this->roles->assign($this->restaurant, $this->owner, $this->recipient, $this->all);
    $service = app(PersonalServiceSessions::class);
    $login = fn () => $service->authenticateWithPassword($this->recipient->email, 'password');
    $beforeTermination = $login();
    $member->update(['status' => EmploymentStatus::Terminated]);
    $whileTerminated = $login();
    $id = $this->invitations->issue($this->restaurant, $this->owner, $this->recipient->email, $this->all->id, (string) Str::uuid());
    expect(($this->accept)($id, ($this->review)($id)['revision']))->toBe('accepted');

    $fresh = $login();
    $newBranch = $this->restaurant->branches()->create(['name' => 'East', 'slug' => 'east', 'is_active' => true]);
    foreach ([$this->branch, $newBranch] as $branch) {
        $enter = fn ($session) => $service->withAccess($this->restaurant, $branch, $session, fn ($actor) => $actor->id);
        expect(fn () => $enter($beforeTermination))->toThrow(AuthorizationException::class)
            ->and(fn () => $enter($whileTerminated))->toThrow(AuthorizationException::class)
            ->and($enter($fresh))->toBe($this->recipient->id);
    }
    expect($service->destinations($beforeTermination))->toBeEmpty()
        ->and($service->destinations($whileTerminated))->toBeEmpty()
        ->and($service->destinations($fresh)[0]['branches'])->toBe([$this->branch->only('id', 'name'), $newBranch->only('id', 'name')]);
});

it('keeps a decline final and rejects a response in a different restaurant', function () {
    $id = ($this->issue)();
    $other = app(CreateTeam::class)->handle($this->owner, 'Other');
    $review = ($this->review)($id);
    expect(fn () => $this->invitations->respond($other, $this->recipient, $id, $review['revision'], true))->toThrow(ModelNotFoundException::class)
        ->and($this->invitations->respond($this->restaurant, $this->recipient, $id, $review['revision'], false))->toBe('declined')
        ->and(($this->accept)($id, $review['revision']))->toBe('declined')
        ->and(($this->issue)())->not->toBe($id);
    $this->assertDatabaseCount('role_assignments', 0);
    expect(DB::table('employee_invitation_notices')->where('event', 'declined')->count())->toBe(1);
});
