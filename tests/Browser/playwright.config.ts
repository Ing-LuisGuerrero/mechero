import { defineConfig } from '@playwright/test';
import { fileURLToPath } from 'node:url';

const baseURL = 'https://localhost:8123';
const cwd = fileURLToPath(new URL('../../', import.meta.url));

if (!process.env.MECHERO_BROWSER_DATABASE) {
    throw new Error(
        'Use npm run test:browser to run with a disposable database.',
    );
}

export default defineConfig({
    // All browser contexts share one single-threaded PHP server and TLS proxy.
    workers: 2,
    use: {
        baseURL,
        ignoreHTTPSErrors: true,
        trace: 'retain-on-failure',
        launchOptions: { executablePath: process.env.CHROMIUM_PATH },
    },
    webServer: [
        {
            port: 8124,
            cwd,
            command:
                'php artisan migrate --seed --force && php tests/Browser/seed.php && cd public && php -S 127.0.0.1:8124 ../tests/Browser/router.php 2>&1',
            env: {
                APP_ENV: 'testing',
                APP_URL: baseURL,
                DASHBOARD_ALLOW_INSECURE_COOKIES: 'false',
                SERVICE_ALLOW_INSECURE_COOKIES: 'false',
                DB_DATABASE: process.env.MECHERO_BROWSER_DATABASE,
                DB_CONNECTION: 'sqlite',
                // Fixture processes also write to this file. Reserve the writer
                // before reading so a login never has to upgrade a shared lock.
                DB_URL: 'sqlite:///?transaction_mode=IMMEDIATE',
                SESSION_DRIVER: 'database',
                CACHE_STORE: 'array',
            },
        },
        {
            cwd,
            command: 'node tests/Browser/https.mjs',
            url: `${baseURL}/up`,
            ignoreHTTPSErrors: true,
        },
    ],
});
