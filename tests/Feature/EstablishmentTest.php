<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\BranchState;
use App\Enums\EmploymentStatus;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\ProductAreaAssignment;
use App\Models\User;
use App\Services\EffectivePermissions;
use App\Services\RoleAdministration;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->restaurant = app(CreateTeam::class)->handle($this->owner, 'La Parrilla', 'parrilla', 'centro');
    $this->first = $this->restaurant->branches()->sole();
    $this->url = route('establishment.index', $this->restaurant);
    $this->dashboardAs($this->owner, $this->restaurant)->from($this->url);
    $this->review = fn () => ['revision' => $this->get($this->url)->assertOk()->inertiaProps('revision')];
});

it('accepts unpriced drafts but requires a confirmed currency even for zero', function () {
    $draft = ['name' => 'Water', 'currency' => 'MXN'];
    $this->post('/parrilla/products', $draft + ['price' => '0'])->assertSessionHasErrors('price');
    $this->post('/parrilla/products', $draft + ['price' => null])->assertSessionHasNoErrors();
    $product = $this->restaurant->products()->sole();
    expect($product->currency)->toBeNull();
    $this->put("/parrilla/products/$product->id", $draft + ['price' => 0])->assertSessionHasErrors('price');
    $this->put("$this->url/region", ($this->review)() + ['country' => null, 'currency' => 'MXN'])->assertSessionHasNoErrors();
    $this->put("/parrilla/products/$product->id", $draft + ['price' => 0])->assertSessionHasNoErrors();
    expect($product->fresh()->price)->toBe('0.00');
    $this->put("$this->url/region", ($this->review)() + ['country' => null, 'currency' => 'USD'])->assertSessionHasErrors('currency');
    expect($this->restaurant->fresh()->currency)->toBe('MXN');
});

it('preserves the precision of :dataset through publication and protects the live currency after clearing the draft price', function (string $currency, string $input, string $expected, string $invalid) {
    $this->first->update(['is_active' => true]);
    $review = ($this->review)();
    $region = ['country' => 'MX', 'currency' => $currency, 'language' => 'es', 'date_format' => 'DD/MM/YYYY', 'clock' => '24'];
    $this->put("$this->url/region", $review + $region)->assertSessionHasNoErrors();
    $this->patch($this->url, $review + ['name' => 'Stale'])->assertSessionHasErrors('revision');
    $this->get($this->url)->assertInertia(fn ($page) => $page->where('region', $region));
    $draft = ['name' => 'Soup', 'currency' => $currency, 'category_id' => $this->restaurant->categories()->create(['name' => 'Lunch'])->id];
    $this->post('/parrilla/products', $draft + ['price' => $invalid])->assertSessionHasErrors('price');
    $this->post('/parrilla/products', $draft + ['price' => $input])->assertSessionHasNoErrors();
    $product = $this->restaurant->products()->sole();
    expect($product->price)->toBe($expected);
    $url = "/parrilla/products/$product->id";
    $this->post("$url/publish", ['reviewed_draft' => $product->draftRevision()])->assertSessionHasNoErrors();
    $this->put($url, $draft + ['price' => null])->assertSessionHasNoErrors();
    $this->put("$this->url/region", ($this->review)() + ['country' => null, 'currency' => null])->assertSessionHasErrors('currency');
    $this->get('/parrilla/menu/centro')->assertSee("$currency $expected");
    $this->delete("$url/publication")->assertSessionHasNoErrors();
    $this->put("$this->url/region", ($this->review)() + ['country' => null, 'currency' => 'EUR'])->assertSessionHasNoErrors();
    $this->put($url, $draft + ['price' => '1'])->assertSessionHasErrors('price');
    expect($product->fresh()->price)->toBeNull();
})->with(['Japanese yen' => ['JPY', '100', '100', '100.1'], 'Mexican pesos' => ['MXN', '15.4', '15.40', '15.401'], 'Kuwaiti dinars' => ['KWD', '9999999999.999', '9999999999.999', '1.0001']]);

