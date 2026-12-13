<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** @property CarbonImmutable|null $applied_at */
#[Fillable(['name'])]
class DiningTable extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['applied_at' => 'immutable_datetime', 'is_active' => 'boolean'];
    }
}
