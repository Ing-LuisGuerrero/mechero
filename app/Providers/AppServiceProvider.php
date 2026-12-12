<?php

namespace App\Providers;

use App\Http\DashboardCookies;
use App\Http\PersonalServiceCookies;
use App\Models\Team;
use App\Models\User;
use App\Services\DashboardSessions;
use App\Services\PersonalServiceSessions;
use App\Tenancy\RestaurantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(RestaurantContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Route::model('current_team', Team::class);

        foreach ([DashboardCookies::class => DashboardSessions::class, PersonalServiceCookies::class => PersonalServiceSessions::class] as $cookies => $sessions) {
            Auth::viaRequest($cookies::AREA, function (Request $request) use ($cookies, $sessions): ?User {
                $credential = app($cookies)->credential($request);
                if ($credential === null) {
                    return null;
                }

                try {
                    return app($sessions)->authenticatedUser($credential);
                } catch (AuthorizationException) {
                    return null;
                }
            });
        }

        $this->configureDefaults();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
