<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\EmploymentStatus;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\Team;
use App\Models\User;
use App\Services\RoleAdministration;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function restaurantWithCatalogCurrency(User $owner, string $name = 'Catalog restaurant'): Team
{
    $restaurant = app(CreateTeam::class)->handle($owner, $name);
    $restaurant->forceFill(['currency' => 'MXN'])->save();

    return $restaurant;
}

it('denies catalog management to a non-owner even with every access template', function (string $method, string $path) {
    $owner = User::factory()->make();
    $owner->save();
    $restaurant = restaurantWithCatalogCurrency($owner);
    $employee = User::factory()->make();
    $employee->save();
    $restaurant->memberships()->create(['user_id' => $employee->id]);
    $employee->switchTeam($restaurant);
    $roles = app(RoleAdministration::class);
    foreach (RoleTemplate::cases() as $template) {
        $definition = new RoleDefinition($restaurant->id, $template->value, $template,
            match ($template) {
                RoleTemplate::EmployeeAdministrator => PermissionScope::Restaurant,
                RoleTemplate::CustomService => ['floor:view' => ['scope' => 'all_branches', 'branches' => []]],
                default => PermissionScope::AllBranches,
            });
        $role = $roles->create($restaurant, $owner, $definition, $definition->revision(), (string) Str::uuid());
        $roles->assign($restaurant, $owner, $employee, $role);
    }
    $category = $restaurant->categories()->create(['name' => 'Tacos']);
    $product = $restaurant->products()->create(['name' => 'Street taco', 'price' => '25.50', 'currency' => 'MXN', 'category_id' => $category->id]);
    $product->publish($product->draftRevision());
    $before = $product->fresh()->getAttributes();

    $this->dashboardAs($employee, $restaurant);
    $this->{strtolower($method)}("/$restaurant->slug/products".str_replace('{product}', (string) $product->id, $path), [
        'name' => 'Unauthorized edit', 'category' => 'Unauthorized category', 'price' => '99.25',
        'category_id' => $category->id, 'reviewed_draft' => $product->draftRevision(), 'save_and_publish' => true,
    ])->assertForbidden();

    expect($product->fresh()->getAttributes())->toBe($before);
    $this->assertDatabaseCount('products', 1);
    $this->assertDatabaseCount('categories', 1);
})->with([
    'catalog listing' => ['GET', ''],
    'new-product form' => ['GET', '/new'],
    'draft form' => ['GET', '/{product}'],
    'product creation' => ['POST', ''],
    'category creation' => ['POST', '/categories'],
    'combined editing and publication' => ['PUT', '/{product}'],
    'publication' => ['POST', '/{product}/publish'],
    'withdrawal from the menu' => ['DELETE', '/{product}/publication'],
]);

it('authorizes the current active owner without ordinary roles', function () {
    $owner = User::factory()->make();
    $owner->save();
    $restaurant = app(CreateTeam::class)->handle($owner, 'Owned restaurant');
    $other = app(CreateTeam::class)->handle($owner, 'Navigation preference');
    $base = "/$restaurant->slug/products";

    $this->dashboardAs($owner, $restaurant);
    $this->get($base)->assertOk();
    $this->get("$base/new")->assertOk();
    $this->post($base, ['name' => 'Owned taco'])->assertSessionHasNoErrors()->assertRedirect();
    $product = $restaurant->products()->sole();
    $this->get("$base/$product->id")->assertOk();
    expect($owner->fresh()->current_team_id)->toBe($other->id);
    $this->assertDatabaseCount('role_assignments', 0);
    $this->assertDatabaseCount('role_delegations', 0);
});

