<?php

namespace App\Http\Controllers;

use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Http\Requests\ReviewRoleCreationRequest;
use App\Models\Team;
use App\Services\DashboardRoleCreation;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class RoleCreationController extends Controller
{
    public function __construct(private DashboardRoleCreation $creation) {}

    public function review(ReviewRoleCreationRequest $request, Team $current_team): JsonResponse
    {
        $data = $request->validated();
        try {
            $review = $this->creation->review(
                $current_team, $request->user(), $request->attributes->get('dashboard')['binding'],
                RoleTemplate::from($data['template']), $data['grants'] ?? PermissionScope::from($data['scope']),
                $data['branches'] ?? [], $data['name'] ?? null,
            );
        } catch (DomainException|InvalidArgumentException $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }

        return response()->json($review);
    }

    public function store(Request $request, Team $current_team): JsonResponse
    {
        $data = $request->validate(['ticket' => ['required', 'string']]);
        if ($request->except('ticket') !== []) {
            return response()->json(['message' => 'Review changes before creating this role.'], 422);
        }
        try {
            $role = $this->creation->confirm(
                $current_team, $request->user(), $request->attributes->get('dashboard')['binding'], $data['ticket'],
            );
        } catch (DomainException|InvalidArgumentException $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }

        return response()->json($role);
    }
}
