<?php

namespace App\Http\Middleware;

use App\Models\Team;
use App\Tenancy\RestaurantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

class EnsureTeamMembership
{
    public function __construct(private RestaurantContext $context) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $team = $request->route('current_team') ?? $request->route('team');

        abort_unless($team instanceof Team, 404);
        abort_if(! $user || ! $user->belongsToTeam($team), 403);

        $this->context->establish($team);
        URL::defaults(['current_team' => $team->slug, 'team' => $team->slug]);

        return $next($request);
    }
}
