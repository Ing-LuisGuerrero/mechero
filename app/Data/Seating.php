<?php

namespace App\Data;

use InvalidArgumentException;

final readonly class Seating
{
    public const MAX_GUESTS = 2147483647;

    public function __construct(
        public int $table,
        public int $guests,
        public ?int $visit = null,
        public ?int $previous = null,
        public ?int $seatingVersion = null,
    ) {
        if ($table < 1 || $guests < 1 || $guests > self::MAX_GUESTS) {
            throw new InvalidArgumentException('Seating requires a table and a positive guest count.');
        }
        if ($visit === null && $previous === null) {
            if ($seatingVersion === null || $seatingVersion < 0) {
                throw new InvalidArgumentException('An opening requires the observed seating version.');
            }
        } elseif ($seatingVersion !== null || $visit < 1 || $previous < 1 || $previous > self::MAX_GUESTS || $previous === $guests) {
            throw new InvalidArgumentException('A correction requires the visit and a different previous guest count.');
        }
    }
}