it('rejects unknown regional settings without partially changing the restaurant', function () {
    $this->put("$this->url/region", ($this->review)() + ['country' => 'ZZ', 'currency' => 'XYZ', 'clock' => '18', 'date_format' => 'custom', 'language' => 'zz'])
        ->assertSessionHasErrors(['country', 'currency', 'clock', 'date_format', 'language']);
    expect($this->restaurant->fresh()->country)->toBeNull();
});

it('lets the owner prepare a second branch without enabling Service or changing headquarters', function () {
    $this->first->update(['is_active' => true]);
    $other = app(CreateTeam::class)->handle($this->owner, 'Other', headquartersSlug: 'plaza');
    $page = $this->get($this->url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $page->assertInertia(fn ($p) => $p->component('establishment')->where('dashboard.establishment', true)
        ->missing('auth')->missing('teams')->missing('members')->has('branches', 1)
        ->where('branches.0.headquarters', true)->where('branches.0.state', 'active'));
    $this->post("$this->url/branches", ['revision' => $page->inertiaProps('revision'), 'branch_slug' => 'plaza',
        'is_active' => true, 'headquarters' => true, 'restaurant_id' => $other->id])->assertRedirect($this->url)->assertSessionHasNoErrors();
    $branch = $this->restaurant->branches()->where('slug', 'plaza')->sole();
    expect($branch->state())->toBe(BranchState::Pending)->and($branch->name)->toBe('La Parrilla')
        ->and(app(EffectivePermissions::class)->hasAvailableServiceAccess($this->restaurant, $this->owner, $branch))->toBeFalse()
        ->and($this->first->fresh()->state())->toBe(BranchState::Active)->and($other->branches()->count())->toBe(1);
    $this->assertDatabaseHas('restaurant_headquarters', ['restaurant_id' => $this->restaurant->id, 'branch_id' => $this->first->id]);
    $this->get('/parrilla/menu/plaza')->assertOk()->assertSee('Branch: plaza')->assertSee('not available yet');
});

it('distinguishes branches sharing a name when selecting access, reviewing grants and entering Service', function () {
    $east = $this->restaurant->createPendingBranch('east');
    $this->restaurant->createPendingBranch('west', 'West');
    $this->restaurant->branches()->update(['is_active' => true]);

    $labels = ['La Parrilla /centro', 'La Parrilla /east', 'West'];
    $choices = $this->get('/parrilla/roles')->assertOk()->inertiaProps('creationBranches');
    $terminals = $this->get('/parrilla/terminals')->assertOk()->inertiaProps('dashboard.terminalBranches');
    $service = app(EffectivePermissions::class)->availableServiceBranches($this->restaurant, $this->owner);
    foreach ([$choices, $terminals, $service] as $branches) {
        expect(array_column($branches, 'name'))->toBe($labels);
    }

    $roles = app(RoleAdministration::class);
    $review = $roles->reviewCreation($this->restaurant, $this->owner, RoleTemplate::ServiceAccess, PermissionScope::NamedBranches, [$east->id]);
    expect($review['branches'][$east->id])->toBe('La Parrilla /east');
    $roles->create($this->restaurant, $this->owner, $review['definition'], $review['revision'], (string) Str::uuid());
    $this->get('/parrilla/roles')->assertInertia(fn ($page) => $page
        ->where('roles.0.grants.service:access.branches', [['id' => $east->id, 'name' => 'La Parrilla /east']]));
    expect($east->fresh()->name)->toBe('La Parrilla');
});

it('identifies same-named public menus by slug and excludes closed branches from the catalog links', function () {
    $this->restaurant->createPendingBranch('north', 'Express')->update(['is_active' => true]);
    $this->restaurant->createPendingBranch('south', 'Express')->update(['is_active' => true]);
    $this->restaurant->createPendingBranch('old', 'Old')->forceFill(['is_active' => true, 'closed_at' => now()])->save();
    $this->get('/parrilla/products')->assertInertia(fn ($page) => $page->where('branches', [
        ['name' => 'Express /north', 'slug' => 'north'], ['name' => 'Express /south', 'slug' => 'south'],
    ]));
    $this->get('/parrilla/menu/old')->assertSee('Express /north')->assertSee('Express /south')->assertDontSee('Branch: centro');
    $this->get('/parrilla/menu/south')->assertSeeText('Express /south')->assertDontSeeText('Express /north');
    $this->restaurant->update(['withdrawn_at' => now()]);
    $this->get('/parrilla/products')->assertInertia(fn ($page) => $page->has('branches', 0));
});

it('keeps reserved, malformed and previously used branch links unavailable', function (string $slug) {
    $this->restaurant->createPendingBranch('former')->forceFill(['closed_at' => now()])->save();
    $this->post("$this->url/branches", ($this->review)() + ['branch_slug' => $slug])->assertSessionHasErrors('branch_slug');
    expect($this->restaurant->branches()->count())->toBe(2);
})->with(['centro', 'former', 'settings', 'north--west', '']);

it('moves headquarters only once per review and preserves all three branch configurations', function () {
    $this->first->update(['is_active' => true]);
    $next = $this->restaurant->createPendingBranch('east', 'East');
    $this->restaurant->createPendingBranch('west', 'West')->forceFill(['suspended_at' => now()])->save();
    $branches = fn () => $this->restaurant->branches()->orderBy('id')->get()->toArray();
    $before = $branches();
    $review = ($this->review)();
    $this->put("$this->url/branches/east/headquarters", $review)->assertRedirect($this->url)->assertSessionHasNoErrors();
    $this->put("$this->url/branches/west/headquarters", $review)->assertSessionHasErrors('revision');
    $this->assertDatabaseHas('restaurant_headquarters', ['restaurant_id' => $this->restaurant->id, 'branch_id' => $next->id]);
    $this->put("$this->url/branches/centro/headquarters", ($this->review)())->assertSessionHasNoErrors();
    $this->put("$this->url/branches/west/headquarters", $review)->assertSessionHasErrors('revision');
    expect($branches())->toBe($before);
    $this->assertDatabaseCount('restaurant_headquarters', 1);
    $this->assertDatabaseHas('restaurant_headquarters', ['branch_id' => $this->first->id, 'version' => 3]);
});

it('requires a separate headquarters change and a fresh review before closing that branch', function () {
    $east = $this->restaurant->createPendingBranch('east');
    $this->restaurant->createPendingBranch('west');
    $page = $this->get($this->url)->assertOk();
    expect($page->inertiaProps('branches.0.closureRevision'))->toBeNull();
    $review = ['revision' => $page->inertiaProps('branches.1.closureRevision'), 'confirmed' => true, 'password' => 'password'];
    $this->post("$this->url/branches/west/close", $review)->assertSessionHasErrors('revision');
    $this->put("$this->url/branches/east/headquarters", ($this->review)())->assertSessionHasNoErrors();
    $this->post("$this->url/branches/east/close", $review)->assertSessionHasErrors('revision');
    $this->assertDatabaseHas('restaurant_headquarters', ['branch_id' => $east->id]);
    $this->put("$this->url/branches/centro/headquarters", ($this->review)())->assertSessionHasNoErrors();
    $this->post("$this->url/branches/east/close", $review)->assertSessionHasErrors('revision');
    expect($this->restaurant->closedBranchIds())->toBe([]);

    $this->closeBranch($this->restaurant, $east);
    $this->post("$this->url/branches/east/close", $review)->assertForbidden();
    $this->post("$this->url/branches", ($this->review)() + ['branch_slug' => 'east'])->assertSessionHasErrors('branch_slug');
    $this->patch($this->url, ($this->review)() + ['name' => 'Renamed'])->assertSessionHasNoErrors();
    expect($east->fresh()->state())->toBe(BranchState::Closed)->and($east->fresh()->name)->toBe('La Parrilla');
    $this->assertDatabaseHas('restaurant_headquarters', ['branch_id' => $this->first->id]);
});

it('reopens an unopened branch years later with its original identity, draft and current inherited name', function () {
    $east = $this->restaurant->createPendingBranch('east');
    $east->selectServiceModes(true, false);
    $draft = $east->tables()->create(['name' => 'Window']);
    $this->closeBranch($this->restaurant, $east);
    $east->refresh()->forceFill(['closed_at' => now()->subYears(3)])->save();
    $old = $this->get($this->url)->assertInertia(fn ($page) => $page->has('branches', 1)->has('closedBranches', 1)
        ->where('closedBranches.0.reopensAs', 'pending')->missing('closedBranches.0.tables'))->inertiaProps('closedBranches.0');
    $url = "$this->url/branches/east/reopen";
    $this->post($url, ['revision' => $old['revision']])->assertSessionHasErrors('confirmed');
    $this->patch($this->url, ($this->review)() + ['name' => 'New name'])->assertSessionHasNoErrors();
    $this->post($url, ['revision' => $old['revision'], 'confirmed' => true])->assertSessionHasErrors('revision');
    $this->reopenBranch($this->restaurant, $east);
    expect($east->refresh()->isInInitialSetup())->toBeTrue()->and($east->name)->toBe('New name')
        ->and($east->table_service)->toBeTrue()->and($east->tables()->sole()->id)->toBe($draft->id);
    $this->get('/parrilla/menu/east')->assertSee('not available yet');
    $this->get($this->url)->assertInertia(fn ($page) => $page->has('branches', 2)->has('closedBranches', 0));
    $this->post($url, ['revision' => $old['revision'], 'confirmed' => true])->assertForbidden();
});

it('binds reopening to the reviewed restaurant, branch and closure even when the same branch closes twice', function () {
    $east = $this->restaurant->createPendingBranch('east', 'East');
    $west = $this->restaurant->createPendingBranch('west', 'West');
    app(CreateTeam::class)->handle($this->owner, 'Other', headquartersSlug: 'outside');
    $this->closeBranch($this->restaurant, $east);
    $this->closeBranch($this->restaurant, $west);
    $review = ['confirmed' => true, 'revision' => $this->get($this->url)->inertiaProps('closedBranches.0.revision')];
    $this->post("$this->url/branches/outside/reopen", $review)->assertNotFound();
    $this->post("$this->url/branches/west/reopen", $review)->assertSessionHasErrors('revision');
    $this->post("$this->url/branches/east/reopen", $review)->assertSessionHasNoErrors();
    $this->closeBranch($this->restaurant, $east);
    $this->post("$this->url/branches/east/reopen", $review)->assertSessionHasErrors('revision');
    expect($this->restaurant->closedBranchIds())->toEqualCanonicalizing([$east->id, $west->id]);
});

it('checks explicit confirmation and the owner’s current password and second factor only for the reviewed branch', function () {
    $east = $this->restaurant->createPendingBranch('east');
    $this->owner->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['single-use']))])->save();
    $page = $this->get($this->url)->assertInertia(fn ($p) => $p->where('requiresMfa', true));
    $url = "$this->url/branches/east/close";
    $data = ['revision' => $page->inertiaProps('branches.1.closureRevision'), 'confirmed' => true, 'password' => 'password'];
    $recovery = ['recovery_code' => 'single-use'];
    $this->post($url, ['confirmed' => false] + $data + $recovery)->assertSessionHasErrors('confirmed')->assertSessionMissing('_old_input');
    $this->post($url, ['password' => 'wrong'] + $data + $recovery)->assertSessionHasErrors('password')->assertSessionMissing('_old_input');
    $this->post($url, $data)->assertSessionHasErrors('password');
    $this->post($url, $data + $recovery + ['code' => '123456'])->assertSessionHasErrors('code');
    $this->patch("$this->url/branches/east", ($this->review)() + ['name' => 'Terrace'])->assertSessionHasNoErrors();
    $this->post($url, $data + $recovery)->assertSessionHasErrors('revision');
    expect($this->owner->fresh()->recoveryCodes())->toContain('single-use')->and($east->fresh()->state())->toBe(BranchState::Pending);

    $revision = $this->get($this->url)->inertiaProps('branches.1.closureRevision');
    $this->post($url, compact('revision') + $data + $recovery)->assertRedirect($this->url)->assertSessionHasNoErrors();
    expect($this->owner->fresh()->recoveryCodes())->not->toContain('single-use')->and($east->fresh()->state())->toBe(BranchState::Closed);
});

