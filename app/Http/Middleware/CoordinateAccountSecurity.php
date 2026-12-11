<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

class CoordinateAccountSecurity
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $resetsPassword = $request->routeIs('password.update');
        $completesAccountMfa = $request->routeIs('two-factor.login.store');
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
