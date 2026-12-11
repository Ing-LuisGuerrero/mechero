<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

class DatabaseClock
{
    public function now(): CarbonImmutable
    {
        // PostgreSQL CURRENT_TIMESTAMP is the transaction's start time. A
        // request that waited for a lock needs the time after that wait.
        $expression = match (DB::connection()->getDriverName()) {
            'pgsql' => 'clock_timestamp()',
            'sqlite' => "strftime('%Y-%m-%d %H:%M:%f', 'now')",
            default => throw new LogicException('The authoritative session clock requires PostgreSQL or SQLite.'),
        };

        return CarbonImmutable::parse(DB::scalar("select {$expression}"), 'UTC');
    }
}
