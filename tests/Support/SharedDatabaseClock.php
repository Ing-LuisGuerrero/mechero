<?php

namespace Tests\Support;

use App\Services\DatabaseClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

// Both processes observe the same instant until the transaction holding the lock commits.
final class SharedDatabaseClock extends DatabaseClock
{
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::parse(DB::scalar('SELECT instant FROM test_clock'), 'UTC');
    }
}
