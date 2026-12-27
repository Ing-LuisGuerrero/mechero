<?php

namespace App\Http\Controllers;

use App\Data\RoleDefinition;
use App\Enums\AccessPermission;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\Team;
use App\Services\EmployeeAccessDirectory;
use App\Services\RoleAdministration;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class RoleCreationController extends Controller
{
    public function __construct(private RoleAdministration $roles) {}

    public function review(Request $request, Team $current_team): JsonResponse
    {
        $custom = $request->input('template') === RoleTemplate::CustomService->value;
        $branch = ['integer:strict', 'min:1', 'distinct'];
        $data = $request->validate([
            'template' => ['required', Rule::enum(RoleTemplate::class)],
            'scope' => $custom ? ['missing'] : ['required', Rule::enum(PermissionScope::class)],
            'branches' => $custom ? ['missing'] : ['present', 'list'],
            'branches.*' => $branch,
            'grants' => $custom ? ['required', Rule::array(array_column([...AccessPermission::SERVICE_ROLE_GRANTS, AccessPermission::ViewTickets], 'value'))] : ['missing'],
            'grants.*' => ['array:scope,branches,stations'],
            'grants.*.scope' => ['required', Rule::enum(PermissionScope::class)],
            'grants.*.branches' => ['present', 'list'],
            'grants.service:access.branches.*' => $branch,
            'grants.floor:view.branches.*' => $branch,
            'grants.bills:view.branches.*' => $branch,
            'grants.bills:open.branches.*' => $branch,
            'grants.bills:update-guests.branches.*' => $branch,
            'grants.orders:take.branches.*' => $branch,
            'grants.bills:view-own-history.branches.*' => $branch,
            'grants.bills:view-any-history.branches.*' => $branch,
            'grants.tickets:view.branches.*' => $branch,
            'grants.tickets:view.stations' => ['sometimes', 'array'],
            'grants.tickets:view.stations.*' => ['required', 'string'],
            'name' => ['sometimes', 'required', 'string'],
        ]);
        $scope = $data['grants'] ?? PermissionScope::from($data['scope']);
        try {
            $review = $this->roles->reviewCreation($current_team, $request->user(),
                RoleTemplate::from($data['template']), $scope, $data['branches'] ?? [], $data['name'] ?? null);
        } catch (DomainException|InvalidArgumentException $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }

        $definition = $review['definition'];
        // Seal the inputs, not the authority. Confirmation reconstructs the current grants.
        $ticket = Crypt::encryptString(json_encode([
            'role_context' => $request->header('X-Dashboard-Context'),
            'attempt' => (string) Str::uuid(), 'revision' => $review['revision'],
            'name' => $definition->name, 'template' => $definition->template,
            'scope' => $scope, 'branches' => $data['branches'] ?? [],
        ], JSON_THROW_ON_ERROR));

        return response()->json([
            'ticket' => $ticket, 'name' => $definition->name, 'template' => $definition->template,
            'area' => $review['area_entry'],
            'grants' => EmployeeAccessDirectory::grantView($definition->grants, $review['branches'], $current_team),
            'matches' => array_map(fn (array $match) => [
                ...$match, 'grants' => EmployeeAccessDirectory::grantView($match['grants'], $review['branches'], $current_team),
            ], $review['matches']),
        ]);
    }

    public function store(Request $request, Team $current_team): JsonResponse
    {
        $request->validate(['ticket' => ['required', 'string']]);
        if ($request->except('ticket') !== []) {
            return response()->json(['message' => 'Review changes before creating this role.'], 422);
        }
        try {
            $data = json_decode(Crypt::decryptString($request->input('ticket')), true);
        } catch (DecryptException) {
            $data = null;
        }
        if (($data['role_context'] ?? null) !== $request->header('X-Dashboard-Context')
            || ! ($template = RoleTemplate::tryFrom($data['template'] ?? ''))) {
            return response()->json(['message' => 'Review this role again before creating it.'], 422);
        }
        try {
            $scope = is_array($data['scope']) ? $data['scope'] : PermissionScope::from($data['scope']);
            $definition = new RoleDefinition($current_team->id, $data['name'], $template, $scope, $data['branches']);
            $role = $this->roles->create($current_team, $request->user(), $definition, $data['revision'], $data['attempt']);
        } catch (DomainException|InvalidArgumentException $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }

        return response()->json([
            'id' => $role->id, 'name' => $role->name, 'template' => $role->template,
            'grants' => EmployeeAccessDirectory::grantView($role->grants, $current_team->branchLabels(), $current_team),
        ]);
    }
}
