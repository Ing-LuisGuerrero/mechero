<?php

namespace App\Http\Controllers;

use App\Enums\AreaCookiePurpose;
use App\Exceptions\TerminalRevocationRequired;
use App\Http\Middleware\SelectBrowserMode;
use App\Http\PersonalServiceCookies;
use App\Http\TerminalCookies;
use App\Services\SwitchTerminalMode;
use App\Services\TerminalPairing;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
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

    public function switchMode(Request $request, SwitchTerminalMode $switchMode, PersonalServiceCookies $serviceCookies): Response
    {
        $request->validate(['confirmed' => 'accepted']);
        try {
            $switchMode->handle(
                Auth::guard('web'),
                leavingBrowser: $request->attributes->get('terminalBrowser'),
                serviceSession: $serviceCookies->credential($request),
                pendingLogin: $serviceCookies->credential($request, AreaCookiePurpose::PendingLogin),
                passkeyChallenge: $serviceCookies->credential($request, AreaCookiePurpose::PasskeyChallenge),
            );
        } catch (TerminalRevocationRequired $error) {
            abort(409, $error->getMessage());
        }

        $enter = $request->routeIs('terminal.enter');
        $response = response()->noContent();
        foreach (AreaCookiePurpose::cases() as $purpose) {
            $response->withCookie($serviceCookies->forget($request, $purpose));
        }

        return $response->withCookie(Cookie::create(SelectBrowserMode::cookieName($request), $enter ? bin2hex(random_bytes(32)) : '',
            expire: $enter ? now()->addDays(400) : 1, secure: $request->isSecure(), httpOnly: true, sameSite: 'lax'));
    }
}