it('denies a previously authorized owner after their employment becomes :dataset', function (EmploymentStatus $status) {
    $owner = User::factory()->make();
    $owner->save();
    $restaurant = app(CreateTeam::class)->handle($owner, 'Owned restaurant');
    $base = "/$restaurant->slug/products";
    $this->dashboardAs($owner, $restaurant)->get($base)->assertOk();
    $restaurant->memberships()->where('user_id', $owner->id)->update(['status' => $status->value]);

    $this->get($base)->assertForbidden();
    $this->post($base, ['name' => 'Unauthorized taco'])->assertForbidden();
    $this->assertDatabaseCount('products', 0);
})->with(['inactive' => EmploymentStatus::Inactive, 'terminated' => EmploymentStatus::Terminated]);

it('denies catalog access to a former owner who remains an active employee', function () {
    $owner = User::factory()->make();
    $owner->save();
    $restaurant = app(CreateTeam::class)->handle($owner, 'Owned restaurant');
    $base = "/$restaurant->slug/products";
    $this->dashboardAs($owner, $restaurant)->get($base)->assertOk();
    $replacement = User::factory()->make();
    $replacement->save();
    // Simulate changed authoritative state; this does not implement ownership transfer.
    $restaurant->newQuery()->whereKey($restaurant->id)->update(['owner_id' => $replacement->id]);

    $this->get($base)->assertForbidden();
    $this->post($base, ['name' => 'Unauthorized taco'])->assertForbidden();
    $this->assertDatabaseCount('products', 0);
});

it('rejects a personal-team fixture as a restaurant without changing it', function () {
    $owner = User::factory()->create();
    $personal = Team::factory()->personal()->create(['owner_id' => $owner->id]);
    $personal->members()->attach($owner);
    $this->dashboardAs($owner, $personal)->get("/$personal->slug/products")->assertNotFound();
    $this->post("/$personal->slug/products", ['name' => 'Unauthorized taco'])->assertNotFound();

    expect($personal->fresh()->is_personal)->toBeTrue();
    $this->assertDatabaseCount('products', 0);
});

it('allows authorized catalog reads but blocks business-configuration writes after restaurant withdrawal', function () {
    $owner = User::factory()->make();
    $owner->save();
    $restaurant = app(CreateTeam::class)->handle($owner, 'Owned restaurant');
    $product = $restaurant->products()->create(['name' => 'Saved taco']);
    $base = "/$restaurant->slug/products";
    $this->dashboardAs($owner, $restaurant)->get($base)->assertOk();
    $restaurant->newQuery()->whereKey($restaurant->id)->update(['withdrawn_at' => now()]);

    $this->get($base)->assertOk();
    $this->get("$base/$product->id")->assertOk();
    $this->post($base, ['name' => 'Another taco'])->assertForbidden();
    $this->post("$base/categories", ['category' => 'New category'])->assertForbidden();
    $this->put("$base/$product->id", ['name' => 'Changed taco'])->assertForbidden();
    $this->post("$base/$product->id/publish", ['reviewed_draft' => $product->draftRevision()])->assertForbidden();
    $this->delete("$base/$product->id/publication")->assertForbidden();
    expect($product->fresh()->name)->toBe('Saved taco');
    $this->assertDatabaseCount('products', 1);
    $this->assertDatabaseCount('categories', 0);
});

