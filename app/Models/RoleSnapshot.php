<?php

namespace App\Models;

use App\Enums\AccessPermission;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property int $id
 * @property int $restaurant_id
 * @property string $name
 * @property RoleTemplate $template
 * @property array<string, array{scope: string, branch_ids: list<int>, stations?: array<string,string>, level?: string}> $grants
 * @property string $creation_attempt
 * @property string $reviewed_revision
 */
#[Fillable(['restaurant_id', 'name', 'template', 'grants', 'creation_attempt', 'reviewed_revision'])]
class RoleSnapshot extends Model
{
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Role snapshots cannot be edited.'));
        static::deleting(fn () => throw new LogicException('Role snapshots cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['template' => RoleTemplate::class, 'grants' => 'array'];
    }

    /** @param list<int> $closedBranchIds */
    public function namesClosedBranch(array $closedBranchIds): bool
    {
        foreach ($this->grants as $grant) {
            if (array_intersect($grant['branch_ids'], $closedBranchIds)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  iterable<RoleSnapshot>  $assigned
     * @param  list<int>  $closedBranchIds
     */
    public function overlapsAnotherRole(iterable $assigned, array $closedBranchIds): bool
    {
        foreach ($assigned as $other) {
            if ($other->is($this) || $other->restaurant_id !== $this->restaurant_id) {
                continue;
            }
            foreach ($this->grants as $permission => $removed) {
                $retained = $other->grants[$permission] ?? null;
                if ($retained === null) {
                    continue;
                }
                if ($permission === AccessPermission::ViewTickets->value) {
                    foreach (array_intersect_key($removed['stations'] ?? [], $retained['stations'] ?? []) as $key => $name) {
                        if (! in_array((int) $key, $closedBranchIds, true)) {
                            return true;
                        }
                    }

                    continue;
                }
                $removedAll = $removed['scope'] === PermissionScope::AllBranches->value;
                $retainedAll = $retained['scope'] === PermissionScope::AllBranches->value;
                if (! AccessPermission::from($permission)->isBranchScoped() || ($removedAll && $retainedAll)) {
                    return true;
                }
                $overlap = match (true) {
                    $removedAll => $retained['branch_ids'],
                    $retainedAll => $removed['branch_ids'],
                    default => array_intersect($removed['branch_ids'], $retained['branch_ids']),
                };
                // Closed branches still support terminal administration, but never Service operations.
                if (in_array(AccessPermission::from($permission), AccessPermission::SERVICE, true)) {
                    $overlap = array_diff($overlap, $closedBranchIds);
                }
                if ($overlap !== []) {
                    return true;
                }
            }
        }

        return false;
    }
}
