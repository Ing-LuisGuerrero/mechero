<?php

namespace App\Http;

use App\Enums\DashboardCookie;
use Illuminate\Http\Request;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;

/** Cookie transport only; issuance and revocation belong to DashboardSessions. */
class DashboardCookies
{
    public function sessionBinding(#[SensitiveParameter] string $credential): string
    {
        return hash_hmac('sha256', 'dashboard-session', $credential);
    }

    public function credential(Request $request, DashboardCookie $purpose = DashboardCookie::Session): ?string
    {
        if (! $this->allowsTransport($request)) {
            return null;
        }

        $credential = $request->cookie($this->name($request, $purpose));

        return is_string($credential) && preg_match('/\A[a-f0-9]{64}\z/', $credential) === 1 ? $credential : null;
    }

    public function issue(Request $request, #[SensitiveParameter] string $credential, DashboardCookie $purpose = DashboardCookie::Session): HttpCookie
    {
        abort_unless($this->allowsTransport($request), 400, 'Dashboard authentication requires HTTPS.');

        // Laravel's web middleware encrypts this cookie. Database deadlines,
        // not browser persistence or the account session, govern its validity.
        // Construct the framework cookie directly: CookieJar would inherit the
        // account cookie's domain even when passed null or an empty string.
        return HttpCookie::create($this->name($request, $purpose), $credential, expire: 0, path: '/', domain: null,
            secure: $request->isSecure(), httpOnly: true, raw: false, sameSite: 'lax');
    }

    /** Call only after ending the server credential; clearing a cookie is not revocation. */
    public function forget(Request $request, DashboardCookie $purpose = DashboardCookie::Session): HttpCookie
    {
        return $this->issue($request, '', $purpose)->withExpires(1);
    }

    private function name(Request $request, DashboardCookie $purpose): string
    {
        return $request->isSecure() ? '__Host-mechero_'.$purpose->value : 'mechero_'.$purpose->value.'_local';
    }

    public function allowsTransport(Request $request): bool
    {
        return $request->isSecure() || (app()->environment(['local', 'testing'])
            && config('auth.guards.dashboard.allow_insecure_cookies') === true);
    }
}
