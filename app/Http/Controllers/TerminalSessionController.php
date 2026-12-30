<?php

namespace App\Http\Controllers;

use App\Http\ApprovalRequest;
use App\Http\OrderRequest;
use App\Http\SeatingInput;
use App\Http\TerminalCookies;
use App\Http\TicketSelection;
use App\Models\Branch;
use App\Models\Team;
use App\Services\TerminalSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class TerminalSessionController extends Controller
{
    public function __invoke(Request $request, TerminalCookies $cookies, TerminalSessions $sessions, ?int $visit = null): JsonResponse|Response
    {
        $device = $cookies->current($request);
        abort_unless($device !== null, 403);
        $proof = $cookies->proof($request, (string) $device->generation);
        $restaurant = Team::query()->whereIn('id', Branch::whereKey($device->branch_id)->select('restaurant_id'))->first();
        abort_unless($restaurant !== null, 403);

        if ($request->routeIs('terminal.unlock')) {
            $data = $request->validate(['selection' => 'required|string|size:64', 'service_pin' => 'required|string|digits:6']);
            $accepted = $sessions->unlock($restaurant, $proof, $data['selection'], $data['service_pin']);

            return response()->noContent($accepted ? 204 : 422);
        }

        $tickets = $request->routeIs('terminal.tickets') ? TicketSelection::from($request) : null;
        $screen = $request->isMethod('post') || $tickets || $visit !== null ? $request->validate(['screen' => 'required|uuid'])['screen'] : null;
        if ($request->routeIs('terminal.lock')) {
            $sessions->lock($restaurant, $proof, $screen);

            return response()->noContent();
        }

        $seating = match (true) {
            $request->routeIs('terminal.bills') => SeatingInput::from($request),
            $request->routeIs('terminal.approvals') => ApprovalRequest::from($request),
            default => null,
        };

        $order = $request->routeIs('terminal.orders') ? OrderRequest::from($request) : null;
        $automaticRetry = $order !== null && $request->boolean('automatic_retry');

        $result = $sessions->screen($restaurant, $proof, $screen, $seating, $order, $automaticRetry, $tickets, $visit);
        if ($tickets || $visit !== null) {
            abort_if($result['actor'] === null, 409);

            return response()->json($result['actor'][$tickets ? 'tickets' : 'history']);
        }

        return response()->json($result);
    }
}
