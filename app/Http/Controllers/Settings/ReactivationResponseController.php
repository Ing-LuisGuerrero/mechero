<?php

namespace App\Http\Controllers\Settings;

use App\Exceptions\ReactivationAttemptConflict;
use App\Exceptions\ReactivationExpired;
use App\Http\Controllers\Controller;
use App\Services\EmployeeReactivations;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ReactivationResponseController extends Controller
{
    public function __construct(private EmployeeReactivations $reactivations) {}

    public function show(Request $request, int $id): Response
    {
        return Inertia::render('settings/reactivation', $this->reactivations->review($request->user(), $id));
    }

    public function respond(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|string|size:64', 'decision' => 'required|in:accept,decline']);
        $back = to_route('reactivation-response.show', $id);
        try {
            $this->reactivations->respond($request->user(), $id, $data['revision'], accept: $data['decision'] === 'accept');
        } catch (ReactivationAttemptConflict) {
            abort(409);
        } catch (ReactivationExpired $error) {
            throw ValidationException::withMessages(['decision' => $error->getMessage()]);
        } catch (DomainException $error) {
            return $back->withErrors(['decision' => $error->getMessage()]);
        }

        return $back;
    }
}
