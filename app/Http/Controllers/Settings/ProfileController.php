<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Services\DeleteAccount;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request, DeleteAccount $deletion): Response
    {
        Inertia::encryptHistory();

        return Inertia::render('settings/profile', [
            'deletion' => fn () => $deletion->review($request->user(), $request->session()->getId()),
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request, DeleteAccount $deletion): RedirectResponse
    {
        $data = $request->validated();
        try {
            $deletion->confirm($request->user(), $request->session()->getId(), $data['attempt'], $data['revision'],
                $data['password'], $data['code'] ?? null, $data['recovery_code'] ?? null);
        } catch (AuthorizationException) {
            return back()->withErrors(['password' => 'Could not verify your account. Check your credentials and try again.']);
        } catch (DomainException $error) {
            return back()->withErrors(['revision' => $error->getMessage()]);
        }

        Auth::logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();
        Inertia::flash('accountDeleted', true);

        return redirect('/');
    }
}
