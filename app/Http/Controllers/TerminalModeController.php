<?php

namespace App\Http\Controllers;

use App\Enums\AreaCookiePurpose;
use App\Http\DashboardCookies;
use App\Http\Middleware\SelectBrowserMode;
use App\Http\PersonalServiceCookies;
use App\Services\DashboardSessions;
use App\Services\PersonalServiceSessions;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as Page;
use Symfony\Component\HttpFoundation\Cookie;

final class TerminalModeController extends Controller
{
    public function show(Request $request): Page
    {
        return Inertia::render('auth/terminal', ['active' => $request->hasCookie(SelectBrowserMode::COOKIE)]);
    }

    public function switchMode(
        Request $request, DashboardSessions $dashboard, DashboardCookies $dashboardCookies,
        PersonalServiceSessions $service, PersonalServiceCookies $serviceCookies,
    ): Response {
        $request->validate(['confirmed' => 'accepted']);
        $enter = $request->routeIs('terminal.enter');
        $response = response()->noContent();
        // Repeat cleanup on exit so a delayed personal login response cannot sign someone back in.
        DB::transaction(function () use ($request, $response, $dashboard, $dashboardCookies, $service, $serviceCookies) {
            if ($attempt = $request->session()->get('login.attempt')) {
                DB::table('account_login_attempts')->where('id', $attempt)->delete();
            }
            foreach ([[$dashboard, $dashboardCookies], [$service, $serviceCookies]] as [$sessions, $cookies]) {
                $sessions->cancelReplacedProofs($cookies->credential($request, AreaCookiePurpose::PendingLogin),
                    $cookies->credential($request, AreaCookiePurpose::PasskeyChallenge));
                if ($credential = $cookies->credential($request)) {
                    $sessions->end($credential);
                }
                foreach (AreaCookiePurpose::cases() as $purpose) {
                    $response->withCookie($cookies->forget($request, $purpose));
                }
            }
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
        });

        return $response->withCookie(Cookie::create(SelectBrowserMode::COOKIE, $enter ? bin2hex(random_bytes(32)) : '',
            expire: $enter ? now()->addDays(400) : 1, secure: true, httpOnly: true, sameSite: 'lax'));
    }
}
