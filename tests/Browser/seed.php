<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\PasskeyAuthenticator;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || ! getenv('MECHERO_BROWSER_DATABASE')
    || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== getenv('MECHERO_BROWSER_DATABASE')) {
    throw new RuntimeException('Browser fixtures require the runner-owned disposable SQLite database.');
}

User::factory()->create(['email' => 'idle@example.test']);

foreach (['cancel', 'stale', 'ordering', 'uncertain', 'totp', 'passkey'] as $name) {
    $user = User::factory()->create([
        'email' => $name.'@example.test',
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['browser-recovery-code'])),
    ]);
    if ($name === 'passkey') {
        $authenticator = new PasskeyAuthenticator($user);
        file_put_contents(dirname(getenv('MECHERO_BROWSER_DATABASE')).'/passkey.json', json_encode(
            $authenticator->virtualAuthenticatorCredential('localhost'), JSON_THROW_ON_ERROR,
        ));
    }
}
