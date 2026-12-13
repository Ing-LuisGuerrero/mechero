<?php

namespace App\Http\Middleware;

use App\Enums\DashboardDestination;
use App\Models\User;
use App\Services\DatabaseClock;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

class CoordinateAccountSecurity
{
    public function __construct(private DatabaseClock $clock) {}

    public function challenged(TwoFactorAuthenticationChallenged $event): void
    {
        $attempt = (string) Str::uuid();
        DB::table('account_login_attempts')->insert([
            'id' => $attempt, 'user_id' => $event->user->id,
            'passkey_id' => request()->session()->pull('login.passkey'),
            'security_fingerprint' => $event->user->loginFingerprint(),
            'expires_at' => $this->clock->now()->addMinutes(5)->format('Y-m-d H:i:s.u'),
        ]);
        request()->session()->put('login.attempt', $attempt);
        request()->session()->put('login.query', DashboardDestination::loginQuery(request()));
    }

    private function restartLogin(Request $request): string
    {
        $query = $request->session()->get('login.query', []);
        $request->session()->forget('login');

        return route('login', $query);
    }

    /** Fortify fires this after consuming recovery but before logging in. */
    public function consumeLogin(): void
    {
        $attempt = request()->session()->pull('login.attempt');
        if (! DB::table('account_login_attempts')->where('id', $attempt)
            ->where('expires_at', '>', $this->clock->now()->format('Y-m-d H:i:s.u'))->delete()) {
            throw new HttpResponseException(response('', 409)->header('X-Inertia-Location', $this->restartLogin(request())));
        }
    }

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $resetsPassword = $request->routeIs('password.update');
        $completesAccountMfa = $request->routeIs('two-factor.login', 'two-factor.login.store');
        $managesSecurity = $request->routeIs(
            'two-factor.enable', 'two-factor.confirm', 'two-factor.disable',
            'two-factor.regenerate-recovery-codes', 'passkey.store', 'passkey.destroy',
        );
        if (! $resetsPassword && ! $completesAccountMfa && ! $managesSecurity) {
            return $next($request);
        }

        return DB::transaction(function () use ($request, $next, $resetsPassword, $completesAccountMfa, $managesSecurity): Response {
            // Coordinate with Dashboard issuance, recovery consumption and
            // protected work before any credential/attempt/passkey lock.
            $query = User::query()->lockForUpdate();
            if ($resetsPassword) {
                $email = $request->input(Fortify::email());
                $current = is_string($email) ? $query->where('email', config('fortify.lowercase_usernames') ? Str::lower($email) : $email)->first() : null;
            } else {
                $id = $completesAccountMfa ? $request->session()->get('login.id') : $request->user('web')?->id;
                $current = $id === null ? null : $query->whereKey($id)->first();
            }
            if ($managesSecurity && $current !== null) {
                Auth::guard('web')->setUser($current);
            }
            if ($completesAccountMfa) {
                $attempt = $request->session()->get('login.attempt');
                if ($request->isMethod('POST') && $request->input('attempt') !== $attempt) {
                    // The session now belongs to a newer challenge in another tab.
                    return to_route('login', DashboardDestination::loginQuery($request));
                }
                $proof = DB::table('account_login_attempts')->where('id', $attempt)->where('user_id', $current?->id)->lockForUpdate()->first();
                if (! $current || ! $proof || ! hash_equals($proof->security_fingerprint, $current->loginFingerprint())
                    || $this->clock->now()->gte($proof->expires_at)) {
                    return redirect($this->restartLogin($request));
                }
            }

            $response = $next($request);
            // Laravel's routing pipeline can render an exception before it
            // reaches us. Error responses must not commit partial security work.
            if ($response->getStatusCode() >= 400) {
                throw new HttpResponseException($response);
            }

            return $response;
        });
    }
}
