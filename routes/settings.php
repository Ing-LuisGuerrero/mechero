<?php

use App\Http\Controllers\EmployeeLifecycleController;
use App\Http\Controllers\Settings\EmploymentOfferController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\ReactivationResponseController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\ServicePinController;
use App\Http\Controllers\Teams\TeamController;
use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->middleware('throttle:6,1')->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/appearance')->name('appearance.edit');

    Route::get('settings/teams', [TeamController::class, 'index'])->name('teams.index');
    Route::post('settings/teams', [TeamController::class, 'store'])->name('teams.store');
    Route::get('settings/teams/{restaurant}/service-pin', [ServicePinController::class, 'edit'])->name('service-pin.edit');
    Route::put('settings/teams/{restaurant}/service-pin', [ServicePinController::class, 'update'])->middleware('throttle:6,1')->name('service-pin.update');
    Route::get('settings/teams/{restaurant}/leave', [EmployeeLifecycleController::class, 'reviewDeparture'])->name('teams.departure');
    Route::delete('settings/teams/{restaurant}/leave', [EmployeeLifecycleController::class, 'leave'])->name('teams.leave');

    Route::get('settings/offers/{offer}', [EmploymentOfferController::class, 'show'])->whereNumber('offer')->name('offers.show');
    Route::post('settings/offers/{offer}', [EmploymentOfferController::class, 'respond'])->whereNumber('offer')->name('offers.respond');
    Route::get('settings/reactivations/{id}', [ReactivationResponseController::class, 'show'])->whereNumber('id')->name('reactivation-response.show');
    Route::post('settings/reactivations/{id}', [ReactivationResponseController::class, 'respond'])->whereNumber('id')->name('reactivation-response.respond');

    Route::middleware(EnsureTeamMembership::class)->group(function () {
        Route::get('settings/teams/{team}', [TeamController::class, 'edit'])->name('teams.edit');
        Route::patch('settings/teams/{team}', [TeamController::class, 'update'])->name('teams.update');
        Route::post('settings/teams/{team}/switch', [TeamController::class, 'switch'])->name('teams.switch');
    });
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
