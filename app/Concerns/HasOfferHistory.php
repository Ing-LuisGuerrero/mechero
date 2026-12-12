<?php

namespace App\Concerns;

use App\Services\DatabaseClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;

/** @property CarbonImmutable|null $ended_at */
trait HasOfferHistory
{
    protected static function bootHasOfferHistory(): void
    {
        static::updating(function (self $offer) {
            if ($offer->isDirty('status') && $offer->getOriginal('status') === 'pending') {
                $offer->ended_at = $offer->status === 'expired' ? $offer->expires_at : app(DatabaseClock::class)->now();
            }
        });
    }

    /** @param Builder<self> $query */
    protected static function cancelUnexpired(Builder $query): void
    {
        $now = app(DatabaseClock::class)->now()->format('Y-m-d H:i:s.u');
        $query->where('expires_at', '>', $now)->update(['status' => 'cancelled', 'ended_at' => $now]);
    }

    public function isVisibleAt(CarbonImmutable $now): bool
    {
        return ($this->ended_at ?? $this->expires_at)->gt(self::historyCutoff($now));
    }

    /** @param Builder<static> $query */
    #[Scope]
    protected function visibleAt(Builder $query, CarbonImmutable $now): void
    {
        // Untouched offers expire at their original deadline, even if nobody opens them.
        $query->whereRaw('COALESCE(ended_at, expires_at) > ?', [self::historyCutoff($now)->format('Y-m-d H:i:s.u')]);
    }

    private static function historyCutoff(CarbonImmutable $now): CarbonImmutable
    {
        return $now->subDays(30);
    }
}
