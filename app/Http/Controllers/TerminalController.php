<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Services\TerminalAdministration;
use App\Services\TerminalPairing;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TerminalController extends Controller
{
    public function __construct(private TerminalAdministration $terminals) {}

    public function pair(Request $request, Team $current_team, int $branch, TerminalPairing $pairing): JsonResponse
    {
        abort_unless($request->isSecure() || app()->isLocal(), 400);
        $data = $request->validate(['code' => 'required|string|size:12|alpha_num:ascii', 'name' => 'required|string|max:80']);
        $confirmation = $request->routeIs('terminals.confirm') ? $request->validate([
            'revision' => 'required|string|size:64', 'identifier' => 'required|string|digits:6',
            'password' => 'required|string', 'confirmed' => 'accepted',
            'factor' => 'nullable|string|digits:6|prohibits:recovery_code', 'recovery_code' => 'nullable|string|max:255|prohibits:factor',
        ]) : [];

        return response()->json($pairing->review($current_team, $request->user(),
            $branch, strtoupper($data['code']), $data['name'], $confirmation));
    }

    public function index(Request $request, Team $current_team, int $branch): JsonResponse
    {
        return response()->json(['terminals' => $this->terminals->forBranch($current_team, $request->user(), $branch)]);
    }

    public function revocation(Request $request, Team $current_team, int $branch, int $terminal): JsonResponse
    {
        $confirmedRevision = $request->routeIs('terminals.revoke')
            ? fn (): string => $request->validate(['confirmed' => 'accepted', 'revision' => 'required|string|size:64'])['revision']
            : null;
        try {
            $details = $this->terminals->revocation(
                $current_team, $request->user(), $branch, $terminal, $request->attributes->get('dashboard')['binding'], $confirmedRevision,
            );
        } catch (DomainException $error) {
            abort(409, $error->getMessage());
        }

        return response()->json($details);
    }
}
