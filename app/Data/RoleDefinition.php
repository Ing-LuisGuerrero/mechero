<?php

namespace App\Data;

use App\Enums\AccessPermission;
use App\Enums\ExecutionLevel;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use InvalidArgumentException;

readonly class RoleDefinition
{
    public string $name;

    /** @var array<string, array{scope: string, branch_ids: list<int>, stations?: array<string,string>, level?: string}> */
    public array $grants;

    /**
     * @param  PermissionScope|array<string, array{scope: string, branches: list<int>, stations?: array<string,string>, level?: string}>  $scope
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
            foreach ($scope as $key => $choice) {
                if (array_key_exists('level', $choice) && ($key !== AccessPermission::UpdateGuestCount->value
                    || ! in_array($choice['level'], [ExecutionLevel::Allowed->value, ExecutionLevel::RequiresApproval->value], true))) {
                    throw new InvalidArgumentException('Choose an execution level only for Update guest count.');
                }
            }
            $grants = [];
            foreach (AccessPermission::SERVICE_ROLE_GRANTS as $permission) {
                $choice = $scope[$permission->value] ?? null;
                if ($choice !== null) {
                    if (array_key_exists('stations', $choice)) {
                        throw new InvalidArgumentException('Only View tickets accepts station selections.');
                    }
                    $grants[$permission->value] = self::branchGrant(PermissionScope::from($choice['scope']), $choice['branches']);
                    // Direct grants keep the original snapshot shape, including for duplicate detection.
                    if (($choice['level'] ?? null) === ExecutionLevel::RequiresApproval->value) {
                        $grants[$permission->value]['level'] = $choice['level'];
                    }
                }
            }
            $tickets = $scope[AccessPermission::ViewTickets->value] ?? null;
            if ($tickets !== null) {
                $stations = $tickets['stations'] ?? [];
                if (! $stations || $tickets['scope'] !== PermissionScope::NamedBranches->value) {
                    throw new InvalidArgumentException('Select specific stations for View tickets.');
                }
                ksort($stations);
                $grant = self::branchGrant(PermissionScope::NamedBranches, $tickets['branches']);
                $grants[AccessPermission::ViewTickets->value] = $grant + ['stations' => $stations];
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