it('refuses closure and reopening when the owner loses :dataset after review', function (string $loss) {
    $east = $this->restaurant->createPendingBranch('east');
    $west = $this->restaurant->createPendingBranch('west');
    $this->closeBranch($this->restaurant, $west);
    $reopen = $this->get($this->url)->inertiaProps('closedBranches.0.revision');
    $revision = $this->get($this->url)->inertiaProps('branches.1.closureRevision');
    match ($loss) {
        'ownership' => $this->restaurant->update(['owner_id' => User::factory()->create()->id]),
        'active employment' => $this->restaurant->memberships()->sole()->update(['status' => EmploymentStatus::Inactive]),
        'email verification' => $this->owner->forceFill(['email_verified_at' => null])->save(),
        'restaurant availability' => $this->restaurant->update(['withdrawn_at' => now()]),
    };
    $this->post("$this->url/branches/east/close", compact('revision') + ['password' => 'password', 'confirmed' => true])->assertForbidden();
    $this->post("$this->url/branches/west/reopen", ['revision' => $reopen, 'confirmed' => true])->assertForbidden();
    expect($east->fresh()->state())->toBe(BranchState::Pending)->and($west->fresh()->state())->toBe(BranchState::Closed);
})->with(['ownership', 'active employment', 'email verification', 'restaurant availability']);

