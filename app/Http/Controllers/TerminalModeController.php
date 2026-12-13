<?php

namespace App\Http\Controllers;

use App\Enums\AreaCookiePurpose;
use App\Http\DashboardCookies;
use App\Http\Middleware\SelectBrowserMode;
use App\Http\PersonalServiceCookies;
use App\Http\TerminalCookies;
use App\Models\ServiceTerminal;
use App\Services\DashboardSessions;
use App\Services\DatabaseClock;
use App\Services\PersonalServiceSessions;
use App\Services\TerminalPairing;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\JsonResponse;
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
        return Inertia::render('auth/terminal', ['active' => $request->attributes->has('terminalBrowser')]);
    }

    public function pairing(Request $request, TerminalPairing $pairing, TerminalCookies $cookies): JsonResponse
    {
        $browser = $request->attributes->get('terminalBrowser');
        $stage = null;
        if ($request->routeIs('terminal.start')) {
            $stage = $pairing->start($browser);
        } elseif ($request->routeIs('terminal.cancel')) {
            $pairing->cancel($browser, $request->validate(['code' => 'required|string|size:12'])['code']);
        } elseif ($request->routeIs('terminal.complete')) {
            $data = $request->validate(['code' => 'required|string|size:12|alpha_num:ascii', 'revision' => 'required|string|size:64', 'confirmed' => 'accepted']);
            $pairing->complete($browser, $data['code'], $data['revision'], $cookies->proof($request, $data['code']));
        }
        $pending = $pairing->pending($browser);
        if ($pending && ! $pending['review']) {
            $writer = new Writer(new ImageRenderer(new RendererStyle(240), new SvgImageBackEnd));
            $pending['qr'] = 'data:image/svg+xml;base64,'.base64_encode($writer->writeString(route('restaurants').'#pair='.$pending['code']));
        }

        $device = $cookies->current($request);
        $response = response()->json(['pairing' => $pending, 'device' => $device ? ['name' => $device->name, 'id' => $device->id, 'expires' => $device->expiresAt()] : null]);
        if ($stage) {
            $cookies->stage($request, $response, $stage['code'], $stage['proof']);
        }
        $cookies->discardUnused($request, $response, $device?->generation, $pending['code'] ?? null);

        return $response;
    }

    public function switchMode(
        Request $request, DashboardSessions $dashboard, DashboardCookies $dashboardCookies,
        PersonalServiceSessions $service, PersonalServiceCookies $serviceCookies, DatabaseClock $clock,
    ): Response {
        $request->validate(['confirmed' => 'accepted']);
        $enter = $request->routeIs('terminal.enter');
        $response = response()->noContent();
        // Repeat cleanup on exit so a delayed personal login response cannot sign someone back in.
        DB::transaction(function () use ($request, $response, $dashboard, $dashboardCookies, $service, $serviceCookies, $clock) {
            if ($browser = $request->attributes->get('terminalBrowser')) {
                DB::table('terminal_pairings')->where('browser_hash', $browser)->delete();
                $device = ServiceTerminal::where('browser_hash', $browser)->lockForUpdate()->first();
                abort_if($device && $device->status($clock->now()) === 'authorized', 409, 'Revoke the terminal in Dashboard first.');
            }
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

        return $response->withCookie(Cookie::create(SelectBrowserMode::cookieName($request), $enter ? bin2hex(random_bytes(32)) : '',
            expire: $enter ? now()->addDays(400) : 1, secure: $request->isSecure(), httpOnly: true, sameSite: 'lax'));
    }
}
