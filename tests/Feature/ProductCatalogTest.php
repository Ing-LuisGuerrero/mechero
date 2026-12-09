<?php

use App\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('both branch menus change only on explicit publication', function () {
    $user = User::factory()->create();
    $restaurant = $user->currentTeam;
    $base = "/{$restaurant->slug}/products";
    $menus = [];
    foreach (['centro', 'norte'] as $slug) {
        $this->artisan('menu:create-branch', ['restaurant' => $restaurant->slug, 'slug' => $slug, 'name' => ucfirst($slug)])->assertSuccessful();
        $menus[] = "/{$restaurant->slug}/menu/$slug";
    }

    $this->actingAs($user)->post($base, ['name' => 'Street taco'])->assertSessionHasNoErrors();
    $product = $restaurant->products()->sole();
    $url = "$base/$product->id";
    $review = fn () => ['reviewed_draft' => $this->get($url)->inertiaProps('draftRevision')];
    $status = fn () => $this->get($base)->inertiaProps('products.0.status');
    $this->get($base)->assertInertia(fn (Assert $page) => $page->where('products.0.name', 'Street taco')->where('products.0.status', 'Unpublished'));
    $this->post("$url/publish", $review())->assertSessionHasErrors(['category_id', 'price']);
    $this->post("$base/categories", ['category' => 'Tacos'])->assertSessionHasNoErrors();
    $category = $restaurant->categories()->sole();
    $this->put($url, ['name' => 'Street taco', 'category_id' => $category->id, 'price' => '25.50'])->assertSessionHasNoErrors();
    foreach ($menus as $menu) {
        $this->get($menu)->assertOk()->assertDontSee('Street taco');
    }

    $previousReview = $review();
    $this->post("$url/publish", $previousReview)->assertSessionHasNoErrors();
    expect($status())->toBe('Published');
    $saved = ['name' => 'Street taco', 'category_id' => $category->id, 'price' => '25.50'];
    foreach (['price' => '0', 'description' => 'With onion', 'name' => 'Sampler', 'category_id' => null] as $field => $value) {
        $this->put($url, array_replace($saved, [$field => $value]))->assertSessionHasNoErrors();
        expect($status())->toBe('Unpublished changes');
        $this->put($url, $saved + ['description' => null])->assertSessionHasNoErrors();
        expect($status())->toBe('Published');
    }
    $other = $restaurant->categories()->create(['name' => 'Specials']);
    $this->put($url, ['name' => 'Taco sampler', 'category_id' => $other->id, 'price' => '0'])->assertSessionHasNoErrors();
    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('product.price', '0.00'));
    $this->post("$url/publish", $previousReview)->assertSessionHasErrors('publication');
    foreach ($menus as $menu) {
        $this->get($menu)->assertSeeInOrder(['Tacos', 'Street taco', '$25.50'])->assertDontSee('Taco sampler')->assertDontSee('Specials');
    }
    $this->post("$url/publish", $review())->assertSessionHasNoErrors();
    expect($status())->toBe('Published');
    foreach ($menus as $menu) {
        $this->get($menu)->assertSeeInOrder(['Specials', 'Taco sampler', '$0.00'])->assertDontSee('Street taco');
    }
    $this->delete("$url/publication")->assertRedirect();
    expect($status())->toBe('Unpublished');
    foreach ($menus as $menu) {
        $this->get($menu)->assertDontSee('Taco sampler');
    }
    $this->post("$url/publish", $review())->assertSessionHasNoErrors();
    auth()->logout();
    foreach ($menus as $menu) {
        $this->get($menu)->assertOk()->assertSeeInOrder(['Specials', 'Taco sampler', '$0.00']);
    }
});

test('changing only the :dataset invalidates a reviewed draft', function (string $field) {
    $user = User::factory()->create();
    $restaurant = $user->currentTeam;
    $restaurant->branches()->create(['name' => 'Centro', 'slug' => 'centro', 'is_active' => true]);
    $tacos = $restaurant->categories()->create(['name' => 'Tacos']);
    $draft = ['name' => 'Street taco', 'category_id' => $tacos->id, 'price' => '25.50'];
    $product = $restaurant->products()->create($draft);
    $url = "/$restaurant->slug/products/$product->id";
    $menu = "/$restaurant->slug/menu/centro";
    $review = ['reviewed_draft' => $this->actingAs($user)->get($url)->inertiaProps('draftRevision')];
    $this->post("$url/publish", $review)->assertSessionHasNoErrors();

    $newLabel = $field === 'name' ? 'Taco sampler' : 'Specials';
    $draft[$field] = $field === 'name' ? $newLabel : $restaurant->categories()->create(['name' => $newLabel])->id;
    $this->put($url, $draft)->assertSessionHasNoErrors();
    $this->post("$url/publish", $review)->assertSessionHasErrors('publication');
    $this->get($menu)->assertSeeInOrder(['Tacos', 'Street taco', '$25.50'])->assertDontSee($newLabel);

    $this->post("$url/publish", ['reviewed_draft' => $this->get($url)->inertiaProps('draftRevision')])->assertSessionHasNoErrors();
    $this->get($menu)->assertSee($newLabel)->assertSee('$25.50');
})->with(['name' => 'name', 'category' => 'category_id']);

