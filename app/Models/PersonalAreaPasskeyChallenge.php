<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $credential_hash
 * @property array<string, mixed> $options
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $completed_at
 */
#[Fillable(['credential_hash', 'options', 'expires_at', 'completed_at'])]
#[Hidden(['credential_hash', 'options'])]
abstract class PersonalAreaPasskeyChallenge extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }
}
