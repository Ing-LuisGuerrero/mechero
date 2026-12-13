<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property CarbonImmutable|null $applied_at
 * @property bool|null $draft_active
 * @property bool|null $queued_active
 */
#[Fillable(['name'])]
class DiningTable extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['applied_at' => 'immutable_datetime', 'is_active' => 'boolean', 'draft_active' => 'boolean', 'queued_active' => 'boolean'];
    }

    public function availabilityDraft(): ?bool
    {
        if ($this->queued_active !== null) {
            return null;
        }

        return $this->applied_at === null ? true : $this->draft_active;
    }
}
