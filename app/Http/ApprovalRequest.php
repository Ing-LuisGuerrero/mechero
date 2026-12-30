<?php

namespace App\Http;

use App\Data\ApprovalInput;
use App\Enums\ApprovalAction;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ApprovalRequest
{
    public static function from(Request $request): ApprovalInput
    {
        $confirm = $request->input('action') === ApprovalAction::Confirm->value;
        $data = $request->validate([
            'approval' => 'required|uuid:4',
            'action' => ['required', Rule::enum(ApprovalAction::class)],
            'selection' => $confirm ? 'required|string|size:64' : 'missing',
            'service_pin' => $confirm ? 'required|string|digits:6' : 'missing',
        ]);
        // A confirmation cannot supply or amend any of the reviewed values.
        if ($request->except([...array_keys($data), 'screen']) !== []) {
            throw ValidationException::withMessages(['approval' => 'Review the guest count again before confirming.']);
        }

        return new ApprovalInput($data['approval'], ApprovalAction::from($data['action']), $data['selection'] ?? null, $data['service_pin'] ?? null);
    }
}
