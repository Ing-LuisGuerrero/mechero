<?php

namespace App\Http;

use Illuminate\Http\Request;

final class TicketSelection
{
    /** @return list<string> */
    public static function from(Request $request): array
    {
        return $request->validate([
            'stations' => ['required', 'list'],
            'stations.*' => ['required', 'string', 'distinct', 'regex:/^[1-9]\d*:(general|[1-9]\d*)$/D'],
        ])['stations'];
    }
}