it('shows the requested branch without menu data when :dataset', function (string $state, string $message) {
    $restaurant = restaurantWithCatalogCurrency(User::factory()->create(), 'Casa Verde');
    $branch = $restaurant->branches()->create(['name' => 'North', 'slug' => 'north', 'is_active' => true]);
    $restaurant->branches()->create(['name' => 'South', 'slug' => 'south', 'is_active' => true]);
    $restaurant->branches()->create(['name' => 'Not ready', 'slug' => 'other']);
    $restaurant->branches()->create(['name' => 'Former site', 'slug' => 'former', 'is_active' => true])->forceFill(['closed_at' => now()])->save();
    $other = Team::factory()->create();
    $other->branches()->create(['name' => 'Elsewhere', 'slug' => 'north', 'is_active' => true]);
    $category = $restaurant->categories()->create(['name' => 'Drinks']);
    $product = $restaurant->products()->create(['name' => 'Coffee', 'price' => '2.50', 'currency' => 'MXN', 'category_id' => $category->id]);
    $product->publish($product->draftRevision());
    $url = route('menu.show', [$restaurant, 'north']);
    $this->get($url)->assertOk()->assertSee('Coffee')->assertSee('MXN 2.50');

    if ($state === 'pending' || $state === 'suspended') {
        $branch->update(['is_active' => false]);
    }
    if ($state === 'suspended') {
        $branch->forceFill(['suspended_at' => now()])->save();
    }
    if (in_array($state, ['closed', 'withdrawn-closed'])) {
        $branch->forceFill(['closed_at' => now()])->save();
    }
    if (str_starts_with($state, 'withdrawn')) {
        $restaurant->update(['withdrawn_at' => now()]);
    }

    $response = $this->get($url)->assertOk()->assertSee('Casa Verde')->assertSee('North')->assertSee($message)
        ->assertDontSee('Coffee')->assertDontSee('MXN 2.50')->assertDontSee('Drinks')->assertDontSee('Not ready')
        ->assertDontSee('Former site')->assertDontSee('Elsewhere')->assertDontSee($restaurant->owner->email);
    if ($state === 'closed') {
        $response->assertSee('South')->assertSee(route('menu.show', [$restaurant, 'south']));
        $restaurant->branches()->where('slug', 'south')->update(['is_active' => false]);
        $this->get($url)->assertSee($message)->assertDontSee('Other branches');
    } else {
        $response->assertDontSee('South');
    }
    $this->get(route('menu.show', [$other, 'north']))->assertSee('Elsewhere')->assertSee('No products');
})->with([
    'setup is pending' => ['pending', 'The menu for this branch is not available yet.'],
    'the branch is suspended' => ['suspended', 'This branch is temporarily out of service.'],
    'the branch closed' => ['closed', 'This branch is closed.'],
    'an active restaurant branch loses its public menu on withdrawal' => ['withdrawn', 'This restaurant is unavailable.'],
    'withdrawal overrides the closed branch picker' => ['withdrawn-closed', 'This restaurant is unavailable.'],
]);

