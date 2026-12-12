<?php

namespace App\Http\Controllers;

use App\Enums\AreaCookiePurpose;
use App\Enums\DashboardDestination;
use App\Exceptions\AreaLoginUnavailable;
use App\Http\DashboardCookies;
use App\Http\PersonalAreaCookies;
use App\Http\PersonalServiceCookies;
use App\Http\Requests\AreaPasskeyLoginRequest;
use App\Services\DashboardSessions;
use App\Services\PersonalAreaSessions;
use App\Services\PersonalServiceSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Laravel\Passkeys\Support\WebAuthn;
use Symfony\Component\HttpFoundation\Response;

class AreaLoginController extends Controller
{
    private PersonalAreaSessions $sessions;

    private PersonalAreaCookies $cookies;

    public function __construct(Request $request)
    {
        [$this->sessions, $this->cookies] = $request->routeIs('service-login.*', 'service-sign-in')
            ? [app(PersonalServiceSessions::class), app(PersonalServiceCookies::class)]
            : [app(DashboardSessions::class), app(DashboardCookies::class)];
    }

    public function show(Request $request): InertiaResponse
    {
        // Keep the target in this tab. Never consume a shared intended URL or
        // replay a management action after signing in.
        $restaurant = $request->query('restaurant');
        $branch = $request->query('branch');
        $targeted = is_string($restaurant) && preg_match('/\A[\pL\pN_-]+\z/u', $restaurant);
        if ($request->routeIs('dashboard-sign-in')) {
            $section = $request->query('section', DashboardDestination::Home->value);
            $page = is_string($section) ? DashboardDestination::tryFrom($section) : null;

            return Inertia::render('auth/dashboard-login', ['destination' => $targeted && $page
                ? route($page->value, ['current_team' => $restaurant], false) : route('restaurants', absolute: false)]);
        }

        $destination = match (true) {
            ! $targeted => route('service.index', absolute: false),
            $branch === null => route('service.branches', [$restaurant], false),
            is_string($branch) && ctype_digit($branch) => route('service.branch', [$restaurant, $branch], false),
            default => route('service.index', absolute: false),
        };

        return Inertia::render('auth/service-login', ['destination' => $destination]);
    }

    public function bootstrap(Request $request): JsonResponse
    {
        return response()->json(['csrf_token' => $request->session()->token()]);
    }

    public function session(Request $request): JsonResponse
    {
        $credential = $this->credential($request);
        if ($this->sessions instanceof PersonalServiceSessions) {
            $revision = $this->sessions->destinationRevision($this->sessions->destinations($credential));
            abort_unless(hash_equals($revision, (string) $request->header('X-Service-Destinations')), 412);
        } elseif ($this->sessions instanceof DashboardSessions) {
            $revision = $this->sessions->currentRevision($credential, $request->header('X-Dashboard-Restaurant'));
            abort_unless($revision !== null && hash_equals($revision, (string) $request->header('X-Dashboard-Revision')), 412);
        }

        return response()->json(['remaining_ms' => $request->isMethod('POST')
            ? $this->sessions->recordActivity($credential) : $this->sessions->remainingMilliseconds($credential)]);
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
        $header = $this->cookies instanceof PersonalServiceCookies ? 'X-Service-Session' : 'X-Dashboard-Session';
        abort_unless(hash_equals($this->cookies->sessionBinding($credential), (string) $request->header($header)), 409);

        return $credential;
    }

    public function password(Request $request): JsonResponse
    {
        $input = $request->validate(['email' => ['required', 'string', 'email'], 'password' => ['required', 'string']]);
        try {
            $pending = $this->sessions->beginPasswordLogin($input['email'], $input['password'],
                $this->cookies->credential($request, AreaCookiePurpose::PendingLogin),
                $this->cookies->credential($request, AreaCookiePurpose::PasskeyChallenge));
        } catch (AuthorizationException) {
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        return response()->json(['attempt_id' => $pending['attempt_id'], 'requires_mfa' => $pending['requires_mfa']])
            ->withCookie($this->cookies->issue($request, $pending['credential'], AreaCookiePurpose::PendingLogin))
            ->withCookie($this->cookies->forget($request, AreaCookiePurpose::PasskeyChallenge));
    }

    public function passkeyChallenge(Request $request): JsonResponse
    {
        $challenge = $this->sessions->challengePasskeyLogin(
            $this->cookies->credential($request, AreaCookiePurpose::PendingLogin),
            $this->cookies->credential($request, AreaCookiePurpose::PasskeyChallenge));

        return response()->json(['challenge_id' => $challenge['challenge_id'], 'options' => WebAuthn::toBrowserArray($challenge['options'])])
            ->withCookie($this->cookies->issue($request, $challenge['credential'], AreaCookiePurpose::PasskeyChallenge))
            ->withCookie($this->cookies->forget($request, AreaCookiePurpose::PendingLogin));
    }

    public function passkey(AreaPasskeyLoginRequest $request): JsonResponse
    {
        $pending = $this->sessions->beginPasskeyLogin($request->integer('challenge_id'),
            $this->cookies->credential($request, AreaCookiePurpose::PasskeyChallenge) ?? '', $request->credential(),
            $this->cookies->credential($request, AreaCookiePurpose::PendingLogin));

        return response()->json(['attempt_id' => $pending['attempt_id'], 'requires_mfa' => $pending['requires_mfa']])
            ->withCookie($this->cookies->issue($request, $pending['credential'], AreaCookiePurpose::PendingLogin))
            ->withCookie($this->cookies->forget($request, AreaCookiePurpose::PasskeyChallenge));
    }

    public function complete(Request $request): Response
    {
        $input = $request->validate([
            'attempt_id' => ['required', 'integer', 'min:1'],
            'code' => ['nullable', 'string', 'regex:/\A[0-9]{6}\z/', 'prohibits:recovery_code'],
            'recovery_code' => ['nullable', 'string', 'max:255', 'prohibits:code'],
        ]);
        try {
            $credential = $this->sessions->completeLogin((int) $input['attempt_id'],
                $this->cookies->credential($request, AreaCookiePurpose::PendingLogin) ?? '',
                $input['code'] ?? null, $input['recovery_code'] ?? null, $this->cookies->credential($request));
        } catch (AuthorizationException $exception) {
            if ($exception instanceof AreaLoginUnavailable) {
                throw $exception;
            }
            throw ValidationException::withMessages(['code' => __('Verify your code or start signing in again.')]);
        }

        return response()->noContent()
            ->withCookie($this->cookies->issue($request, $credential))
            ->withCookie($this->cookies->forget($request, AreaCookiePurpose::PendingLogin));
    }

    public function cancelPending(Request $request): Response
    {
        $input = $request->validate(['attempt_id' => ['required', 'integer', 'min:1']]);
        $this->sessions->cancelLogin((int) $input['attempt_id'], $this->cookies->credential($request, AreaCookiePurpose::PendingLogin) ?? '');

        return response()->noContent()->withCookie($this->cookies->forget($request, AreaCookiePurpose::PendingLogin));
    }

    public function cancelPasskey(Request $request): Response
    {
        $input = $request->validate(['challenge_id' => ['required', 'integer', 'min:1']]);
        $this->sessions->cancelPasskeyChallenge((int) $input['challenge_id'], $this->cookies->credential($request, AreaCookiePurpose::PasskeyChallenge) ?? '');

        return response()->noContent()->withCookie($this->cookies->forget($request, AreaCookiePurpose::PasskeyChallenge));
    }
}
