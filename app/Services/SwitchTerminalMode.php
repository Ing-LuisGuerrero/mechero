<?php

namespace App\Services;

use App\Models\ServiceTerminal;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final readonly class SwitchTerminalMode
{
    public function __construct(private DatabaseClock $clock, private PersonalServiceSessions $service) {}

    public function handle(
        SessionGuard $account, ?string $leavingBrowser,
        #[SensitiveParameter] ?string $serviceSession,
        #[SensitiveParameter] ?string $pendingLogin,
        #[SensitiveParameter] ?string $passkeyChallenge,
    ): void {
        DB::transaction(function () use ($account, $leavingBrowser, $serviceSession, $pendingLogin, $passkeyChallenge) {
            if ($leavingBrowser !== null) {
                // Match TerminalPairing::complete: take the pairing before checking the locked device.
                DB::table('terminal_pairings')->where('browser_hash', $leavingBrowser)->delete();
                $device = ServiceTerminal::where('browser_hash', $leavingBrowser)->lockForUpdate()->first();
                $device?->ensureCanLeaveMode($this->clock->now());
            }

            // Repeat cleanup on exit so a delayed personal login response cannot sign someone back in.
            $session = $account->getSession();
            if ($attempt = $session->get('login.attempt')) {
                DB::table('account_login_attempts')->where('id', $attempt)->delete();
            }
            $this->service->cancelReplacedProofs($pendingLogin, $passkeyChallenge);
            if ($serviceSession !== null) {
                $this->service->end($serviceSession);
            }

            // The logout listener cancels pairing approvals using the original session ID.
            $account->logoutCurrentDevice();
            $session->invalidate();
        });
    }
}
