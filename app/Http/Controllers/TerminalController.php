<?php

namespace App\Http\Controllers;

use App\Enums\AccessPermission;
use App\Models\Branch;
use App\Models\ServiceTerminal;
use App\Models\Team;
use App\Services\DatabaseClock;
use App\Services\EffectivePermissions;
use App\Services\TerminalPairing;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** EnsureDashboardAccess holds the restaurant lock and verifies current Dashboard entry. */
class TerminalController extends Controller
{
    public function __construct(private EffectivePermissions $permissions, private DatabaseClock $clock) {}

    public function pair(Request $request, Team $current_team, int $branch, TerminalPairing $pairing): JsonResponse
    {
        abort_unless($request->isSecure() || app()->isLocal(), 400);
        $data = $request->validate(['code' => 'required|string|size:12|alpha_num:ascii', 'name' => 'required|string|max:80']);
        $confirmation = $request->routeIs('terminals.confirm') ? $request->validate([
            'revision' => 'required|string|size:64', 'identifier' => 'required|string|digits:6',
            'password' => 'required|string', 'confirmed' => 'accepted',
            'factor' => 'nullable|string|digits:6|prohibits:recovery_code', 'recovery_code' => 'nullable|string|max:255|prohibits:factor',
        ]) : [];

        return response()->json($pairing->review($current_team, $request->user(), $request->attributes->get('dashboardSessionId'),
            $branch, strtoupper($data['code']), $data['name'], $confirmation));
    }

    public function index(Request $request, Team $current_team, int $branch): JsonResponse
    {
        $target = $current_team->branches()->findOrFail($branch);
        abort_unless($this->permissions->has($current_team, $request->user(), AccessPermission::ViewTerminals, $target), 403);
        $now = $this->clock->now();
        $terminals = ServiceTerminal::query()->where('branch_id', $branch)->orderBy('id')->get()
            ->filter(fn (ServiceTerminal $device) => $device->visibleAt($now))
            ->map(fn (ServiceTerminal $device) => $this->details($device, $target, $now))->values();

        return response()->json(['terminals' => $terminals]);
    }

    public function revocation(Request $request, Team $current_team, int $branch, int $terminal): JsonResponse
    {
        $target = $current_team->branches()->findOrFail($branch);
        abort_unless($this->permissions->has($current_team, $request->user(), AccessPermission::RevokeTerminals, $target), 403);
        $device = ServiceTerminal::query()->where('branch_id', $branch)->findOrFail($terminal);
        $now = $this->clock->now();
        abort_unless($device->visibleAt($now), 404);
        $details = $this->details($device, $target, $now);
        if ($details['status'] !== 'authorized') {
            return response()->json($details);
        }
        $revision = hash_hmac('sha256', json_encode(['revoke', $request->attributes->get('dashboard')['binding'],
            $current_team->name, $details, $device->credential_hash], JSON_THROW_ON_ERROR), config('app.key'));
        if ($request->routeIs('terminals.review')) {
            return response()->json($details + ['restaurant' => $current_team->name, 'revision' => $revision]);
        }
        $data = $request->validate(['confirmed' => 'accepted', 'revision' => 'required|string|size:64']);
        abort_unless(hash_equals($revision, $data['revision']), 409, 'Review the terminal again.');
        $device->revoked_at = $now;
        $device->credential_hash = null;
        $device->browser_hash = null;
        $device->save();
        DB::table('terminal_employee_sessions')->where('terminal_id', $device->id)->delete();

        return response()->json($this->details($device, $target, $now));
    }

    /** @return array<string, mixed> */
    private function details(ServiceTerminal $device, Branch $branch, CarbonImmutable $now): array
    {
        return ['id' => $device->id, 'name' => $device->name, 'branch' => ['id' => $branch->id, 'name' => $branch->label()],
            'status' => $device->status($now), 'authorized_at' => $device->authorized_at, 'expires_at' => $device->expiresAt()];
    }
}
