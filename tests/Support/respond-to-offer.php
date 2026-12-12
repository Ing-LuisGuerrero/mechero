<?php

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
[$schema, $user, $path, $revision] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (! $app->environment('testing') || config('database.default') !== 'pgsql' || ! preg_match('/^employee_test_[a-f0-9]{16}$/D', $schema)) {
    throw new RuntimeException('This worker requires a disposable PostgreSQL test schema.');
}
config(['database.connections.pgsql.search_path' => $schema, 'session.driver' => 'array']);
DB::purge();
DB::statement("SET lock_timeout = '10s'");
$request = Request::create($path, 'POST', ['decision' => 'accept', 'revision' => $revision]);
$app->instance('request', $request);
Auth::setUser(User::findOrFail($user));
echo DB::scalar('SELECT pg_backend_pid()').PHP_EOL;
$response = $kernel->handle($request);
if (! $response->isRedirect()) {
    throw new RuntimeException('Unexpected response: '.$response->getStatusCode());
}
echo $request->session()->has('errors') ? 'review' : 'redirect';
