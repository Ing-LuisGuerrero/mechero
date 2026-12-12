<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\EmployeeInvitation;
use App\Models\Team;
use App\Services\EmployeeInvitations;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EmploymentOfferController extends Controller
{
    public function show(Request $request, int $offer, EmployeeInvitations $invitations): Response
    {
        $restaurant = $this->restaurant($request, $offer);
        Inertia::encryptHistory();

        return Inertia::render('settings/employment-offer', [
            'id' => $offer,
            'offer' => $invitations->review($restaurant, $request->user(), $offer),
        ]);
    }

    public function respond(Request $request, int $offer, EmployeeInvitations $invitations): RedirectResponse
    {
        $restaurant = $this->restaurant($request, $offer);
        $data = $request->validate(['revision' => 'required|string|size:64', 'decision' => 'required|in:accept,decline']);
        $review = to_route('offers.show', $offer);
        try {
            $invitations->respond($restaurant, $request->user(), $offer, $data['revision'], $data['decision'] === 'accept');
        } catch (DomainException $exception) {
            return $review->withErrors(['decision' => $exception->getMessage()]);
        }

        return $review;
    }

    private function restaurant(Request $request, int $offer): Team
    {
        $invitation = EmployeeInvitation::query()->where('email', strtolower($request->user()->email))->findOrFail($offer);

        return Team::query()->findOrFail($invitation->restaurant_id);
    }
}
