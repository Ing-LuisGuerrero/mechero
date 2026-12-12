<?php

namespace App\Http\Controllers;

use App\Enums\BranchState;
use App\Models\Branch;
use App\Models\Team;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class PublicMenuController extends Controller
{
    public function __invoke(Team $current_team, Branch $branch): Response
    {
        $menu = DB::transaction(function () use ($current_team, $branch) {
            $restaurant = Team::query()->where('is_personal', false)->sharedLock()->findOrFail($current_team->id);
            $location = $restaurant->branches()->sharedLock()->findOrFail($branch->id);
            $branchLabel = fn (Branch $branch) => $branch->name === $restaurant->name ? 'Branch: '.$branch->slug : $branch->name;
            $identity = ['restaurant' => $restaurant->name, 'branch' => $branchLabel($location)];
            if ($restaurant->withdrawn_at !== null) {
                return $identity + ['notice' => 'This restaurant is unavailable.'];
            }
            $notice = match ($location->state()) {
                BranchState::Pending => 'The menu for this branch is not available yet.',
                BranchState::Suspended => 'This branch is temporarily out of service.',
                BranchState::Closed => 'This branch has permanently closed.',
                BranchState::Active => null,
            };
            if ($notice !== null) {
                $alternatives = $location->state() === BranchState::Closed
                    ? $restaurant->branches()->where('is_active', true)->whereNull('permanently_closed_at')->orderBy('name')
                        ->get(['name', 'slug'])->map(fn (Branch $other) => ['name' => $branchLabel($other), 'url' => route('menu.show', [$restaurant, $other->slug])])->all()
                    : [];

                return $identity + compact('notice', 'alternatives');
            }

            $published = $restaurant->products()->whereNotNull('published')->pluck('published')->sortBy('name')->groupBy('category');
            $categories = $restaurant->categories()->orderBy('name')->pluck('name')
                ->mapWithKeys(fn (string $name) => [$name => $published->get($name, [])]);

            return $identity + ['categories' => $categories, 'empty' => $categories->filter(fn ($items) => count($items) > 0)->isEmpty()];
        });

        return response()->view('menu', $menu)->header('Cache-Control', 'no-store');
    }
}
