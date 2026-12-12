<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $passkey_id
 * @property string $credential_hash
 * @property string $security_fingerprint
 * @property CarbonImmutable $primary_verified_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $completed_at
 */
#[Fillable(['user_id', 'passkey_id', 'credential_hash', 'security_fingerprint', 'primary_verified_at', 'expires_at', 'completed_at'])]
#[Hidden(['passkey_id', 'credential_hash', 'security_fingerprint'])]
abstract class PersonalAreaLoginAttempt extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'passkey_id' => 'integer',
            'primary_verified_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }
}
