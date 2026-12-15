<?php

namespace App\Http\Controllers;

use App\Enums\DashboardDestination;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as Page;
use Laravel\Fortify\Features;

class AccountSessionController extends Controller
{
    public function show(Request $request): Page|RedirectResponse
    {
        $destination = DashboardDestination::fromLogin(DashboardDestination::loginQuery($request));
        if ($request->user()) {
            return redirect($destination ?? route('teams.index'));
        }

        return Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
            'destination' => $destination,
            'localHttp' => app()->isLocal() && ! $request->isSecure(),
        ]);
    }
}
