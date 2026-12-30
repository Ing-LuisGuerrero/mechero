<?php

namespace App\Http;

use App\Data\OrderInput;
use App\Enums\BillCancellationReason;
use App\Enums\OrderAction;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class OrderRequest
{
    public static function from(Request $request): OrderInput
    {
        $originalNote = $request->input('note');
        if (is_string($originalNote)) {
            $note = Str::trim($originalNote);
            $request->merge(['note' => $note === '' ? null : $note]);
        }

        $data = $request->validate([
            'bill' => 'required|integer:strict|min:1',
            'action' => ['required', Rule::enum(OrderAction::class)],
            'operation' => 'required_if:action,add,edit,remove|uuid:4|lowercase',
            'product' => 'required_if:action,add|integer:strict|min:1',
            'line' => 'required_if:action,edit,remove|integer:strict|min:1',
            'version' => 'required_if:action,edit,remove|integer:strict|min:1',
            'quantity' => 'required_if:action,add,edit|integer:strict|between:1,9999',
            'reason' => ['exclude_unless:action,cancel', 'required', Rule::enum(BillCancellationReason::class)],
            'note' => 'present_if:action,edit|nullable|string|max:1000',
            'review' => 'required_if:action,send,discard,request-payment,resume-ordering,cancel|string|size:64',
        ]);
        $data['action'] = OrderAction::from($data['action']);
        if ($data['action'] === OrderAction::Cancel) {
            $data['reason'] = BillCancellationReason::from($data['reason']);
            if (! $data['reason']->acceptsNote($originalNote)) {
                throw ValidationException::withMessages(['note' => 'Enter a note with visible text and no null characters.']);
            }
        }

        return new OrderInput(...$data);
    }
}
