<?php

namespace App\Policies;

use App\Models\EmployeeInvitation;
use App\Models\User;

class EmployeeInvitationPolicy
{
    public function accessAsRecipient(User $recipient, EmployeeInvitation $invitation): bool
    {
        return $recipient->hasVerifiedEmail()
            && strtolower($recipient->email) === $invitation->email
            && ($invitation->respondent_id === null || $invitation->respondent_id === $recipient->id);
    }
}
