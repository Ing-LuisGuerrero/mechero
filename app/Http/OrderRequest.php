<?php

namespace App\Http;

use App\Data\OrderInput;
use App\Enums\OrderAction;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class OrderRequest
{
    public static function from(Request $request): OrderInput
    {
        $data = $request->validate([
            'bill' => 'required|integer:strict|min:1',
            'action' => ['required', Rule::enum(OrderAction::class)],
            'operation' => 'required_if:action,add,edit,remove|uuid:4|lowercase',
            'product' => 'required_if:action,add|integer:strict|min:1',
            'line' => 'required_if:action,edit,remove|integer:strict|min:1',
            'version' => 'required_if:action,edit,remove|integer:strict|min:1',
            'quantity' => 'required_if:action,add,edit|integer:strict|between:1,9999',
            'note' => 'present_if:action,edit|nullable|string|max:1000',
            'review' => 'required_if:action,send,discard,request-payment,resume-ordering|string|size:64',
        ]);
        $data['action'] = OrderAction::from($data['action']);

        return new OrderInput(...$data);
    }
}
