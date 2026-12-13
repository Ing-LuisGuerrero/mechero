<?php

namespace App\Models;

use App\Concerns\HasOfferHistory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $restaurant_id
 * @property string $email
 * @property int|null $inviter_id
 * @property int|null $authorizer_id
 * @property bool $authorized_as_owner
 * @property int $role_snapshot_id
 * @property int $revision
 * @property bool $needs_replacement
 * @property string $status
 * @property CarbonImmutable $expires_at
 * @property int|null $respondent_id
 * @property-read RoleSnapshot $role
 * @property-read User $authorizer
 */
#[Fillable(['restaurant_id', 'email', 'inviter_id', 'authorizer_id', 'authorized_as_owner', 'role_snapshot_id', 'expires_at'])]
class EmployeeInvitation extends Model
{
    use HasOfferHistory;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $attributes = ['revision' => 1, 'status' => 'pending'];

    public static function cancelPending(int $restaurantId, ?int $authorizerId = null): void
    {
        $pending = self::query()->where('restaurant_id', $restaurantId)->where('status', 'pending');
        if ($authorizerId !== null) {
            $pending->where('authorizer_id', $authorizerId);
        }
        self::cancelUnexpired($pending);
    }

    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime', 'authorized_as_owner' => 'boolean', 'needs_replacement' => 'boolean'];
    }

    /** @return BelongsTo<RoleSnapshot, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(RoleSnapshot::class, 'role_snapshot_id');
    }

    /** @return BelongsTo<User, $this> */
    public function authorizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorizer_id');
    }
}