it('propagates a restaurant rename only to branches following it and restores the current name on request', function () {
    $this->post("$this->url/branches", ($this->review)() + ['branch_slug' => 'east', 'name' => 'East'])->assertSessionHasNoErrors();
    $east = $this->restaurant->branches()->where('slug', 'east')->sole();
    $url = "$this->url/branches/east";
    $review = ($this->review)();
    $this->patch($this->url, $review + ['name' => 'La Casa', 'slug' => 'changed'])->assertSessionHasNoErrors()
        ->assertInertiaFlash('renamedBranches', ['centro']);
    $this->patch($url, $review + ['name' => null])->assertSessionHasErrors('revision');
    expect($this->first->fresh()->name)->toBe('La Casa')->and($east->fresh()->name)->toBe('East');
    $this->patch($url, ($this->review)() + ['name' => null])->assertSessionHasNoErrors();
    expect($east->fresh()->name)->toBe('La Casa');
    $this->patch($this->url, ($this->review)() + ['name' => 'Bistro'])->assertSessionHasNoErrors()
        ->assertInertiaFlash('renamedBranches', ['centro', 'east']);
    $this->assertDatabaseEmpty('branch_readiness_notices');
    expect($east->fresh()->name)->toBe('Bistro');
    $this->patch($url, ($this->review)() + ['name' => 'Express', 'slug' => 'ignored', 'is_active' => true])->assertSessionHasNoErrors();
    $this->get('/parrilla/menu/east')->assertOk()->assertSee('Bistro')->assertSee('Express')->assertSee('not available yet');
    expect($this->first->fresh()->name)->toBe('Bistro');
});

