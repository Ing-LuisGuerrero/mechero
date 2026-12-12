<?php

namespace App\Console\Commands;

use App\Models\EmployeeInvitation;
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
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\RoundRobinTransport;

class DeliverEmployeeNotices extends Command
{
    protected $signature = 'employees:deliver';

    protected $description = 'Send due employee emails without replaying access changes';

    public function handle(DatabaseClock $clock, EmployeeInvitations $invitations, EffectivePermissions $permissions): int
    {
        $now = $clock->now()->format('Y-m-d H:i:s.u');
        $due = DB::table('employee_invitation_notices')->where('deliver_at', '<=', $now)
            ->select('id', 'created_at', 'deliver_at', 'attempts', 'event', 'invitation_id as target_id')
            ->unionAll(DB::table('employment_changes')->where('deliver_at', '<=', $now)
                ->select('id', 'created_at', 'deliver_at', 'attempts', 'event', 'membership_id as target_id'))
            ->orderBy('deliver_at')->orderBy('id')->limit(100)->get();
        if ($due->isEmpty()) {
            return self::SUCCESS;
        }

        $mailer = config('mail.default');
        $transport = Mail::mailer()->getSymfonyTransport();
        if (config('mail.to') || config("mail.mailers.$mailer.to")
            || $transport instanceof LogTransport || $transport instanceof RoundRobinTransport
            || ($transport instanceof ArrayTransport && ! app()->environment('testing'))) {
            $this->error('Employee email requires a direct, non-logging mail transport.');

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
            $employmentChange = in_array($notice->event, ['deactivated', 'terminated'], true);
            $row = DB::table($employmentChange ? 'employment_changes' : 'employee_invitation_notices')->where('id', $notice->id);
            if (! (clone $row)->where('deliver_at', $notice->deliver_at)->where('attempts', $notice->attempts)
                ->update(['attempts' => $notice->attempts + 1, 'deliver_at' => $retry?->format('Y-m-d H:i:s.u')])) {
                continue;
            }

            $mail = CarbonImmutable::parse($notice->created_at, 'UTC')->gt($now->subDays(30))
                ? DB::transaction(fn () => $employmentChange
                    ? $this->employmentMessage($notice->target_id, $notice->event)
                    : $this->messageFor($notice->target_id, $notice->event, $invitations, $permissions)) : null;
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

    /** @return array{to: string, subject: string, body: string}|null */
    private function employmentMessage(int $membership, string $event): ?array
    {
        $recipient = Team::query()->join('team_members', 'teams.id', '=', 'team_members.team_id')
            ->join('users', 'users.id', '=', 'team_members.user_id')
            ->where('teams.is_personal', false)->where('team_members.id', $membership)
            ->whereNotNull('users.email_verified_at')->toBase()->first(['teams.name', 'users.email']);

        return $recipient ? ['to' => $recipient->email, 'subject' => 'Mechero access update',
            'body' => "Your employee access at {$recipient->name} was {$event}."] : null;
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
                    .'Sign in or create a personal account and verify this email address. Review the latest permissions in Settings → Teams before accepting or declining. Opening this link does not accept the invitation.'."\n".route('teams.index'),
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
