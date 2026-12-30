<?php

namespace App\Enums;

enum BillCancellationReason: string
{
    case OpenedByMistake = 'opened-by-mistake';
    case GuestsLeftBeforeOrdering = 'guests-left-before-ordering';
    case DuplicateSeating = 'duplicate-seating';
    case Other = 'other';

    public function acceptsNote(?string $note): bool
    {
        // PostgreSQL text cannot store NUL, and the driver can silently truncate the note.
        $note ??= '';

        return ! str_contains($note, "\0")
            && ($this !== self::Other || preg_match('/[^\s\p{Cc}\p{Cf}\p{Default_Ignorable_Code_Point}\x{2800}\x{1D159}]/u', $note) === 1);
    }
}