test('description edits and removals reach both branch menus only after publishing the reviewed draft', function () {
    $user = User::factory()->create();
    $restaurant = $user->currentTeam;
    $menus = [];
    foreach (['centro', 'norte'] as $slug) {
        $restaurant->branches()->create(['name' => ucfirst($slug), 'slug' => $slug, 'is_active' => true]);
        $menus[] = "/$restaurant->slug/menu/$slug";
    }
    $base = "/$restaurant->slug/products";
    $draft = ['name' => 'Taco al pastor', 'price' => '25', 'category_id' => $restaurant->categories()->create(['name' => 'Tacos'])->id];
    $original = 'Pork and pineapple';
    $edited = 'Pork, pineapple, and onion';
    $this->actingAs($user)->post($base, $draft + ['description' => $original])->assertSessionHasNoErrors();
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
    $user = User::factory()->create();
    $own = $user->currentTeam;
    $other = Team::factory()->create();
    $category = $other->categories()->create(['name' => 'Private']);
    $product = $other->products()->create(['name' => 'Other product']);
    $other->branches()->create(['name' => 'Other', 'slug' => 'other', 'is_active' => true]);
    $own->branches()->create(['name' => 'Inactive', 'slug' => 'inactive']);

    $this->get("/$own->slug/menu/other")->assertNotFound();
    $this->get("/$own->slug/menu/inactive")->assertNotFound();
    $this->post("/$own->slug/products", ['name' => 'Guest product'])->assertRedirect(route('login'));
    $this->actingAs($user)->get("/$other->slug/products")->assertForbidden();
    $this->get("/$own->slug/products")->assertInertia(fn (Assert $page) => $page->has('categories', 0)->has('products', 0));
    $this->post("/$own->slug/products/$product->id/publish")->assertNotFound();
    $this->put("/$own->slug/products/$product->id", ['name' => 'Other product', 'save_and_publish' => true, 'reviewed_draft' => $product->draftRevision(), 'return_to' => 'catalog'])->assertNotFound();
    $this->post("/$own->slug/products", ['name' => 'Invalid', 'category_id' => $category->id, 'price' => '-1'])->assertSessionHasErrors(['category_id', 'price']);
});

test('save and publish rejects a review after only the :dataset changes without overwriting either version', function (string $field) {
    $user = User::factory()->create();
    $restaurant = $user->currentTeam;
    $restaurant->branches()->create(['name' => 'Centro', 'slug' => 'centro', 'is_active' => true]);
    $tacos = $restaurant->categories()->create(['name' => 'Tacos']);
    $specials = $restaurant->categories()->create(['name' => 'Specials']);
    $original = ['name' => 'Street taco', 'category_id' => $tacos->id, 'price' => '25.50', 'description' => 'Pork and pineapple'];
    $product = $restaurant->products()->create($original);
    $base = "/$restaurant->slug/products";
    $url = "$base/$product->id";
    $menu = "/$restaurant->slug/menu/centro";
    $this->actingAs($user)->post("$url/publish", ['reviewed_draft' => $product->draftRevision()])->assertSessionHasNoErrors();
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
    $candidate = ['name' => 'House taco', 'category_id' => $specials->id, 'price' => '31.25', 'description' => 'Grilled pork'];
    $request = $candidate + ['save_and_publish' => true, 'reviewed_draft' => $reviewed, 'return_to' => 'catalog'];
    $this->put($url, $request)->assertRedirect($base)->assertSessionHasErrors('publication');
    expect($product->fresh()->only(array_keys($original)))->toBe($concurrent);
    $this->get($menu)->assertSee('Street taco')->assertSee('$25.50')->assertDontSee('House taco');

    $request['reviewed_draft'] = $this->get($base)->inertiaProps('products.0.draftRevision');
    $this->put($url, $request)->assertRedirect($base)->assertSessionHasNoErrors();
    $this->get($menu)->assertSeeInOrder(['Specials', 'House taco', 'Grilled pork', '$31.25'])->assertDontSee('Street taco');
})->with(['name' => 'name', 'category' => 'category_id', 'price' => 'price', 'description' => 'description']);

test('an incomplete combined save keeps its draft and leaves the published version intact', function () {
    $user = User::factory()->create();
    $restaurant = $user->currentTeam;
    $category = $restaurant->categories()->create(['name' => 'Tacos']);
    $product = $restaurant->products()->create(['name' => 'Street taco', 'category_id' => $category->id, 'price' => '25.50']);
    $url = "/$restaurant->slug/products/$product->id";
    $this->actingAs($user)->post("$url/publish", ['reviewed_draft' => $product->draftRevision()]);
    $this->put($url, ['name' => 'Incomplete brief', 'save_and_publish' => true])->assertSessionHasErrors('reviewed_draft');
    $this->put($url, ['name' => 'Incomplete brief', 'category_id' => null, 'price' => null, 'save_and_publish' => true, 'reviewed_draft' => $product->draftRevision(), 'return_to' => 'catalog'])->assertSessionHasErrors(['category_id', 'price']);
    expect($product->fresh()->name)->toBe('Incomplete brief');
    expect($product->fresh()->published['name'])->toBe('Street taco');
    expect($product->fresh()->published['price'])->toBe('25.50');
    $this->put($url, ['name' => 'Still incomplete', 'return_to' => 'catalog'])->assertRedirect("/$restaurant->slug/products")->assertSessionHasNoErrors();
    expect($product->fresh()->published['name'])->toBe('Street taco');
});
