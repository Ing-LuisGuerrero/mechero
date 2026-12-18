<?php

namespace App\Data;

use InvalidArgumentException;

final readonly class Seating
{
    public const MAX_GUESTS = 2147483647;

    public function __construct(public int $table, public int $guests)
    {
        if ($table < 1 || $guests < 1 || $guests > self::MAX_GUESTS) {
            throw new InvalidArgumentException('Seating requires a table and a positive guest count.');
        }
    }
}