it('keeps fiscal and contact information private and separate from branch data', function () {
    $this->first->update(['is_active' => true]);
    $this->restaurant->createPendingBranch('plaza');
    $this->get($this->url)->assertInertia(fn ($p) => $p->where('business', null)->where('branches.0.location', null));
    $review = ($this->review)();
    $business = ['email' => 'billing@example.test', 'phone' => '+52 81 1234 5678', 'website' => 'https://casa.example.test',
        'legal_name' => 'Casa Legal', 'tax_id' => 'FISCAL-123', 'fiscal_address' => 'Private office'];
    $this->put("$this->url/business", $review + $business)->assertSessionHasNoErrors();
    $url = "$this->url/branches/centro/location";
    $location = ['city' => 'Monterrey', 'address' => 'Mercado del Norte, stall 12', 'email' => 'stall@example.test',
        'phone' => '888-000-1234', 'unit' => '12', 'neighborhood' => 'Central', 'region' => 'Nuevo León', 'postal_code' => '01234',
        'latitude' => '25.68', 'longitude' => '-100.31'];
    $this->put($url, $review + $location + ['time_zone' => 'America/Monterrey'])->assertSessionHasErrors('revision');
    $this->put($url, ($this->review)() + $location + ['time_zone' => 'America/Monterrey', 'tax_id' => 'ignored', 'is_active' => false])->assertSessionHasNoErrors();
    $this->get($this->url)->assertInertia(fn ($p) => $p->where('business', $business)->where('branches.0.location', $location)
        ->where('branches.0.timeZone', 'America/Monterrey')->where('branches.1.location', null)->where('branches.1.timeZone', null));
    $this->get('/parrilla/menu/centro')->assertOk()->assertSee('No products')->assertDontSee([...array_values($business), $location['address'], $location['email'], 'Monterrey']);
    $this->get('/parrilla/products')->assertDontSee(['FISCAL-123', 'billing@example.test', 'stall@example.test']);
    expect($this->restaurant->fresh()->toArray())->not->toHaveKey('business_details')
        ->and($this->first->fresh()->toArray())->not->toHaveKeys(['location', 'time_zone', 'weekly_hours']);
    $this->put("$this->url/business", ($this->review)() + ['email' => null])->assertSessionHasNoErrors();
    expect($this->restaurant->fresh()->business_details)->toMatchArray(['email' => null, 'tax_id' => 'FISCAL-123']);
});

