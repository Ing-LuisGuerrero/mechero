<?php

use App\Http\Controllers\AccountSessionController;
use App\Http\Controllers\AreaLoginController;
use App\Http\Controllers\DelegationController;
use App\Http\Controllers\EmployeeAccessController;
use App\Http\Controllers\EmployeeInvitationController;
use App\Http\Controllers\EmployeeLifecycleController;
use App\Http\Controllers\EstablishmentController;
use App\Http\Controllers\PersonalServiceController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PublicMenuController;
use App\Http\Controllers\ReactivationController;
use App\Http\Controllers\RoleAssignmentController;
use App\Http\Controllers\RoleCreationController;
use App\Http\Controllers\TerminalController;
use App\Http\Controllers\TerminalModeController;
use App\Http\Controllers\TerminalSessionController;
use App\Http\Middleware\EnsureDashboardAccess;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LimitTerminalTraffic;
use App\Http\Middleware\SetTeamUrlDefaults;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::inertia('/', 'welcome')->name('home');

Route::prefix('terminal')->name('terminal.')->withoutMiddleware(SetTeamUrlDefaults::class)
    ->middleware(LimitTerminalTraffic::class)
    ->controller(TerminalModeController::class)->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('enter', 'switchMode')->name('enter');
        Route::post('leave', 'switchMode')->name('leave');
        Route::get('pairing', 'pairing')->name('pairing');
        Route::post('pairing', 'pairing')->name('start');
        Route::post('pairing/cancel', 'pairing')->name('cancel');
        Route::post('pairing/complete', 'pairing')->name('complete');
        Route::inertia('service', 'auth/terminal-service')->name('service');
        Route::get('screen', TerminalSessionController::class)->name('screen');
        Route::get('tickets', TerminalSessionController::class)->name('tickets');
        Route::get('bills/{visit}/history', TerminalSessionController::class)->whereNumber('visit')->name('history');
        Route::post('unlock', TerminalSessionController::class)->name('unlock');
        Route::post('activity', TerminalSessionController::class)->name('activity');
        Route::post('bills', TerminalSessionController::class)->name('bills');
        Route::post('approvals', TerminalSessionController::class)->name('approvals');
        Route::post('orders', TerminalSessionController::class)->name('orders');
        Route::post('lock', TerminalSessionController::class)->name('lock');
    });

Route::get('login', [AccountSessionController::class, 'show'])->middleware('auth.session')->withoutMiddleware(SetTeamUrlDefaults::class)->name('login');
Route::get('service-login', [AreaLoginController::class, 'show'])->withoutMiddleware(SetTeamUrlDefaults::class)->name('service-sign-in');
Route::get('dashboard-login', fn () => to_route('login', ['dashboard' => 1, ...request()->only('restaurant', 'section')]))
    ->withoutMiddleware(SetTeamUrlDefaults::class)->name('dashboard-sign-in');

Route::withoutMiddleware([HandleInertiaRequests::class, SetTeamUrlDefaults::class])->group(function () {
    Route::prefix('service-auth')->name('service-login.')
        ->controller(AreaLoginController::class)->group(function () {
            Route::get('/', 'bootstrap')->name('bootstrap');
            Route::withoutMiddleware([StartSession::class, ShareErrorsFromSession::class])->group(function () {
                Route::get('session', 'session')->name('session');
                Route::post('session', 'session')->name('activity');
                Route::delete('session', 'destroy')->name('sign-out');
            });
            Route::post('password', 'password')->middleware('throttle:service-password')->name('password');
            Route::post('passkey-challenge', 'passkeyChallenge')->middleware('throttle:service-passkeys')->name('passkey-challenge');
            Route::post('passkey', 'passkey')->middleware('throttle:service-passkeys')->name('passkey');
            Route::post('complete', 'complete')->middleware('throttle:service-two-factor')->name('complete');
            Route::delete('pending', 'cancelPending')->middleware('throttle:service-cancel')->name('cancel-pending');
            Route::delete('passkey-challenge', 'cancelPasskey')->middleware('throttle:service-cancel')->name('cancel-passkey');
        });
});

