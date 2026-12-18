<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveProductRequest;
use App\Models\Product;
use App\Models\Team;
use App\Services\EstablishmentChanges;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    public function index(Team $current_team): Response
    {
        return Inertia::render('products/index', [
            'currency' => $current_team->catalogCurrency(),
            'products' => $current_team->products()->with('category:id,name')->orderBy('name')->get()
                ->map(fn (Product $product) => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'description' => $product->description,
                    'requires_preparation' => $product->requires_preparation,
                    'category_id' => $product->category_id,
                    'category' => $product->category?->name,
                    'price' => $product->price,
                    'status' => $product->publicationStatus(),
                    'published' => $product->published,
                    'draftRevision' => $product->draftRevision(),
                ]),
            'categories' => $current_team->categories()->orderBy('name')->get(['id', 'name']),
            'branches' => $current_team->publicMenuBranches(),
        ]);
    }

    public function create(Team $current_team): Response
    {
        return $this->form($current_team, null);
    }

    public function edit(Team $current_team, Product $product): Response
    {
        return $this->form($current_team, $product);
    }

    private function form(Team $restaurant, ?Product $product): Response
    {
        return Inertia::render('products/form', [
            'currency' => $restaurant->catalogCurrency(),
            'product' => $product,
            'status' => $product?->publicationStatus(),
            'draftRevision' => $product?->draftRevision(),
            'categories' => $restaurant->categories()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(SaveProductRequest $request, Team $current_team): RedirectResponse
    {
        $product = $current_team->products()->create($request->validated());

        return to_route('products.edit', [$current_team, $product]);
    }

    public function update(SaveProductRequest $request, Team $current_team, Product $product): RedirectResponse
    {
        $attributes = $request->safe()->except(['return_to', 'save_and_publish', 'reviewed_draft']);
        $missing = [];
        if ($request->boolean('save_and_publish')) {
            $missing = $product->saveAndPublish($attributes, (string) $request->string('reviewed_draft'));
        } else {
            $product->update($attributes);
        }

        $response = $request->input('return_to') === 'catalog'
            ? to_route('products.index', $current_team)
            : to_route('products.edit', [$current_team, $product]);

        return $missing === [] ? $response : $response->withErrors($missing);
    }

    public function storeCategory(Request $request, Team $current_team): RedirectResponse
    {
        $values = $request->validate(['category' => ['required', 'string', 'max:255']]);
        $category = $current_team->categories()->firstOrCreate(['name' => $values['category']]);
        Inertia::flash('selectedCategory', $category->id);

        return back();
    }

    public function publish(Request $request, Team $current_team, Product $product): RedirectResponse
    {
        $request->validate([
            'reviewed_draft' => ['required', 'string', 'size:64'],
            'return_to' => ['nullable', 'in:catalog'],
        ]);
        $missing = $product->publish((string) $request->string('reviewed_draft'));
        $response = $request->input('return_to') === 'catalog'
            ? to_route('products.index', $current_team)
            : to_route('products.edit', [$current_team, $product]);

        return $missing === [] ? $response : $response->withErrors($missing);
    }

    public function unpublish(Team $current_team, Product $product, EstablishmentChanges $changes): RedirectResponse
    {
        $changes->unpublish($current_team, $product);

        return to_route('products.edit', [$current_team, $product]);
    }
}