it('reports missing fields for each branch without activating it or requiring optional details', function () {
    $this->restaurant->createPendingBranch('plaza');
    $this->put("$this->url/region", ($this->review)() + ['country' => 'MX', 'currency' => 'MXN', 'language' => 'es', 'date_format' => 'DD/MM/YYYY', 'clock' => '24'])->assertSessionHasNoErrors();
    $url = "$this->url/branches/centro";
    $review = ($this->review)();
    $this->put("$url/location", $review + ['city' => 'Monterrey', 'address' => 'Mercado del Norte, stall 12', 'time_zone' => null])->assertSessionHasNoErrors();
    $this->put("$url/hours", $review)->assertSessionHasErrors('revision');
    $missing = fn () => $this->get($this->url)->inertiaProps('branches.0.missing');
    expect($missing())->toBe(['time zone', 'weekly hours']);
    $this->put("$url/location", ($this->review)() + ['time_zone' => 'America/Monterrey'])->assertSessionHasNoErrors();
    $hours = array_fill_keys(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], ['mode' => 'closed', 'periods' => []]);
    $this->put("$url/hours", ($this->review)() + compact('hours'))->assertSessionHasNoErrors();
    expect($missing())->toBe(['at least one open day']);
    $hours['Sunday']['mode'] = null;
    $hours['Tuesday'] = ['mode' => 'periods', 'periods' => [['start' => '09:00', 'end' => '15:00'], ['start' => '18:00', 'end' => '23:00']]];
    $this->put("$url/hours", ($this->review)() + compact('hours'))->assertSessionHasNoErrors();
    expect($missing())->toBe(['weekly hours']);
    $hours['Sunday']['mode'] = 'all_day';
    $before = ($this->review)();
    $this->put("$url/hours", $before + compact('hours'))->assertSessionHasNoErrors();
    $this->put("$url/location", $before + ['time_zone' => null])->assertSessionHasErrors('revision');
    $this->get($this->url)->assertInertia(fn ($p) => $p->where('branches.0.missing', [])->where('branches.0.hours', $hours)
        ->where('branches.0.state', 'pending')->where('branches.1.missing', ['city', 'address or directions', 'time zone', 'weekly hours']));
    $this->get('/parrilla/menu/centro')->assertSee('not available yet')->assertDontSee('Mercado del Norte');
    expect(app(EffectivePermissions::class)->hasAvailableServiceAccess($this->restaurant, $this->owner, $this->first))->toBeFalse();
});

it('rejects malformed contact, location and weekly hours without applying other changes', function () {
    $review = ($this->review)();
    $this->put("$this->url/business", $review + ['email' => 'bad', 'website' => 'ftp://example.com', 'tax_id' => 'ignore'])->assertSessionHasErrors(['email', 'website']);
    $url = "$this->url/branches/centro";
    $this->put("$url/location", $review + ['time_zone' => 'local', 'latitude' => '91', 'email' => 'bad', 'city' => 'Invalid'])
        ->assertSessionHasErrors(['time_zone', 'latitude', 'longitude', 'email']);
    $hours = array_fill_keys(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], ['mode' => 'closed', 'periods' => []]);
    $hours['Tuesday']['periods'] = [['start' => '12:00', 'end' => '14:00']];
    $hours['Thursday']['mode'] = 'periods';
    $hours['Friday'] = ['mode' => 'periods', 'periods' => [['start' => '25:00', 'end' => '13:00']]];
    $this->put("$url/hours", $review + compact('hours'))->assertSessionHasErrors(['hours.Tuesday.periods', 'hours.Thursday.periods', 'hours.Friday.periods.0.start']);
    expect($this->restaurant->fresh()->business_details)->toBeNull()->and($this->first->fresh()->location)->toBeNull()->and($this->first->fresh()->weekly_hours)->toBeNull();
});

