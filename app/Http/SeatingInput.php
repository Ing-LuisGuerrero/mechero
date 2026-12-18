<?php

namespace App\Http;

use App\Data\Seating;
use Illuminate\Http\Request;

final class SeatingInput
{
    public static function from(Request $request): Seating
    {
        $data = $request->validate([
            'table' => ['required', 'integer:strict', 'min:1'],
            'guests' => ['required', 'integer:strict', 'min:1', 'max:'.Seating::MAX_GUESTS],
        ]);

        return new Seating($data['table'], $data['guests']);
    }
}
