<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Enums\AreaCookiePurpose;
use App\Http\DashboardCookies;
use App\Http\Middleware\CoordinateAccountSecurity;
use App\Http\PersonalServiceCookies;
use App\Http\Responses\PasskeyLoginResponse;
use App\Http\Responses\RegisterResponse;
use App\Http\Responses\TwoFactorLoginResponse;
use App\Models\DashboardLoginAttempt;
use App\Models\PersonalServiceLoginAttempt;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\RegisterResponse as RegisterResponseContract;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse as PasskeyLoginResponseContract;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PasskeyLoginResponseContract::class, PasskeyLoginResponse::class);
        $this->app->singleton(RegisterResponseContract::class, RegisterResponse::class);
        $this->app->singleton(TwoFactorLoginResponseContract::class, TwoFactorLoginResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();

        Event::listen(Login::class, static fn () => Inertia::flash('signedIn', true));
        Event::listen(TwoFactorAuthenticationChallenged::class, [CoordinateAccountSecurity::class, 'challenged']);
        Event::listen(ValidTwoFactorAuthenticationCodeProvided::class, [CoordinateAccountSecurity::class, 'consumeLogin']);
        Passkeys::authorizeLoginUsing(static function (Request $request, PasskeyUser $user, Passkey $passkey): bool {
            if (! $user instanceof User) {
                return false;
            }
            if (! $user->hasEnabledTwoFactorAuthentication()) {
                return true;
            }

            // Stop before the package logs in or issues a remember cookie.
            $request->session()->put(['login.id' => $user->id, 'login.remember' => $request->boolean('remember'), 'login.passkey' => $passkey->id]);
            TwoFactorAuthenticationChallenged::dispatch($user);
            throw new HttpResponseException($request->wantsJson()
                ? response()->json(['redirect' => route('two-factor.login')])
                : to_route('two-factor.login'));
        });
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn () => Inertia::render('auth/register'));

        Fortify::twoFactorChallengeView(fn (Request $request) => Inertia::render('auth/two-factor-challenge', [
            'attempt' => $request->session()->get('login.attempt'),
        ]));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            $credentialId = $request->input('credential.id');

            return Limit::perMinute(10)->by(
                ($credentialId ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });

        // Inherit the starter kit's current budgets, with area-specific keys.
        // Wider abuse tuning is separate from this transport integration.
        foreach (['dashboard' => [DashboardCookies::class, DashboardLoginAttempt::class], 'service' => [PersonalServiceCookies::class, PersonalServiceLoginAttempt::class]] as $area => [$cookies, $attempt]) {
            RateLimiter::for("$area-password", function (Request $request) {
                $email = $request->input('email');

                return Limit::perMinute(5)->by(Str::transliterate(Str::lower(is_string($email) ? $email : '').'|'.$request->ip()));
            });
            RateLimiter::for("$area-passkeys", fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
            RateLimiter::for("$area-cancel", fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
            RateLimiter::for("$area-two-factor", function (Request $request) use ($cookies, $attempt) {
                $credential = $this->app->make($cookies)->credential($request, AreaCookiePurpose::PendingLogin);
                $userId = $credential === null ? null : $attempt::query()
                    ->where('credential_hash', hash('sha256', $credential))->value('user_id');

                return Limit::perMinute(5)->by($userId === null ? 'unknown|'.$request->ip() : 'actor|'.$userId);
            });
        }
    }
}