it('refuses to configure or designate a closed or foreign branch', function (string $slug, int $status) {
    $this->restaurant->createPendingBranch('former')->forceFill(['closed_at' => now()])->save();
    app(CreateTeam::class)->handle($this->owner, 'Other', headquartersSlug: 'outside');
    $review = ($this->review)();
    $this->get($this->url)->assertInertia(fn ($p) => $p->has('branches', 1));
    $this->put("$this->url/branches/$slug/headquarters", $review)->assertStatus($status);
    $this->put("$this->url/branches/$slug/location", $review + ['time_zone' => 'UTC'])->assertStatus($status);
    $this->put("$this->url/branches/$slug/hours", $review)->assertStatus($status);
    $this->put("$this->url/branches/$slug/modes", $review)->assertStatus($status);
    $this->post("$this->url/branches/$slug/tables/draft", $review)->assertStatus($status);
    $this->post("$this->url/branches/$slug/tables/apply", $review)->assertStatus($status);
    $this->post("$this->url/branches/$slug/zones/draft", $review)->assertStatus($status);
    $this->post("$this->url/branches/$slug/work-areas/draft", $review)->assertStatus($status);
    $this->post("$this->url/branches/$slug/area-assignments/draft", $review)->assertStatus($status);
    $this->post("$this->url/branches/$slug/activate", $review + ['confirmed' => true])->assertStatus($status);
    $this->post("$this->url/branches/$slug/suspend", $review + ['confirmed' => true])->assertStatus($status);
    $this->post("$this->url/branches/$slug/close", $review + ['confirmed' => true, 'password' => 'password'])->assertStatus($status);
    $this->patch("$this->url/branches/$slug", $review + ['name' => 'Changed'])->assertStatus($status);
    $this->assertDatabaseMissing('branches', ['name' => 'Changed']);
    $this->assertDatabaseHas('restaurant_headquarters', ['branch_id' => $this->first->id]);
})->with([['former', 403], ['outside', 404]]);

