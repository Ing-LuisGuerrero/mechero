<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property string $credential_hash
 * @property int $security_version
 * @property array<int, int>|array<array-key, string> $employment_versions
 * @property CarbonImmutable $authenticated_at
 * @property CarbonImmutable $idle_expires_at
 * @property CarbonImmutable $absolute_expires_at
 * @property CarbonImmutable|null $ended_at
 */
#[Fillable(['user_id', 'credential_hash', 'security_version', 'employment_versions', 'authenticated_at', 'idle_expires_at', 'absolute_expires_at', 'ended_at'])]
#[Hidden(['credential_hash', 'security_version', 'employment_versions'])]
abstract class PersonalAreaSession extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'security_version' => 'integer',
            'employment_versions' => 'array',
            'authenticated_at' => 'immutable_datetime',
            'idle_expires_at' => 'immutable_datetime',
            'absolute_expires_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
        ];
    }
}
