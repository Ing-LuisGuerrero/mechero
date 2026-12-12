import { defineConfig } from '@playwright/test';
import { fileURLToPath } from 'node:url';

const baseURL = 'http://localhost:8123';

if (!process.env.MECHERO_BROWSER_DATABASE) {
    throw new Error(
        'Use npm run test:browser to run with a disposable database.',
    );
}

export default defineConfig({
    use: {
        baseURL,
        launchOptions: { executablePath: process.env.CHROMIUM_PATH },
    },
    webServer: {
        url: `${baseURL}/up`,
        cwd: fileURLToPath(new URL('../../', import.meta.url)),
        command:
            'php artisan migrate --seed --force && php tests/Browser/seed.php && php artisan serve --host=127.0.0.1 --port=8123 --no-reload',
        env: {
            APP_ENV: 'testing',
            APP_URL: baseURL,
            DASHBOARD_ALLOW_INSECURE_COOKIES: 'true',
            SERVICE_ALLOW_INSECURE_COOKIES: 'true',
            DB_DATABASE: process.env.MECHERO_BROWSER_DATABASE,
            DB_CONNECTION: 'sqlite',
            DB_URL: '',
            SESSION_DRIVER: 'database',
            CACHE_STORE: 'array',
        },
    },
});