it('blocks all establishment writes after :dataset', function (string $loss) {
    $east = $this->restaurant->createPendingBranch('east');
    $table = $east->tables()->create(['name' => 'Window']);
    $zone = $east->zones()->make();
    $zone->saveDraft($east, 'Patio');
    $area = $east->workAreas()->make();
    $area->saveDraft($east, 'Kitchen', true);
    $area->applyInitial($east);
    $product = $this->restaurant->products()->create(['name' => 'Soup']);
    $assignment = ProductAreaAssignment::saveDraft($east, $product, $area->id);
    $review = ($this->review)();
    if ($loss === 'withdrawal') {
        $this->restaurant->update(['withdrawn_at' => now()]);
        $this->get($this->url)->assertInertia(fn ($p) => $p->where('dashboard.readOnly', true));
    } elseif ($loss === 'stale session binding') {
        $this->withHeader('X-Dashboard-Context', 'previous');
    } else {
        $admin = User::factory()->create();
        $this->restaurant->members()->attach($admin);
        $roles = app(RoleAdministration::class);
        $definition = new RoleDefinition($this->restaurant->id, 'Personnel', RoleTemplate::EmployeeAdministrator, PermissionScope::Restaurant);
        $role = $roles->create($this->restaurant, $this->owner, $definition, $definition->revision(), (string) Str::uuid());
        $roles->assign($this->restaurant, $this->owner, $admin, $role);
        $this->dashboardAs($admin, $this->restaurant)->get('/parrilla/dashboard')->assertInertia(fn ($p) => $p->where('dashboard.establishment', false));
        $this->get($this->url)->assertForbidden();
    }

    $this->post("$this->url/branches", $review + ['branch_slug' => 'west'])->assertForbidden();
    $this->put("$this->url/region", $review + ['country' => null, 'currency' => 'USD'])->assertForbidden();
    $this->put("$this->url/business", $review + ['legal_name' => 'Changed'])->assertForbidden();
    $this->put("$this->url/branches/east/location", $review + ['time_zone' => 'UTC'])->assertForbidden();
    $this->put("$this->url/branches/east/hours", $review)->assertForbidden();
    $this->put("$this->url/branches/east/modes", $review)->assertForbidden();
    $this->post("$this->url/branches/east/tables/draft", $review)->assertForbidden();
    $this->post("$this->url/branches/east/tables/apply", $review)->assertForbidden();
    $this->post("$this->url/branches/east/tables/$table->id/name/confirm", $review)->assertForbidden();
    $this->delete("$this->url/branches/east/tables/$table->id/name/queue", $review)->assertForbidden();
    $this->put("$this->url/branches/east/tables/$table->id/capacity", $review + ['capacity' => 4])->assertForbidden();
    $this->post("$this->url/branches/east/tables/$table->id/capacity/confirm", $review)->assertForbidden();
    $this->delete("$this->url/branches/east/tables/$table->id/capacity/queue", $review)->assertForbidden();
    $this->put("$this->url/branches/east/tables/$table->id/availability", $review)->assertForbidden();
    $this->post("$this->url/branches/east/tables/$table->id/queue", $review)->assertForbidden();
    $this->delete("$this->url/branches/east/tables/$table->id/queue", $review)->assertForbidden();
    $this->post("$this->url/branches/east/zones/draft", $review)->assertForbidden();
    $this->delete("$this->url/branches/east/zones/$zone->id/draft", $review)->assertForbidden();
    $this->post("$this->url/branches/east/zones/$zone->id/confirm", $review)->assertForbidden();
    $this->delete("$this->url/branches/east/zones/$zone->id/queue", $review)->assertForbidden();
    $this->post("$this->url/branches/east/tables/$table->id/zone/draft", $review)->assertForbidden();
    $this->post("$this->url/branches/east/tables/$table->id/zone/confirm", $review)->assertForbidden();
    $this->delete("$this->url/branches/east/tables/$table->id/zone/queue", $review)->assertForbidden();
    $this->post("$this->url/branches/east/work-areas/draft", $review)->assertForbidden();
    $this->post("$this->url/branches/east/work-areas/$area->id/apply", $review)->assertForbidden();
    $this->post("$this->url/branches/east/work-areas/$area->id/queue", $review)->assertForbidden();
    $this->delete("$this->url/branches/east/work-areas/$area->id/queue", $review)->assertForbidden();
    $this->post("$this->url/branches/east/area-assignments/draft", $review)->assertForbidden();
    $this->post("$this->url/branches/east/area-assignments/$assignment->id/apply", $review)->assertForbidden();
    $this->post("$this->url/branches/east/area-assignments/$assignment->id/queue", $review)->assertForbidden();
    $this->delete("$this->url/branches/east/area-assignments/$assignment->id/queue", $review)->assertForbidden();
    $this->post("$this->url/branches/east/resource-cutoff", $review)->assertForbidden();
    $this->post("$this->url/branches/east/activate", $review + ['confirmed' => true])->assertForbidden();
    $this->post("$this->url/branches/east/suspend", $review + ['confirmed' => true])->assertForbidden();
    $this->post("$this->url/branches/east/close", $review + ['confirmed' => true, 'password' => 'password'])->assertForbidden();
    $this->put("$this->url/branches/east/headquarters", $review)->assertForbidden();
    $this->patch("$this->url/branches/east", $review + ['name' => 'Changed'])->assertForbidden();
    $this->patch($this->url, $review + ['name' => 'Changed'])->assertForbidden();
    $this->assertDatabaseCount('branches', 2);
    $this->assertDatabaseMissing('branches', ['name' => 'Changed']);
    $this->assertDatabaseHas('restaurant_headquarters', ['branch_id' => $this->first->id]);
    expect($this->restaurant->fresh()->name)->toBe('La Parrilla');
})->with(['withdrawal', 'stale session binding', 'switching to an employee administrator']);
