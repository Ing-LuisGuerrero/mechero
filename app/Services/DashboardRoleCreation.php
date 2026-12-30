<?php

namespace App\Services;

use App\Data\RoleDefinition;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\Team;
use App\Models\User;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * DashboardAccess holds the account and restaurant locks through the role preview and result.
 *
 * @phpstan-import-type GrantView from EmployeeAccessDirectory
 * @phpstan-import-type RoleView from EmployeeAccessDirectory
 */
final readonly class DashboardRoleCreation
{
    public function __construct(
        private RoleAdministration $roles,
        private EmployeeAccessDirectory $directory,
        private StringEncrypter $encrypter,
    ) {}

    /**
     * @param  PermissionScope|array<string, array{scope: string, branches: list<int>, stations?: array<string,string>, level?: string}>  $scope
     * @param  list<int>  $branchIds
     * @return array{
     *     ticket: string, name: string, template: string, area: array{dashboard: bool, service: bool},
     *     grants: array<string, GrantView>, matches: list<RoleView>
     * }
     */
    public function review(
        Team $restaurant, User $owner, #[SensitiveParameter] string $binding,
        RoleTemplate $template, PermissionScope|array $scope, array $branchIds = [], ?string $name = null,
    ): array {
        $review = $this->roles->reviewCreation($restaurant, $owner, $template, $scope, $branchIds, $name);
        $definition = $review['definition'];

        // Keep the reviewed inputs so confirmation can rebuild grants from the current template.
        $ticket = $this->encrypter->encryptString(json_encode([
            'role_context' => $binding, 'attempt' => (string) Str::uuid(), 'revision' => $review['revision'],
            'name' => $definition->name, 'template' => $definition->template,
            'scope' => $scope, 'branches' => $branchIds,
        ], JSON_THROW_ON_ERROR));

        return [
            'ticket' => $ticket, 'name' => $definition->name, 'template' => $definition->template->value,
            'area' => $review['area_entry'],
            'grants' => EmployeeAccessDirectory::grantView($definition->grants, $review['branches'], $restaurant),
            'matches' => array_map(fn (array $match) => [
                ...$match, 'grants' => EmployeeAccessDirectory::grantView($match['grants'], $review['branches'], $restaurant),
            ], $review['matches']),
        ];
    }

    /** @return RoleView */
    public function confirm(Team $restaurant, User $owner, #[SensitiveParameter] string $binding, #[SensitiveParameter] string $ticket): array
    {
        try {
            $data = json_decode($this->encrypter->decryptString($ticket), true);
        } catch (DecryptException) {
            $data = null;
        }
        if (($data['role_context'] ?? null) !== $binding || ! ($template = RoleTemplate::tryFrom($data['template'] ?? ''))) {
            throw new DomainException('Review this role again before creating it.');
        }

        $scope = is_array($data['scope']) ? $data['scope'] : PermissionScope::from($data['scope']);
        $definition = new RoleDefinition($restaurant->id, $data['name'], $template, $scope, $data['branches']);
        $role = $this->roles->create($restaurant, $owner, $definition, $data['revision'], $data['attempt']);

        return $this->directory->roleView($role, $restaurant->branchLabels(), $restaurant);
    }
}