test('both branch menus change only on explicit publication', function () {
    $user = User::factory()->make();
    $user->save();
    $restaurant = restaurantWithCatalogCurrency($user);
    $base = "/{$restaurant->slug}/products";
    $menus = [];
    foreach (['centro', 'norte'] as $slug) {
        $restaurant->branches()->create(['slug' => $slug, 'name' => ucfirst($slug), 'is_active' => true]);
        $menus[] = "/{$restaurant->slug}/menu/$slug";
    }

    $this->dashboardAs($user, $restaurant)->post($base, ['name' => 'Street taco'])->assertSessionHasNoErrors();
    $product = $restaurant->products()->sole();
    $url = "$base/$product->id";
    $review = fn () => ['reviewed_draft' => $this->get($url)->inertiaProps('draftRevision')];
    $status = fn () => $this->get($base)->inertiaProps('products.0.status');
    $this->get($base)->assertInertia(fn (Assert $page) => $page->where('products.0.name', 'Street taco')->where('products.0.status', 'Unpublished'));
    $this->post("$url/publish", $review())->assertSessionHasErrors(['category_id', 'price']);
    $this->post("$base/categories", ['category' => 'Tacos'])->assertSessionHasNoErrors();
    $category = $restaurant->categories()->sole();
    $this->put($url, ['name' => 'Street taco', 'category_id' => $category->id, 'price' => '25.50', 'currency' => 'MXN'])->assertSessionHasNoErrors();
    foreach ($menus as $menu) {
        $this->get($menu)->assertOk()->assertDontSee('Street taco');
    }

    $previousReview = $review();
    $this->post("$url/publish", $previousReview)->assertSessionHasNoErrors();
    expect($status())->toBe('Published');
    $saved = ['name' => 'Street taco', 'category_id' => $category->id, 'price' => '25.50', 'currency' => 'MXN'];
    foreach (['price' => '0', 'description' => 'With onion', 'name' => 'Sampler', 'category_id' => null] as $field => $value) {
        $this->put($url, array_replace($saved, [$field => $value]))->assertSessionHasNoErrors();
        expect($status())->toBe('Unpublished changes');
        $this->put($url, $saved + ['description' => null])->assertSessionHasNoErrors();
        expect($status())->toBe('Published');
    }
    $other = $restaurant->categories()->create(['name' => 'Specials']);
    $this->put($url, ['name' => 'Taco sampler', 'category_id' => $other->id, 'price' => '0', 'currency' => 'MXN'])->assertSessionHasNoErrors();
    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('product.price', '0.00'));
    $this->post("$url/publish", $previousReview)->assertSessionHasErrors('publication');
    foreach ($menus as $menu) {
        $this->get($menu)->assertSeeInOrder(['Specials', 'No products in this category.', 'Tacos', 'Street taco', 'MXN 25.50'])->assertDontSee('Taco sampler');
    }
    $this->post("$url/publish", $review())->assertSessionHasNoErrors();
    expect($status())->toBe('Published');
    foreach ($menus as $menu) {
        $this->get($menu)->assertSeeInOrder(['Specials', 'Taco sampler', 'MXN 0.00'])->assertDontSee('Street taco');
    }
    $this->delete("$url/publication")->assertRedirect();
    expect($status())->toBe('Unpublished');
    foreach ($menus as $menu) {
        $this->get($menu)->assertDontSee('Taco sampler')->assertSeeInOrder(['No products are available', 'Specials', 'Tacos']);
    }
    $this->post("$url/publish", $review())->assertSessionHasNoErrors();
    auth()->logout();
    foreach ($menus as $menu) {
        $this->get($menu)->assertOk()->assertSeeInOrder(['Specials', 'Taco sampler', 'MXN 0.00']);
    }
});

test('changing only the :dataset invalidates a reviewed draft', function (string $field) {
    $user = User::factory()->make();
    $user->save();
    $restaurant = restaurantWithCatalogCurrency($user);
    $restaurant->branches()->create(['name' => 'Centro', 'slug' => 'centro', 'is_active' => true]);
    $tacos = $restaurant->categories()->create(['name' => 'Tacos']);
    $draft = ['name' => 'Street taco', 'category_id' => $tacos->id, 'price' => '25.50', 'currency' => 'MXN'];
    $product = $restaurant->products()->create($draft);
    $url = "/$restaurant->slug/products/$product->id";
    $menu = "/$restaurant->slug/menu/centro";
    $review = ['reviewed_draft' => $this->dashboardAs($user, $restaurant)->get($url)->inertiaProps('draftRevision')];
    $this->post("$url/publish", $review)->assertSessionHasNoErrors();

    $newLabel = $field === 'name' ? 'Taco sampler' : 'Specials';
    $draft[$field] = $field === 'name' ? $newLabel : $restaurant->categories()->create(['name' => $newLabel])->id;
    $this->put($url, $draft)->assertSessionHasNoErrors();
    $this->post("$url/publish", $review)->assertSessionHasErrors('publication');
    $menuBefore = $this->get($menu)->assertSeeInOrder(['Tacos', 'Street taco', 'MXN 25.50']);
    if ($field === 'name') {
        $menuBefore->assertDontSee($newLabel);
    } else {
        $menuBefore->assertSeeInOrder(['Specials', 'No products in this category.', 'Tacos']);
    }

    $this->post("$url/publish", ['reviewed_draft' => $this->get($url)->inertiaProps('draftRevision')])->assertSessionHasNoErrors();
    $this->get($menu)->assertSeeInOrder([$newLabel, 'MXN 25.50']);
})->with(['name' => 'name', 'category' => 'category_id']);

