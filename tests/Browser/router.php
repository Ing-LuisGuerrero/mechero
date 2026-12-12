<?php

// Only the disposable backend behind the browser runner's TLS listener uses this router.
$_SERVER['HTTPS'] = 'on';

return require __DIR__.'/../../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
