<?php

use App\Data\ApprovalInput;
use App\Data\OrderInput;
use App\Data\Seating;
use App\Enums\ApprovalAction;
use App\Enums\BillCancellationReason;
use App\Enums\OrderAction;
use App\Models\Team;
use App\Models\User;
use App\Services\DatabaseClock;
use App\Services\TerminalAdministration;
use App\Services\TerminalPairing;
use App\Services\TerminalSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\SharedDatabaseClock;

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
if ($action === 'post') {
    config(['session.driver' => 'database', 'terminal' => []]);
    // A recovery code replacement fires an event even if the request later rolls back.
    $replacements = 0;
    Event::listen(RecoveryCodeReplaced::class, static function () use (&$replacements): void {
        $replacements++;
    });
    [$url, $data, $cookie, $csrf, $binding] = $args;
    $request = Request::create($url, 'POST', $data, [config('session.cookie') => $cookie], server: [
        'HTTP_ORIGIN' => 'https://localhost', 'HTTP_X_CSRF_TOKEN' => $csrf, 'HTTP_X_DASHBOARD_CONTEXT' => $binding,
    ]);
    $kernel = $app->make(HttpKernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    exit(json_encode(['status' => $response->getStatusCode(), 'replacements' => $replacements], JSON_THROW_ON_ERROR));
}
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
        if ($action === 'expiring-cancel') {
            $app->instance(DatabaseClock::class, new SharedDatabaseClock);
            $action = 'cancel';
        }
        $sessions = app(TerminalSessions::class);
        if ($action === 'approve') {
            $review = $args[5];
            $input = new ApprovalInput($review['id'], ApprovalAction::Confirm, $review['candidates'][0]['selection'], $pin);
            $actor = $sessions->screen(Team::findOrFail($restaurant), $proof, $selection, $input)['actor'];
            exit($actor === null ? 'locked' : ($actor['approvalIssue'] ?? 'approved'));
        }
        if ($action === 'add') {
            $order = new OrderInput($args[3], OrderAction::Add, product: $args[5], quantity: 2, operation: $args[6]);
            exit($sessions->screen(Team::findOrFail($restaurant), $proof, $selection, order: $order)['actor']['orders']['review']);
        }
        if ($action === 'send') {
            $order = new OrderInput($args[3], OrderAction::Send, review: $args[5]);
            $result = $sessions->screen(Team::findOrFail($restaurant), $proof, $selection, order: $order)['actor']['orders'];
            exit(json_encode([$result['alreadySent'], $result['total']], JSON_THROW_ON_ERROR));
        }
        if ($action === 'cancel') {
            $order = new OrderInput($args[3], OrderAction::Cancel, review: $args[5], reason: BillCancellationReason::OpenedByMistake);
            $actor = $sessions->screen(Team::findOrFail($restaurant), $proof, $selection, order: $order)['actor'];
            exit($actor ? ($actor['orders']['issue'] ?? 'cancelled') : 'locked');
        }
        if ($action === 'request-payment' || $action === 'discard') {
            $order = new OrderInput($args[3], OrderAction::from($action), review: $args[5]);
            exit($sessions->screen(Team::findOrFail($restaurant), $proof, $selection, order: $order)['actor']['orders']['issue']);
        }
        if ($action === 'seat') {
            $actor = $sessions->screen(Team::findOrFail($restaurant), $proof, $selection, new Seating($args[3], 2, seatingVersion: 0))['actor'];
            $table = $actor['tables'][0];
            if (! $actor['opened'] && ! isset($table['visit'])) {
                exit('available');
            }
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
} catch (AuthorizationException) {
    echo 'unavailable';
} catch (HttpException $error) {
    echo match ($error->getStatusCode()) {
        403 => 'unavailable',
        409 => 'denied',
        default => throw $error,
    };
}
