<?php

namespace App\Http\Middleware;

use App\Models\Team;
use App\Services\EffectivePermissions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureOwnerCatalogAccess
{
    public function __construct(private EffectivePermissions $permissions) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        // Only these existing catalog actions have approved owner authority.
        // A future endpoint must receive its own explicit allocation.
        $writesCatalog = match ($request->route()?->getName()) {
            'products.index', 'products.create', 'products.edit' => false,
            'products.store', 'products.update', 'products.categories.store',
            'products.publish', 'products.unpublish' => true,
            default => abort(403),
        };
        $restaurant = $request->route('current_team');
        abort_unless($restaurant instanceof Team, 404);

        return DB::transaction(function () use ($request, $next, $restaurant, $writesCatalog): Response {
            // Coordinate current authority and the controller's work with the
            // restaurant-first protocol, before Product acquires any row lock.
            $query = Team::query()->where('is_personal', false);
            $writesCatalog ? $query->lockForUpdate() : $query->sharedLock();
            $current = $query->findOrFail($restaurant->id);
            $actor = $request->user();
            abort_if($actor === null || $current->owner_id !== $actor->id
                || $this->permissions->activeEmployment($current, $actor) === null, 403);
            abort_if($writesCatalog && $current->withdrawn_at !== null, 403);

            return $next($request);
        });
    }
}
