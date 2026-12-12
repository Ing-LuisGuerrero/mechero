<?php

namespace App\Http\Controllers\Settings;

use App\Exceptions\ServicePinUnavailable;
use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Rules\ServicePinSelection;
use App\Services\ManageServicePin;
use DomainException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ServicePinController extends Controller
{
    public function edit(Request $request, Team $restaurant, ManageServicePin $pins): Response
    {
        Inertia::encryptHistory();

        return Inertia::render('settings/service-pin', [
            'restaurant' => $restaurant->only('slug', 'name'),
            'review' => $pins->review($restaurant, $request->user(), $request->session()->getId()),
            'requiresMfa' => $request->user()->hasEnabledTwoFactorAuthentication(),
        ]);
    }

    public function update(Request $request, Team $restaurant, ManageServicePin $pins): RedirectResponse
    {
        $data = $request->validate([
            'attempt' => ['required', 'uuid'], 'revision' => ['required', 'string', 'size:64'],
            'service_pin' => ServicePinSelection::rules(), 'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'regex:/\A[0-9]{6}\z/', 'prohibits:recovery_code'],
            'recovery_code' => ['nullable', 'string', 'max:255', 'prohibits:code'],
        ]);
        try {
            $pins->save($restaurant, $request->user(), $request->session()->getId(), $data['attempt'], $data['revision'],
                $data['service_pin'], $data['password'], $data['code'] ?? null, $data['recovery_code'] ?? null);
        } catch (AuthenticationException) {
            return back()->withErrors(['password' => 'Could not verify your account. Check your credentials and try again.']);
        } catch (DomainException $error) {
            return back()->withErrors(['service_pin' => $error->getMessage()]);
        } catch (ServicePinUnavailable) {
            return back()->withErrors(['service_pin' => 'Service PINs are temporarily unavailable. Try again later.']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "Service PIN saved for {$restaurant->name}."]);

        return to_route('teams.index');
    }
}
