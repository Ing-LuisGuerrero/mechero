<?php

namespace App\Models;

use App\Enums\RoleTemplate;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property int $id
 * @property int $restaurant_id
 * @property string $name
 * @property RoleTemplate $template
 * @property array<string, array{scope: string, branch_ids: list<int>, stations?: array<string,string>}> $grants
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
}
