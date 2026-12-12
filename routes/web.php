<?php

use App\Http\Controllers\DashboardLoginController;
use App\Http\Controllers\DashboardSessionController;
use App\Http\Controllers\DelegationController;
use App\Http\Controllers\EmployeeAccessController;
use App\Http\Controllers\EmployeeInvitationController;
use App\Http\Controllers\EmployeeLifecycleController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PublicMenuController;
use App\Http\Controllers\ReactivationController;
use App\Http\Controllers\RoleAssignmentController;
use App\Http\Controllers\RoleCreationController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\TerminalController;
use App\Http\Middleware\EnsureDashboardAccess;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetTeamUrlDefaults;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::inertia('/', 'welcome')->name('home');

Route::get('dashboard-login', [DashboardLoginController::class, 'show'])
    ->withoutMiddleware(SetTeamUrlDefaults::class)->name('dashboard-sign-in');

Route::prefix('dashboard-auth')->name('dashboard-login.')
    ->withoutMiddleware([HandleInertiaRequests::class, SetTeamUrlDefaults::class])
    ->controller(DashboardLoginController::class)->group(function () {
        Route::get('/', 'bootstrap')->name('bootstrap');
        Route::controller(DashboardSessionController::class)
            ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class])->group(function () {
                Route::get('session', 'show')->name('session');
                Route::post('session', 'activity')->name('activity');
                Route::delete('session', 'destroy')->name('sign-out');
            });
        Route::post('password', 'password')->middleware('throttle:dashboard-password')->name('password');
        Route::post('passkey-challenge', 'passkeyChallenge')->middleware('throttle:dashboard-passkeys')->name('passkey-challenge');
        Route::post('passkey', 'passkey')->middleware('throttle:dashboard-passkeys')->name('passkey');
        Route::post('complete', 'complete')->middleware('throttle:dashboard-two-factor')->name('complete');
        Route::delete('pending', 'cancelPending')->middleware('throttle:dashboard-cancel')->name('cancel-pending');
        Route::delete('passkey-challenge', 'cancelPasskey')->middleware('throttle:dashboard-cancel')->name('cancel-passkey');
    });

Route::get('{current_team}/menu/{branch:slug}', PublicMenuController::class)->scopeBindings()->name('menu.show');

Route::inertia('dashboard', 'auth/restaurants')
    ->withoutMiddleware(SetTeamUrlDefaults::class)->middleware(EnsureDashboardAccess::class)->name('restaurants');

Route::prefix('{current_team}')
    ->withoutMiddleware(SetTeamUrlDefaults::class)->middleware(EnsureDashboardAccess::class)
    ->group(function () {
        Route::inertia('dashboard', 'dashboard')->name('dashboard');
        Route::inertia('terminals', 'terminals')->name('terminal-management');
        Route::prefix('branches/{branch}/terminals')->whereNumber('branch')->name('terminals.')
            ->controller(TerminalController::class)->withoutMiddleware(HandleInertiaRequests::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('{terminal}/revocation', 'revocation')->whereNumber('terminal')->name('review');
                Route::delete('{terminal}', 'revocation')->whereNumber('terminal')->name('revoke');
            });
        Route::get('employees', [EmployeeAccessController::class, 'employees'])->name('employees');
        Route::prefix('employees/{membership}/deactivate')->whereNumber('membership')->name('deactivation.')->controller(EmployeeLifecycleController::class)->group(function () {
            Route::get('/', 'review')->name('review');
            Route::post('/', 'store')->name('store');
        });
        Route::prefix('employees/{membership}/terminate')->whereNumber('membership')->name('termination.')->controller(EmployeeLifecycleController::class)->group(function () {
            Route::get('/', 'review')->name('review');
            Route::post('/', 'store')->name('store');
        });
        Route::prefix('employees/{membership}/reactivate')->whereNumber('membership')->name('reactivation.')->controller(ReactivationController::class)->group(function () {
            Route::get('/', 'edit')->name('edit');
            Route::post('/', 'update')->name('update');
        });
        Route::prefix('employees/invitations')->name('employee-invitations.')->controller(EmployeeInvitationController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::put('{invitation}', 'manage')->whereNumber('invitation')->name('replace');
            Route::post('{invitation}/resend', 'manage')->whereNumber('invitation')->name('resend');
            Route::delete('{invitation}', 'manage')->whereNumber('invitation')->name('cancel');
        });
        Route::prefix('employees/{membership}/roles')->whereNumber('membership')->name('assignments.')->controller(RoleAssignmentController::class)->group(function () {
            Route::get('/', 'edit')->name('edit');
            Route::put('{role}', 'change')->whereNumber('role')->name('assign');
            Route::delete('{role}', 'change')->whereNumber('role')->name('remove');
        });
        Route::get('employees/{membership}/delegation', [DelegationController::class, 'edit'])->whereNumber('membership')->name('delegation.edit');
        Route::put('employees/{membership}/delegation', [DelegationController::class, 'update'])->whereNumber('membership')->name('delegation.update');
        Route::get('roles', [EmployeeAccessController::class, 'roles'])->name('roles');
        Route::controller(RoleCreationController::class)->withoutMiddleware(HandleInertiaRequests::class)->group(function () {
            Route::post('roles/review', 'review')->name('role-creation.review');
            Route::post('roles', 'store')->name('role-creation.store');
        });
        Route::prefix('products')->name('products.')->scopeBindings()->controller(ProductController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('new', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::post('categories', 'storeCategory')->name('categories.store');
            Route::get('{product}', 'edit')->name('edit');
            Route::put('{product}', 'update')->name('update');
            Route::post('{product}/publish', 'publish')->name('publish');
            Route::delete('{product}/publication', 'unpublish')->name('unpublish');
        });
    });

Route::middleware(['auth'])->group(function () {
    Route::post('invitations/{invitation}/accept', [TeamInvitationController::class, 'accept'])->name('invitations.accept');
    Route::delete('invitations/{invitation}', [TeamInvitationController::class, 'decline'])->name('invitations.decline');
});

require __DIR__.'/settings.php';
