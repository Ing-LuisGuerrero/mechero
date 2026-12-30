<?php

namespace App\Http\Middleware;

use App\Enums\ApprovalAction;
use App\Http\TerminalCookies;
use App\Services\DatabaseClock;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Run before the Dashboard transaction: a rejected review still consumes request capacity. */
final class LimitTerminalTraffic
{
    public function __construct(private TerminalCookies $cookies, private DatabaseClock $clock) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $operation = match ($request->route()->getName()) {
            'terminal.screen', 'terminal.activity', 'terminal.bills', 'terminal.orders', 'terminal.tickets', 'terminal.history' => 'screen',
            'terminal.unlock' => 'unlock',
            'terminal.approvals', 'service.approvals' => $request->input('action') === ApprovalAction::Confirm->value ? 'unlock' : 'screen',
            'terminal.enter', 'terminal.pairing', 'terminal.start', 'terminal.complete', 'terminals.pair', 'terminals.confirm' => 'pairing',
            default => null,
        };
        if (! $operation) {
            return $next($request);
        }

        $limits = config('terminal');
        if (app()->environment(['local', 'testing']) && ! array_filter($limits, fn ($value) => $value !== null && $value !== '')) {
            return $next($request);
        }
        foreach ($limits as $limit) {
            abort_unless(filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false, 503);
        }

        $browser = $request->attributes->get('terminalBrowser');
        $profile = $request->routeIs('terminals.*') ? ($request->user() ? $request->session()->getId() : null) : $browser;
        $device = $browser && $this->cookies->current($request);
        if ($request->routeIs('service.approvals')) {
            $device = $request->user('personal_service') !== null;
            $profile = $request->session()->getId();
        }
        $now = $this->clock->now()->getTimestamp();
        // A shared network is never an employee identity. Paired devices skip the source gate.
        if (! $device && (! $profile || ! $request->routeIs('terminals.*'))) {
            $this->admit('source:'.$request->ip(), $now, $limits['source']);
        }
        abort_if($operation !== 'pairing' && ! $device, 403);
        if ($profile) {
            $this->admit("$operation:profile:".$profile, $now, $limits['profile']);
        }
        $this->admit($operation, $now, $limits[$operation]);

        return $next($request);
    }

    private function admit(#[\SensitiveParameter] string $scope, int $period, int $limit): void
    {
        // A separate check then increment can exceed the limit under parallel requests.
        $accepted = DB::affectingStatement('INSERT INTO terminal_request_budgets (bucket, period, hits) VALUES (?, ?, 1)
            ON CONFLICT (bucket) DO UPDATE SET period = excluded.period,
                hits = CASE WHEN terminal_request_budgets.period < excluded.period THEN 1 ELSE terminal_request_budgets.hits + 1 END
            WHERE terminal_request_budgets.period < excluded.period OR
                (terminal_request_budgets.period = excluded.period AND terminal_request_budgets.hits < ?)',
            [hash_hmac('sha256', 'terminal-capacity:'.$scope, config('app.key')), $period, $limit]);
        abort_unless($accepted === 1, 429, '', ['Retry-After' => '1']);
    }
}