Route::withoutMiddleware(SetTeamUrlDefaults::class)->controller(PersonalServiceController::class)->group(function () {
    Route::get('service', 'show')->name('service.index');
    Route::get('service/restaurants/{restaurant}/branches', 'show')->name('service.branches');
    Route::get('service/{restaurant}/branches/{branch}', 'show')->whereNumber('branch')->name('service.branch');
    Route::get('service/{restaurant}/branches/{branch}/bills', 'bills')->whereNumber('branch')->name('service.floor')
        ->withoutMiddleware([HandleInertiaRequests::class, StartSession::class, ShareErrorsFromSession::class]);
    Route::get('service/{restaurant}/branches/{branch}/bills/{visit}/history', 'bills')->whereNumber(['branch', 'visit'])->name('service.history')
        ->withoutMiddleware([HandleInertiaRequests::class, StartSession::class, ShareErrorsFromSession::class]);
    Route::get('service/{restaurant}/branches/{branch}/tickets', 'bills')->whereNumber('branch')->name('service.tickets')
        ->withoutMiddleware([HandleInertiaRequests::class, StartSession::class, ShareErrorsFromSession::class]);
    Route::post('service/{restaurant}/branches/{branch}/bills', 'bills')->whereNumber('branch')->name('service.bills');
    Route::post('service/{restaurant}/branches/{branch}/approvals', 'bills')->whereNumber('branch')->name('service.approvals')->middleware(LimitTerminalTraffic::class);
    Route::post('service/{restaurant}/branches/{branch}/orders', 'bills')->whereNumber('branch')->name('service.orders');
});

Route::get('{current_team}/menu/{branch:slug}', PublicMenuController::class)->scopeBindings()->name('menu.show');

Route::inertia('dashboard', 'auth/restaurants')
    ->withoutMiddleware(SetTeamUrlDefaults::class)->middleware(['auth.session', EnsureDashboardAccess::class])->name('restaurants');

