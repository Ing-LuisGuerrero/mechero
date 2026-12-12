<?php

namespace App\Http\Controllers;

use App\Enums\AreaCookiePurpose;
use App\Exceptions\AreaLoginUnavailable;
use App\Http\DashboardCookies;
use App\Http\Requests\DashboardPasskeyLoginRequest;
use App\Services\DashboardSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Laravel\Passkeys\Support\WebAuthn;
use Symfony\Component\HttpFoundation\Response;

class DashboardLoginController extends Controller
{
    public function __construct(private DashboardSessions $sessions, private DashboardCookies $cookies) {}

    public function show(): InertiaResponse
    {
        return Inertia::render('auth/dashboard-login');
    }

    public function bootstrap(Request $request): JsonResponse
    {
        return response()->json(['csrf_token' => $request->session()->token()]);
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

    public function passkey(DashboardPasskeyLoginRequest $request): JsonResponse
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
            throw ValidationException::withMessages(['code' => __('Verify your code or restart Dashboard authentication.')]);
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
