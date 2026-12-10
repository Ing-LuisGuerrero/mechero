<?php

namespace App\Data;

use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use InvalidArgumentException;

readonly class RoleDefinition
{
    public string $name;

    /** @var array<string, array{scope: string, branch_ids: list<int>}> */
    public array $grants;

    /** @param list<int> $branchIds */
    public function __construct(
        public int $restaurantId,
        string $name,
        public RoleTemplate $template,
        PermissionScope $scope,
        array $branchIds = [],
    ) {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100 || $name !== strip_tags($name) || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $name)) {
            throw new InvalidArgumentException('A role name must contain 1–100 single-line plain-text characters.');
        }

        foreach ($branchIds as $id) {
            if ($id < 1) {
                throw new InvalidArgumentException('Branch identifiers must be positive integers.');
            }
        }
        $branchIds = array_values(array_unique($branchIds));
        sort($branchIds);

        if ($template === RoleTemplate::EmployeeAdministrator) {
            if ($scope !== PermissionScope::Restaurant || $branchIds !== []) {
                throw new InvalidArgumentException('Employee administrator grants are restaurant-level.');
            }
        } elseif ($scope === PermissionScope::Restaurant
            || ($scope === PermissionScope::NamedBranches && $branchIds === [])
            || ($scope === PermissionScope::AllBranches && $branchIds !== [])) {
            throw new InvalidArgumentException('Choose named branches or explicitly choose all branches.');
        }

        $grants = [];
        foreach ($template->permissions() as $permission) {
            $grants[$permission->value] = [
                'scope' => ($permission->isBranchScoped() ? $scope : PermissionScope::Restaurant)->value,
                'branch_ids' => $permission->isBranchScoped() ? $branchIds : [],
            ];
        }

        $this->name = $name;
        $this->grants = $grants;
    }

    public function revision(): string
    {
        return hash('sha256', json_encode([
            $this->restaurantId, $this->name, $this->template->value, $this->grants,
        ], JSON_THROW_ON_ERROR));
    }
}
