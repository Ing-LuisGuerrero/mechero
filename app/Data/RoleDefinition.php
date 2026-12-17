<?php

namespace App\Data;

use App\Enums\AccessPermission;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use InvalidArgumentException;

readonly class RoleDefinition
{
    public string $name;

    /** @var array<string, array{scope: string, branch_ids: list<int>}> */
    public array $grants;

    /**
     * @param  PermissionScope|array<string, array{scope: string, branches: list<int>}>  $scope
     * @param  list<int>  $branchIds
     */
    public function __construct(
        public int $restaurantId,
        string $name,
        public RoleTemplate $template,
        PermissionScope|array $scope,
        array $branchIds = [],
    ) {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100 || $name !== strip_tags($name) || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $name)) {
            throw new InvalidArgumentException('A role name must contain 1–100 single-line plain-text characters.');
        }

        $this->name = $name;
        if ($template === RoleTemplate::CustomService) {
            if (! is_array($scope) || ! $scope || $branchIds !== []) {
                throw new InvalidArgumentException('Select at least one Service permission.');
            }
            $grants = [];
            foreach ([AccessPermission::AccessService, AccessPermission::ViewFloor] as $permission) {
                $choice = $scope[$permission->value] ?? null;
                if ($choice !== null) {
                    $grants[$permission->value] = self::branchGrant(PermissionScope::from($choice['scope']), $choice['branches']);
                }
            }
            if (count($scope) !== count($grants)) {
                throw new InvalidArgumentException('Unsupported Service permission.');
            }
            $this->grants = $grants;

            return;
        }

        $restaurant = ['scope' => PermissionScope::Restaurant->value, 'branch_ids' => []];
        if (! $scope instanceof PermissionScope || ($template === RoleTemplate::EmployeeAdministrator && ($scope !== PermissionScope::Restaurant || $branchIds !== []))) {
            throw new InvalidArgumentException('Choose the scope required by this template.');
        }
        $grants = [];
        foreach ($template->permissions() as $permission) {
            $grants[$permission->value] = $permission->isBranchScoped() ? self::branchGrant($scope, $branchIds) : $restaurant;
        }
        $this->grants = $grants;
    }

    /**
     * @param  list<int>  $branchIds
     * @return array{scope: string, branch_ids: list<int>}
     */
    private static function branchGrant(PermissionScope $scope, array $branchIds): array
    {
        foreach ($branchIds as $id) {
            if ($id < 1) {
                throw new InvalidArgumentException('Branch identifiers must be positive integers.');
            }
        }
        $branchIds = array_values(array_unique($branchIds));
        sort($branchIds);

        if ($scope === PermissionScope::Restaurant
            || ($scope === PermissionScope::NamedBranches && $branchIds === [])
            || ($scope === PermissionScope::AllBranches && $branchIds !== [])) {
            throw new InvalidArgumentException('Choose named branches or explicitly choose all branches.');
        }

        return ['scope' => $scope->value, 'branch_ids' => $branchIds];
    }

    public function revision(): string
    {
        return hash('sha256', json_encode([
            $this->restaurantId, $this->name, $this->template->value, $this->grants,
        ], JSON_THROW_ON_ERROR));
    }
}
