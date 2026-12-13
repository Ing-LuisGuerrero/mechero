<?php

namespace App\Http;

use App\Enums\AreaCookiePurpose;
use Illuminate\Http\Request;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;

abstract class PersonalAreaCookies
{
    public const string AREA = '';

    public function sessionBinding(#[SensitiveParameter] string $credential): string
    {
        return hash_hmac('sha256', static::AREA.'-session', $credential);
    }

    public function credential(Request $request, AreaCookiePurpose $purpose = AreaCookiePurpose::Session): ?string
    {
        if (! $this->allowsTransport($request)) {
            return null;
        }

        $credential = $request->cookie($this->name($request, $purpose));

        return is_string($credential) && preg_match('/\A[a-f0-9]{64}\z/', $credential) === 1 ? $credential : null;
    }

    public function issue(Request $request, #[SensitiveParameter] string $credential, AreaCookiePurpose $purpose = AreaCookiePurpose::Session): HttpCookie
    {
        abort_unless($this->allowsTransport($request), 400, 'Area authentication requires HTTPS.');

        // Laravel's web middleware encrypts this cookie. Database deadlines,
        // not browser persistence or the account session, govern its validity.
        // Construct the framework cookie directly: CookieJar would inherit the
        // account cookie's domain even when passed null or an empty string.
        return HttpCookie::create($this->name($request, $purpose), $credential, expire: 0, path: '/', domain: null,
            secure: $request->isSecure(), httpOnly: true, raw: false, sameSite: 'lax');
    }

    /** Call only after ending the server credential; clearing a cookie is not revocation. */
    public function forget(Request $request, AreaCookiePurpose $purpose = AreaCookiePurpose::Session): HttpCookie
    {
        return $this->issue($request, '', $purpose)->withExpires(1);
    }

    private function name(Request $request, AreaCookiePurpose $purpose): string
    {
        $name = 'mechero_'.static::AREA.$purpose->value;

        return $request->isSecure() ? '__Host-'.$name : $name.'_local';
    }

    public function allowsTransport(Request $request): bool
    {
        return $request->isSecure() || app()->isLocal()
            || (app()->environment('testing') && config('auth.guards.'.static::AREA.'.allow_insecure_cookies') === true);
    }
}