test('description edits and removals reach both branch menus only after publishing the reviewed draft', function () {
    $user = User::factory()->make();
    $user->save();
    $restaurant = restaurantWithCatalogCurrency($user);
    $menus = [];
    foreach (['centro', 'norte'] as $slug) {
        $restaurant->branches()->create(['name' => ucfirst($slug), 'slug' => $slug, 'is_active' => true]);
        $menus[] = "/$restaurant->slug/menu/$slug";
    }
    $base = "/$restaurant->slug/products";
    $draft = ['name' => 'Taco al pastor', 'price' => '25', 'currency' => 'MXN', 'category_id' => $restaurant->categories()->create(['name' => 'Tacos'])->id];
    $original = 'Pork and pineapple';
    $edited = 'Pork, pineapple, and onion';
    $this->dashboardAs($user, $restaurant)->post($base, $draft + ['description' => $original])->assertSessionHasNoErrors();
    $url = $base.'/'.$restaurant->products()->sole()->id;
    $review = fn () => ['reviewed_draft' => $this->get($url)->inertiaProps('draftRevision')];
    $previous = $review();
    $this->post("$url/publish", $previous)->assertSessionHasNoErrors();

    $this->put($url, $draft + ['description' => $edited])->assertSessionHasNoErrors();
    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('product.description', $edited));
    $this->post("$url/publish", $previous)->assertSessionHasErrors('publication');
    foreach ($menus as $menu) {
        $this->get($menu)->assertSee($original)->assertDontSee($edited);
    }
    $this->post("$url/publish", $review())->assertSessionHasNoErrors();
    $this->put($url, $draft + ['description' => " \t "])->assertSessionHasNoErrors();
    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('product.description', null));
    foreach ($menus as $menu) {
        $this->get($menu)->assertSee($edited)->assertDontSee($original);
    }
    $this->post("$url/publish", $review())->assertSessionHasNoErrors();
    foreach ($menus as $menu) {
        $this->get($menu)->assertSee('Taco al pastor')->assertDontSee($edited);
    }
});

test('catalog and public branch lookups stay inside the restaurant', function () {
    $user = User::factory()->make();
    $user->save();
    $own = app(CreateTeam::class)->handle($user, 'Catalog restaurant');
    $other = Team::factory()->create();
    $category = $other->categories()->create(['name' => 'Private']);
    $product = $other->products()->create(['name' => 'Other product']);
    $other->branches()->create(['name' => 'Other', 'slug' => 'other', 'is_active' => true]);
    $own->branches()->create(['name' => 'Inactive', 'slug' => 'inactive']);

    $this->get("/$own->slug/menu/other")->assertNotFound();
    $this->get("/$own->slug/menu/inactive")->assertOk()->assertSee('not available yet')->assertDontSee('Other product');
    config(['auth.allow_insecure_dashboard' => true]);
    $this->get("/$own->slug/products")->assertRedirectToRoute('login', ['dashboard' => 1]);
    $this->dashboardAs($user, $own)->get("/$other->slug/products")->assertForbidden();
    $this->get("/$own->slug/products")->assertInertia(fn (Assert $page) => $page->has('categories', 0)->has('products', 0));
    $this->post("/$own->slug/products/$product->id/publish")->assertNotFound();
    $this->put("/$own->slug/products/$product->id", ['name' => 'Other product', 'save_and_publish' => true, 'reviewed_draft' => $product->draftRevision(), 'return_to' => 'catalog'])->assertNotFound();
    $this->post("/$own->slug/products", ['name' => 'Invalid', 'category_id' => $category->id, 'price' => '-1'])->assertSessionHasErrors(['category_id', 'price']);
});

