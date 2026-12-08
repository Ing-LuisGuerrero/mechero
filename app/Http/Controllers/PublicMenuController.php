<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Team;
use Illuminate\Contracts\View\View;

class PublicMenuController extends Controller
{
    public function __invoke(Team $current_team, Branch $branch): View
    {
        abort_unless($branch->is_active, 404);

        return view('menu', [
            'restaurant' => $current_team->name,
            'branch' => $branch->name,
            'categories' => $current_team->products()->whereNotNull('published')->pluck('published')
                ->sortBy('name')->groupBy('category')->sortKeys(),
        ]);
    }
}
