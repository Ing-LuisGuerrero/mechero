<?php

use App\Services\TerminalPairing;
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
    app(TerminalPairing::class)->complete(...$args);
    echo 'completed';
} catch (HttpException $error) {
    if ($error->getStatusCode() !== 409) {
        throw $error;
    }
    echo 'denied';
}
