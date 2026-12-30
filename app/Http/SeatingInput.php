<?php

namespace App\Http;

use App\Data\Seating;
use Illuminate\Http\Request;

final class SeatingInput
{
    public static function from(Request $request): Seating
    {
        $count = ['integer:strict', 'min:1', 'max:'.Seating::MAX_GUESTS];
        $data = $request->validate([
            'table' => ['required', 'integer:strict', 'min:1'],
            'guests' => ['required', ...$count],
            'seatingVersion' => ['required_without:visit', 'missing_with:visit', 'integer:strict', 'min:0'],
            'visit' => ['required_with:previous', 'integer:strict', 'min:1'],
            'previous' => ['required_with:visit', ...$count, 'different:guests'],
        ]);

        return new Seating($data['table'], $data['guests'], $data['visit'] ?? null, $data['previous'] ?? null, $data['seatingVersion'] ?? null);
    }
}
