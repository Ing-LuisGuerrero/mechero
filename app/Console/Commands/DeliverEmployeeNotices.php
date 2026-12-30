<?php

namespace App\Console\Commands;

use App\Enums\ActivationRequirement;
use App\Models\EmployeeInvitation;
use App\Models\EmployeeReactivation;
use App\Models\Team;
use App\Models\User;
use App\Services\DatabaseClock;
use App\Services\EffectivePermissions;
use App\Services\EmployeeInvitations;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Mail\Transport\LogTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport\RoundRobinTransport;

class DeliverEmployeeNotices extends Command
{
    protected $signature = 'employees:deliver';

    protected $description = 'Send due employee and branch readiness emails without replaying changes';

    public function handle(DatabaseClock $clock, EmployeeInvitations $invitations, EffectivePermissions $permissions): int
    {
        $now = $clock->now()->format('Y-m-d H:i:s.u');
        $due = DB::table('employee_invitation_notices')->where('deliver_at', '<=', $now)
            ->selectRaw("id, created_at, deliver_at, attempts, event, invitation_id as target_id, 'employee_invitation_notices' as source")
            ->unionAll(DB::table('reactivation_notices')->where('deliver_at', '<=', $now)
                ->selectRaw("id, created_at, deliver_at, attempts, event, reactivation_id as target_id, 'reactivation_notices' as source"))
            ->unionAll(DB::table('employment_changes')->where('deliver_at', '<=', $now)
                ->selectRaw("id, created_at, deliver_at, attempts, event, membership_id as target_id, 'employment_changes' as source"))
            ->unionAll(DB::table('service_pin_notices')->where('deliver_at', '<=', $now)
                ->selectRaw("id, created_at, deliver_at, attempts, event, membership_id as target_id, 'service_pin_notices' as source"))
            ->unionAll(DB::table('departure_owner_notices')->where('deliver_at', '<=', $now)
                ->selectRaw("id, created_at, deliver_at, attempts, 'departed' as event, change_id as target_id, 'departure_owner_notices' as source"))
            ->unionAll(DB::table('branch_readiness_notices')->where('deliver_at', '<=', $now)
                ->selectRaw("id, created_at, deliver_at, attempts, requirement as event, branch_id as target_id, 'branch_readiness_notices' as source"))
            ->orderBy('deliver_at')->orderBy('id')->limit(100)->get();
        if ($due->isEmpty()) {
            return self::SUCCESS;
        }

        if ($error = $this->deliveryConfigurationError()) {
            $this->error($error);

            return self::FAILURE;
        }

        $failed = false;
        foreach ($due as $notice) {
            // Reserve the next retry before contacting the provider, including if this process dies.
            $now = $clock->now();
            $retry = match ($notice->attempts) {
                0 => $now->addMinutes(5),
                1 => $now->addHour(),
                default => null,
            };
            $row = DB::table($notice->source)->where('id', $notice->id);
            if (! (clone $row)->where('deliver_at', $notice->deliver_at)->where('attempts', $notice->attempts)
                ->update(['attempts' => $notice->attempts + 1, 'deliver_at' => $retry?->format('Y-m-d H:i:s.u')])) {
                continue;
            }

            $mail = CarbonImmutable::parse($notice->created_at, 'UTC')->gt($now->subDays(30))
                ? DB::transaction(fn () => match ($notice->source) {
                    'employment_changes', 'service_pin_notices' => $this->employmentMessage($notice->target_id, $notice->event),
                    'departure_owner_notices' => $this->departureOwnerMessage($notice->target_id, $permissions),
                    'branch_readiness_notices' => $this->readinessMessage($notice->id, $permissions),
                    'reactivation_notices' => $this->reactivationMessage($notice->target_id, $notice->event, $permissions, $clock),
                    'employee_invitation_notices' => $this->messageFor($notice->target_id, $notice->event, $invitations, $permissions),
                    default => throw new \LogicException('Unknown employee notice source.'),
                }) : null;
            if ($mail !== null) {
                try {
                    $sent = Mail::raw($mail['body'], fn (Message $message) => $message->to($mail['to'])->subject($mail['subject']));
                } catch (TransportExceptionInterface) {
                    // Transport errors can contain addresses and message content.
                    $sent = null;
                }
                if ($sent === null) {
                    $failed = true;

                    continue;
                }
            }
            $row->where('attempts', $notice->attempts + 1)->update(['deliver_at' => null]);
        }

        if ($failed) {
            $this->error('One or more employee emails could not be sent.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function deliveryConfigurationError(): ?string
    {
        $mailer = config('mail.default');
        $settings = config("mail.mailers.$mailer");
        if (config('mail.to') || ! empty($settings['to'])) {
            return 'Employee email cannot use a recipient override.';
        }
        $sender = config("mail.mailers.$mailer.from", config('mail.from'));
        if (Validator::make(['from' => $sender['address'] ?? null], ['from' => 'required|email:rfc'])->fails()) {
            return 'Employee email requires a valid sender address.';
        }

        // Reject composite mailers before Laravel tries to initialize each provider.
        if (in_array($settings['transport'] ?? null, ['failover', 'roundrobin'], true)) {
            return 'Employee email requires a direct mail transport.';
        }
        try {
            $transport = Mail::mailer()->getSymfonyTransport();
        } catch (InvalidArgumentException|UnsupportedSchemeException) {
            return 'Check the employee email transport configuration.';
        }
        if ($transport instanceof LogTransport || $transport instanceof RoundRobinTransport
            || ($transport instanceof ArrayTransport && ! app()->environment('testing'))) {
            return 'Employee email requires a direct, non-logging mail transport.';
        }
        if (! $transport instanceof ArrayTransport && ! str_starts_with(url('/'), 'https://')) {
            return 'Employee email requires HTTPS account links. Check APP_URL.';
        }

        return null;
    }

    /** @return array{to: string, subject: string, body: string}|null */
    private function reactivationMessage(int $id, string $event, EffectivePermissions $permissions, DatabaseClock $clock): ?array
    {
        $restaurant = Team::query()->where('is_personal', false)->whereNull('withdrawn_at')
            ->where('id', EmployeeReactivation::query()->select('restaurant_id')->whereKey($id))->sharedLock()->first();
        if (! $restaurant) {
            return null;
        }
        $offer = EmployeeReactivation::query()->findOrFail($id);
        if ($offer->employee_id === null) {
            return null;
        }
        $employee = User::query()->findOrFail($offer->employee_id);
        if (in_array($event, ['send', 'resend'], true)) {
            if (! $employee->can('accessAsRecipient', $offer) || $offer->currentStatus($restaurant, $clock->now()) !== 'pending'
                || ! ($roles = $offer->selectableRoles($restaurant, $permissions))) {
                return null;
            }
            $names = implode(', ', array_map(fn ($role) => "{$role->name} #{$role->id}", $roles));

            return ['to' => $employee->email, 'subject' => 'Your Mechero reactivation request',
                'body' => "Restaurant: {$restaurant->name}\nProposed roles: {$names}\nExpires: ".$offer->expires_at->utc()->format('Y-m-d H:i:s.u')." UTC\n\nSign in to your personal account to review the full request. Opening this link does not restore access.\n".route('reactivation-response.show', $id)];
        }
        $owner = User::query()->find($restaurant->owner_id);
        if (! $owner?->hasVerifiedEmail() || ! $owner->can('manageEmployeeReactivations', $restaurant) || $offer->status !== $event) {
            return null;
        }

        return ['to' => $owner->email, 'subject' => 'Mechero reactivation response', 'body' => "{$employee->name} {$event} the reactivation request."];
    }

    /** @return array{to: string, subject: string, body: string}|null */
    private function employmentMessage(int $membership, string $event): ?array
    {
        $recipient = Team::query()->join('team_members', 'teams.id', '=', 'team_members.team_id')
            ->join('users', 'users.id', '=', 'team_members.user_id')
            ->where('teams.is_personal', false)->where('team_members.id', $membership)
            ->whereNotNull('users.email_verified_at')->toBase()->first(['teams.name', 'users.email']);

        return $recipient ? ['to' => $recipient->email, 'subject' => 'Mechero access update',
            'body' => match ($event) {
                'departed' => "You left {$recipient->name}.",
                'set', 'replaced' => "Your Service PIN at {$recipient->name} was {$event}.",
                default => "Your employee access at {$recipient->name} was {$event}.",
            }] : null;
    }

    /** @return array{to: string, subject: string, body: string}|null */
    private function departureOwnerMessage(int $change, EffectivePermissions $permissions): ?array
    {
        $departure = DB::table('employment_changes')->where('id', $change)->where('event', 'departed')->firstOrFail();
        $restaurant = Team::query()->where('is_personal', false)->whereKey($departure->restaurant_id)->sharedLock()->first();
        if (! $restaurant) {
            return null;
        }
        $owner = User::query()->find($restaurant->owner_id);
        if (! $owner?->hasVerifiedEmail() || ! $permissions->activeEmployment($restaurant, $owner)) {
            return null;
        }

        return ['to' => $owner->email, 'subject' => 'Mechero employee departure',
            'body' => "Employee #{$departure->membership_id} left {$restaurant->name}."];
    }

    /** @return array{to: string, subject: string, body: string}|null */
    private function readinessMessage(int $id, EffectivePermissions $permissions): ?array
    {
        $notice = DB::table('branch_readiness_notices')->where('id', $id)->first();
        if (! $notice) {
            return null;
        }
        $restaurant = Team::query()->where('is_personal', false)->whereNull('withdrawn_at')->whereKey($notice->restaurant_id)->sharedLock()->first();
        if (! $restaurant) {
            return null;
        }
        $branch = $restaurant->branches()->whereNull('closed_at')->whereKey($notice->branch_id)->first();
        $owner = $restaurant->owner()->first();
        if (! $branch || ! $owner?->hasVerifiedEmail() || ! $permissions->activeEmployment($restaurant, $owner)) {
            return null;
        }

        $requirement = ActivationRequirement::from($notice->requirement)->label();

        return ['to' => $owner->email, 'subject' => 'Mechero branch readiness changed',
            'body' => "Restaurant: {$restaurant->name}\nBranch: {$branch->name} /{$branch->slug}\n"
                ."This branch stopped meeting an activation requirement: $requirement.\n\n"
                .'Sign in to Dashboard to check the current requirements in Establishment.'."\n".route('establishment.index', $restaurant)];
    }

    /** @return array{to: string, subject: string, body: string}|null */
    private function messageFor(int $id, string $event, EmployeeInvitations $invitations, EffectivePermissions $permissions): ?array
    {
        $restaurant = Team::query()->where('is_personal', false)->whereNull('withdrawn_at')
            ->where('id', EmployeeInvitation::query()->select('restaurant_id')->whereKey($id))
            ->sharedLock()->first();
        if (! $restaurant) {
            return null;
        }
        $offer = EmployeeInvitation::query()->findOrFail($id);
        if (in_array($event, ['issued', 'resent'], true)) {
            if (! $invitations->canSendOffer($restaurant, $offer)) {
                return null;
            }

            return [
                'to' => $offer->email,
                'subject' => 'Your Mechero employee invitation',
                'body' => "Restaurant: {$restaurant->name}\nOffered role: {$offer->role->name} #{$offer->role->id}\n"
                    .'Expires: '.$offer->expires_at->utc()->format('Y-m-d H:i:s.u').' UTC'."\n\n"
                    .'Sign in or create a personal account and verify this email address. Review the latest permissions before accepting or declining. Opening this link does not accept the invitation.'."\n".route('offers.show', $id),
            ];
        }

        if (! in_array($event, ['accepted', 'declined'], true) || $offer->status !== $event) {
            return null;
        }
        $owner = User::query()->find($restaurant->owner_id);
        $employee = User::query()->find($offer->respondent_id);
        if (! $owner?->hasVerifiedEmail() || ! $employee || ! $permissions->activeEmployment($restaurant, $owner)) {
            return null;
        }

        return ['to' => $owner->email, 'subject' => 'Mechero invitation response', 'body' => "{$employee->name} {$event} the invitation."];
    }
}
