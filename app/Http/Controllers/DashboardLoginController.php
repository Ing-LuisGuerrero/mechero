<?php

namespace App\Http\Controllers;

use App\Enums\DashboardCookie;
use App\Http\DashboardCookies;
use App\Http\Requests\DashboardPasskeyLoginRequest;
use App\Services\DashboardSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Support\WebAuthn;
use Symfony\Component\HttpFoundation\Response;

class DashboardLoginController extends Controller
{
    public function __construct(private DashboardSessions $sessions, private DashboardCookies $cookies) {}

    public function bootstrap(Request $request): JsonResponse
    {
        return response()->json(['csrf_token' => $request->session()->token()]);
    }

    public function password(Request $request): JsonResponse
    {
        $input = $request->validate(['email' => ['required', 'string', 'email'], 'password' => ['required', 'string']]);
        try {
            $pending = $this->sessions->beginPasswordLogin($input['email'], $input['password']);
        } catch (AuthorizationException) {
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        return response()->json(['attempt_id' => $pending['attempt_id'], 'requires_mfa' => $pending['requires_mfa']])
            ->withCookie($this->cookies->issue($request, $pending['credential'], DashboardCookie::PendingLogin));
    }

    public function passkeyChallenge(Request $request): JsonResponse
    {
        $challenge = $this->sessions->challengePasskeyLogin();

        return response()->json(['challenge_id' => $challenge['challenge_id'], 'options' => WebAuthn::toBrowserArray($challenge['options'])])
            ->withCookie($this->cookies->issue($request, $challenge['credential'], DashboardCookie::PasskeyChallenge));
    }

    public function passkey(DashboardPasskeyLoginRequest $request): JsonResponse
    {
        try {
            $pending = $this->sessions->beginPasskeyLogin($request->integer('challenge_id'),
                $this->cookies->credential($request, DashboardCookie::PasskeyChallenge) ?? '', $request->credential());
        } catch (AuthorizationException) {
            throw ValidationException::withMessages(['credential' => __('Restart Dashboard authentication.')]);
        }

        return response()->json(['attempt_id' => $pending['attempt_id'], 'requires_mfa' => $pending['requires_mfa']])
            ->withCookie($this->cookies->issue($request, $pending['credential'], DashboardCookie::PendingLogin))
            ->withCookie($this->cookies->forget($request, DashboardCookie::PasskeyChallenge));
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
                $this->cookies->credential($request, DashboardCookie::PendingLogin) ?? '',
                $input['code'] ?? null, $input['recovery_code'] ?? null, $this->cookies->credential($request));
        } catch (AuthorizationException) {
            throw ValidationException::withMessages(['code' => __('Verify your code or restart Dashboard authentication.')]);
        }

        return response()->noContent()
            ->withCookie($this->cookies->issue($request, $credential))
            ->withCookie($this->cookies->forget($request, DashboardCookie::PendingLogin));
    }
}
