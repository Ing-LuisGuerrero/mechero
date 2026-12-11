<?php

namespace App\Http\Controllers;

use App\Http\DashboardCookies;
use App\Services\DashboardSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DashboardSessionController extends Controller
{
    public function __construct(private DashboardSessions $sessions, private DashboardCookies $cookies) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['remaining_ms' => $this->sessions->remainingMilliseconds($this->credential($request))]);
    }

    public function activity(Request $request): JsonResponse
    {
        return response()->json(['remaining_ms' => $this->sessions->recordActivity($this->credential($request))]);
    }

    public function destroy(Request $request): Response
    {
        $this->sessions->end($this->credential($request));

        return response()->noContent()->withCookie($this->cookies->forget($request));
    }

    private function credential(Request $request): string
    {
        $credential = $this->cookies->credential($request);
        abort_if($credential === null, 401);
        // Never renew or clear a replacement cookie on behalf of an older tab.
        abort_unless(hash_equals($this->cookies->sessionBinding($credential), (string) $request->header('X-Dashboard-Session')), 409);

        return $credential;
    }
}