Route::prefix('{current_team}')
    ->withoutMiddleware(SetTeamUrlDefaults::class)->middleware(['auth.session', EnsureDashboardAccess::class])
    ->group(function () {
        Route::inertia('dashboard', 'dashboard')->name('dashboard');
        Route::prefix('establishment')->name('establishment.')->scopeBindings()->controller(EstablishmentController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('withdraw', 'availability')->name('withdraw');
            Route::post('reactivate', 'availability')->name('reactivate');
            Route::put('region', 'region')->name('region');
            Route::put('business', 'business')->name('business');
            Route::post('branches', 'store')->name('store');
            Route::put('branches/{branch:slug}/location', 'location')->name('location');
            Route::put('branches/{branch:slug}/hours', 'hours')->name('hours');
            Route::put('branches/{branch:slug}/modes', 'modes')->name('modes');
            Route::post('branches/{branch:slug}/tables/draft', 'tableDraft')->name('tableDraft');
            Route::post('branches/{branch:slug}/tables/apply', 'applyTable')->name('applyTable');
            Route::post('branches/{branch:slug}/tables/{table}/name/confirm', 'confirmTableName')->name('confirmTableName');
            Route::delete('branches/{branch:slug}/tables/{table}/name/queue', 'unqueueTableName')->name('unqueueTableName');
            Route::put('branches/{branch:slug}/tables/{table}/capacity', 'tableCapacityDraft')->name('tableCapacityDraft');
            Route::post('branches/{branch:slug}/tables/{table}/capacity/confirm', 'confirmTableCapacity')->name('confirmTableCapacity');
            Route::delete('branches/{branch:slug}/tables/{table}/capacity/queue', 'unqueueTableCapacity')->name('unqueueTableCapacity');
            Route::put('branches/{branch:slug}/tables/{table}/availability', 'tableAvailability')->name('tableAvailability');
            Route::post('branches/{branch:slug}/tables/{table}/queue', 'tableQueue')->name('queueTable');
            Route::delete('branches/{branch:slug}/tables/{table}/queue', 'tableQueue')->name('unqueueTable');
            Route::post('branches/{branch:slug}/zones/draft', 'zoneDraft')->name('zoneDraft');
            Route::delete('branches/{branch:slug}/zones/{zone}/draft', 'discardZoneDraft')->name('discardZoneDraft');
            Route::post('branches/{branch:slug}/zones/{zone}/confirm', 'confirmZone')->name('confirmZone');
            Route::delete('branches/{branch:slug}/zones/{zone}/queue', 'unqueueZone')->name('unqueueZone');
            Route::post('branches/{branch:slug}/tables/{table}/zone/draft', 'tableZoneDraft')->name('tableZoneDraft');
            Route::post('branches/{branch:slug}/tables/{table}/zone/confirm', 'confirmTableZone')->name('confirmTableZone');
            Route::delete('branches/{branch:slug}/tables/{table}/zone/queue', 'unqueueTableZone')->name('unqueueTableZone');
            Route::post('branches/{branch:slug}/work-areas/draft', 'workAreaDraft')->name('workAreaDraft');
            Route::post('branches/{branch:slug}/work-areas/{workArea}/apply', 'applyWorkArea')->name('applyWorkArea');
            Route::post('branches/{branch:slug}/work-areas/{workArea}/queue', 'workAreaQueue')->name('queueWorkArea');
            Route::delete('branches/{branch:slug}/work-areas/{workArea}/queue', 'workAreaQueue')->name('unqueueWorkArea');
            Route::post('branches/{branch:slug}/area-assignments/draft', 'areaAssignmentDraft')->name('areaAssignmentDraft');
            Route::post('branches/{branch:slug}/area-assignments/{areaAssignment}/apply', 'applyAreaAssignment')->name('applyAreaAssignment');
            Route::post('branches/{branch:slug}/area-assignments/{areaAssignment}/queue', 'areaAssignmentQueue')->name('queueAreaAssignment');
            Route::delete('branches/{branch:slug}/area-assignments/{areaAssignment}/queue', 'areaAssignmentQueue')->name('unqueueAreaAssignment');
            Route::post('branches/{branch:slug}/resource-cutoff', 'resourceCutoff')->name('resourceCutoff');
            Route::post('branches/{branch:slug}/activate', 'activate')->name('activate');
            Route::post('branches/{branch:slug}/suspend', 'suspend')->name('suspend');
            Route::post('branches/{branch:slug}/close', 'close')->name('close');
            Route::post('branches/{branch:slug}/reopen', 'reopen')->name('reopen');
            Route::put('branches/{branch:slug}/headquarters', 'headquarters')->name('headquarters');
            Route::patch('branches/{branch:slug}', 'renameBranch')->name('renameBranch');
            Route::patch('/', 'rename')->name('rename');
        });
        Route::inertia('terminals', 'terminals')->name('terminal-management');
        Route::prefix('branches/{branch}/terminals')->whereNumber('branch')->name('terminals.')
            ->controller(TerminalController::class)->withoutMiddleware(HandleInertiaRequests::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('pair', 'pair')->middleware(LimitTerminalTraffic::class)->name('pair');
                Route::post('confirm', 'pair')->middleware(LimitTerminalTraffic::class)->name('confirm');
                Route::get('{terminal}/revocation', 'revocation')->whereNumber('terminal')->name('review');
                Route::delete('{terminal}', 'revocation')->whereNumber('terminal')->name('revoke');
            });
        Route::get('employees', [EmployeeAccessController::class, 'employees'])->name('employees');
        Route::get('employees/{membership}/owner-note', [EmployeeLifecycleController::class, 'note'])
            ->whereNumber('membership')->withoutMiddleware(HandleInertiaRequests::class)->name('owner-note');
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

Route::middleware('auth.session')->group(__DIR__.'/settings.php');