test('save and publish rejects a review after only the :dataset changes without overwriting either version', function (string $field) {
    $user = User::factory()->make();
    $user->save();
    $restaurant = restaurantWithCatalogCurrency($user);
    $restaurant->branches()->create(['name' => 'Centro', 'slug' => 'centro', 'is_active' => true]);
    $tacos = $restaurant->categories()->create(['name' => 'Tacos']);
    $specials = $restaurant->categories()->create(['name' => 'Specials']);
    $original = ['name' => 'Street taco', 'category_id' => $tacos->id, 'price' => '25.50', 'currency' => 'MXN', 'description' => 'Pork and pineapple'];
    $product = $restaurant->products()->create($original);
    $base = "/$restaurant->slug/products";
    $url = "$base/$product->id";
    $menu = "/$restaurant->slug/menu/centro";
    $this->dashboardAs($user, $restaurant)->post("$url/publish", ['reviewed_draft' => $product->draftRevision()])->assertSessionHasNoErrors();
    $this->get($base)->assertInertia(fn (Assert $page) => $page
        ->where('products.0.description', 'Pork and pineapple')
        ->where('products.0.category', 'Tacos')
        ->where('products.0.published.price', '25.50')
        ->where('products.0.draftRevision', $product->draftRevision())
        ->has('categories', 2));
    $reviewed = $product->draftRevision();
    $concurrent = array_replace($original, [$field => match ($field) {
        'name' => 'Taco sampler',
        'category_id' => $specials->id,
        'price' => '27.00',
        'description' => 'With onion',
    }]);
    $this->put($url, $concurrent)->assertSessionHasNoErrors();
    $candidate = ['name' => 'House taco', 'category_id' => $specials->id, 'price' => '31.25', 'currency' => 'MXN', 'description' => 'Grilled pork'];
    $request = $candidate + ['save_and_publish' => true, 'reviewed_draft' => $reviewed, 'return_to' => 'catalog'];
    $this->put($url, $request)->assertRedirect($base)->assertSessionHasErrors('publication');
    expect($product->fresh()->only(array_keys($original)))->toBe($concurrent);
    $this->get($menu)->assertSee('Street taco')->assertSee('MXN 25.50')->assertDontSee('House taco');

    $request['reviewed_draft'] = $this->get($base)->inertiaProps('products.0.draftRevision');
    $this->put($url, $request)->assertRedirect($base)->assertSessionHasNoErrors();
    $this->get($menu)->assertSeeInOrder(['Specials', 'House taco', 'Grilled pork', 'MXN 31.25'])->assertDontSee('Street taco');
})->with(['name' => 'name', 'category' => 'category_id', 'price' => 'price', 'description' => 'description']);

test('an incomplete combined save keeps its draft and leaves the published version intact', function () {
    $user = User::factory()->make();
    $user->save();
    $restaurant = restaurantWithCatalogCurrency($user);
    $category = $restaurant->categories()->create(['name' => 'Tacos']);
    $product = $restaurant->products()->create(['name' => 'Street taco', 'category_id' => $category->id, 'price' => '25.50', 'currency' => 'MXN']);
    $url = "/$restaurant->slug/products/$product->id";
    $this->dashboardAs($user, $restaurant)->post("$url/publish", ['reviewed_draft' => $product->draftRevision()]);
    $this->put($url, ['name' => 'Incomplete brief', 'save_and_publish' => true])->assertSessionHasErrors('reviewed_draft');
    $this->put($url, ['name' => 'Incomplete brief', 'category_id' => null, 'price' => null, 'save_and_publish' => true, 'reviewed_draft' => $product->draftRevision(), 'return_to' => 'catalog'])->assertSessionHasErrors(['category_id', 'price']);
    expect($product->fresh()->name)->toBe('Incomplete brief');
    expect($product->fresh()->published['name'])->toBe('Street taco');
    expect($product->fresh()->published['price'])->toBe('25.50');
    $this->put($url, ['name' => 'Still incomplete', 'return_to' => 'catalog'])->assertRedirect("/$restaurant->slug/products")->assertSessionHasNoErrors();
    expect($product->fresh()->published['name'])->toBe('Street taco');
});
