<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\EmployeeInvitations;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EmploymentOfferController extends Controller
{
    public function __construct(private EmployeeInvitations $invitations) {}

    public function show(Request $request, int $offer): Response
    {
        $recipient = $request->user();
        $restaurant = $this->invitations->restaurantForRecipient($recipient, $offer);

        return Inertia::render('settings/employment-offer', [
            'id' => $offer,
            'offer' => $this->invitations->review($restaurant, $recipient, $offer),
        ]);
    }

    public function respond(Request $request, int $offer): RedirectResponse
    {
        $recipient = $request->user();
        $restaurant = $this->invitations->restaurantForRecipient($recipient, $offer);
        $data = $request->validate(['revision' => 'required|string|size:64', 'decision' => 'required|in:accept,decline']);
        $review = to_route('offers.show', $offer);
        try {
            $this->invitations->respond($restaurant, $recipient, $offer, $data['revision'], $data['decision'] === 'accept');
        } catch (DomainException $exception) {
            return $review->withErrors(['decision' => $exception->getMessage()]);
        }

        return $review;
    }
}
