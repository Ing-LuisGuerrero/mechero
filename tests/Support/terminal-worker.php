<?php

use App\Data\OrderInput;
use App\Data\Seating;
use App\Enums\OrderAction;
use App\Models\Team;
use App\Models\User;
use App\Services\TerminalAdministration;
use App\Services\TerminalPairing;
use App\Services\TerminalSessions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[$schema, $action, $args] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (! $app->environment('testing') || config('database.default') !== 'pgsql' || ! preg_match('/^employee_test_[a-f0-9]{16}$/D', $schema)) {
    throw new RuntimeException('This worker requires a disposable PostgreSQL test schema.');
}
config(['database.connections.pgsql.search_path' => $schema]);
DB::purge();
DB::statement("SET lock_timeout = '10s'");
echo DB::scalar('SELECT pg_backend_pid()').PHP_EOL;
try {
    if ($action === 'renew') {
        app(TerminalPairing::class)->complete(...$args);
    } elseif ($action === 'revoke') {
        [$restaurant, $owner, $branch, $terminal, $binding, $revision] = $args;
        try {
            app(TerminalAdministration::class)->revocation(Team::findOrFail($restaurant), User::findOrFail($owner), $branch, $terminal, $binding, fn () => $revision);
        } catch (DomainException) {
            exit('stale');
        }
    } else {
        [$restaurant, $proof, $selection, $pin, $key] = $args;
        config(['auth.service_pin_keys' => $key]);
        $sessions = app(TerminalSessions::class);
        if ($action === 'add') {
            $order = new OrderInput($args[3], OrderAction::Add, product: $args[5], quantity: 2, operation: $args[6]);
            exit($sessions->screen(Team::findOrFail($restaurant), $proof, $selection, order: $order)['actor']['orders']['review']);
        }
        if ($action === 'send') {
            $order = new OrderInput($args[3], OrderAction::Send, review: $args[5]);
            $result = $sessions->screen(Team::findOrFail($restaurant), $proof, $selection, order: $order)['actor']['orders'];
            exit(json_encode([$result['alreadySent'], $result['total']], JSON_THROW_ON_ERROR));
        }
        if ($action === 'request-payment' || $action === 'discard') {
            $order = new OrderInput($args[3], OrderAction::from($action), review: $args[5]);
            exit($sessions->screen(Team::findOrFail($restaurant), $proof, $selection, order: $order)['actor']['orders']['issue']);
        }
        if ($action === 'seat') {
            $actor = $sessions->screen(Team::findOrFail($restaurant), $proof, $selection, new Seating($args[3], 2))['actor'];
            $table = $actor['tables'][0];
            exit(json_encode([$actor['opened'], $table['bill']['id'], $table['visit']['guests'], $table['bill']['waiter']], JSON_THROW_ON_ERROR));
        }
        if ($action === 'unlock') {
            if (! $sessions->unlock(Team::findOrFail($restaurant), $proof, $selection, $pin)) {
                exit('rejected');
            }
        } else {
            $sessions->screen(Team::findOrFail($restaurant), $proof, $selection);
        }
    }
    echo 'completed';
} catch (HttpException $error) {
    echo match ($error->getStatusCode()) {
        403 => 'unavailable',
        409 => 'denied',
        default => throw $error,
    };
}
