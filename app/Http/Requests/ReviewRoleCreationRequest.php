<?php

namespace App\Http\Requests;

use App\Enums\AccessPermission;
use App\Enums\ExecutionLevel;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewRoleCreationRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $custom = $this->input('template') === RoleTemplate::CustomService->value;
        $permissions = array_column([...AccessPermission::SERVICE_ROLE_GRANTS, AccessPermission::ViewTickets], 'value');
        $branch = ['integer:strict', 'min:1', 'distinct'];
        $grantBranches = [];
        // Two permissions may name the same branch. Enforce distinct IDs within each grant.
        foreach ($permissions as $permission) {
            $grantBranches["grants.$permission.branches.*"] = $branch;
        }

        return [
            'template' => ['required', Rule::enum(RoleTemplate::class)],
            'scope' => $custom ? ['missing'] : ['required', Rule::enum(PermissionScope::class)],
            'branches' => $custom ? ['missing'] : ['present', 'list'],
            'branches.*' => $branch,
            'grants' => $custom ? ['required', Rule::array($permissions)] : ['missing'],
            'grants.*' => ['array:scope,branches,stations,level'],
            'grants.*.level' => ['sometimes', Rule::enum(ExecutionLevel::class)],
            'grants.*.scope' => ['required', Rule::enum(PermissionScope::class)],
            'grants.*.branches' => ['present', 'list'],
            ...$grantBranches,
            'grants.tickets:view.stations' => ['sometimes', 'array'],
            'grants.tickets:view.stations.*' => ['required', 'string'],
            'name' => ['sometimes', 'required', 'string'],
        ];
    }
}
