import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';

async function password(page: Page, email: string) {
    await page.goto('/dashboard-login');
    await page.getByLabel('Email address').fill(email);
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
}

test('pending sign-in can be cancelled, restarted and completed with recovery without authenticating the account', async ({
    page,
    context,
}) => {
    await password(page, 'cancel@example.test');
    await expect(page.getByLabel('Authenticator code')).toBeVisible();
    expect(
        (await context.cookies()).find(
            (cookie) => cookie.name === 'mechero_dashboard_pending_local',
        )?.httpOnly,
    ).toBe(true);
    expect(
        (await context.cookies()).some(
            (cookie) => cookie.name === 'mechero_dashboard_local',
        ),
    ).toBe(false);
    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(
        '**/dashboard-auth/pending',
        async (route) => {
            await gate;
            await route.continue();
        },
        { times: 1 },
    );
    await page
        .getByRole('button', { name: 'Cancel sign-in', exact: true })
        .click();
    try {
        await expect(
            page.getByRole('button', { name: 'Verify code', exact: true }),
        ).toBeDisabled();
        await expect(page.getByLabel('Authenticator code')).not.toBeEditable();
        await expect(
            page.getByText('Cancelling sign-in', { exact: true }).first(),
        ).toBeVisible();
    } finally {
        release();
    }
    await expect(page.getByLabel('Email address')).toBeVisible();
    expect(
        (await context.cookies()).some(
            (cookie) => cookie.name === 'mechero_dashboard_pending_local',
        ),
    ).toBe(false);
    await page.getByLabel('Email address').fill('cancel@example.test');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    await page
        .getByRole('button', { name: 'Use a recovery code', exact: true })
        .click();
    await page.getByLabel('Recovery code').fill('wrong-code');
    await page
        .getByRole('button', { name: 'Verify code', exact: true })
        .click();
    await expect(page.getByRole('alert')).toContainText('Verify your code');
    await expect(page.getByLabel('Recovery code')).toHaveValue('');
    await page.getByLabel('Recovery code').fill('browser-recovery-code');
    await page
        .getByRole('button', { name: 'Verify code', exact: true })
        .click();
    await expect(
        page.getByRole('heading', { name: 'Choose a restaurant' }),
    ).toBeVisible();
    await expect(page.getByText(/No restaurants are available/)).toBeVisible();
    const cookies = await context.cookies();
    expect(
        cookies.find((cookie) => cookie.name === 'mechero_dashboard_local')
            ?.httpOnly,
    ).toBe(true);
    expect(
        cookies.some(
            (cookie) => cookie.name === 'mechero_dashboard_pending_local',
        ),
    ).toBe(false);
    await page.goto('/settings/profile');
    await expect(page).toHaveURL(/\/login$/);
});

test('a stale tab cannot cancel the newer tab login or clear its cookie', async ({
    page,
    context,
}) => {
    await password(page, 'stale@example.test');
    await expect(page.getByLabel('Authenticator code')).toBeVisible();
    const newer = await context.newPage();
    await password(newer, 'ordering@example.test');
    await expect(newer.getByLabel('Authenticator code')).toBeVisible();
    await page
        .getByRole('button', { name: 'Cancel sign-in', exact: true })
        .click();
    await expect(page.getByRole('alert')).toContainText('no longer current');
    await expect(page.getByLabel('Email address')).toBeVisible();
    expect(
        (await context.cookies()).some(
            (cookie) => cookie.name === 'mechero_dashboard_pending_local',
        ),
    ).toBe(true);
    await newer
        .getByRole('button', { name: 'Use a recovery code', exact: true })
        .click();
    await newer.getByLabel('Recovery code').fill('browser-recovery-code');
    await newer
        .getByRole('button', { name: 'Verify code', exact: true })
        .click();
    await expect(
        newer.getByRole('heading', { name: 'Choose a restaurant' }),
    ).toBeVisible();
});

test('cookie-changing requests wait across tabs until the earlier response has finished', async ({
    page,
    context,
}) => {
    await page.goto('/dashboard-login');
    const other = await context.newPage();
    await other.goto('/dashboard-login');
    await page.getByLabel('Email address').fill('ordering@example.test');
    await page.locator('#password').fill('password');
    await other.getByLabel('Email address').fill('stale@example.test');
    await other.locator('#password').fill('password');
    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    let held = false;
    await page.route(
        '**/dashboard-auth/password',
        async (route) => {
            const response = await route.fetch();
            held = true;
            await gate;
            await route.fulfill({ response });
        },
        { times: 1 },
    );
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    try {
        await expect.poll(() => held).toBe(true);
        await other
            .getByRole('button', { name: 'Sign in', exact: true })
            .click();
        // Observe the queued Web Lock rather than relying on an arbitrary sleep.
        await expect
            .poll(() =>
                other.evaluate(
                    async () => (await navigator.locks.query()).pending?.length,
                ),
            )
            .toBe(1);
        await expect(page.getByLabel('Email address')).not.toBeEditable();
        await expect(other.getByLabel('Email address')).not.toBeEditable();
    } finally {
        release();
    }
    await expect(page.getByLabel('Authenticator code')).toBeVisible();
    await expect(other.getByLabel('Authenticator code')).toBeVisible();
    await page
        .getByRole('button', { name: 'Use a recovery code', exact: true })
        .click();
    await page.getByLabel('Recovery code').fill('browser-recovery-code');
    await page
        .getByRole('button', { name: 'Verify code', exact: true })
        .click();
    await expect(page.getByRole('alert')).toContainText('no longer current');
    await other
        .getByRole('button', { name: 'Cancel sign-in', exact: true })
        .click();
    await expect(other.getByLabel('Email address')).toBeVisible();
});

test('an uncertain completion is never automatically replayed', async ({
    page,
}) => {
    await password(page, 'uncertain@example.test');
    await page
        .getByRole('button', { name: 'Use a recovery code', exact: true })
        .click();
    await page.getByLabel('Recovery code').fill('browser-recovery-code');
    let completions = 0;
    await page.route('**/dashboard-auth/complete', async (route) => {
        completions++;
        const response = await route.fetch();
        expect(response.status()).toBe(204);
        await route.abort('connectionreset');
    });
    await page
        .getByRole('button', { name: 'Verify code', exact: true })
        .click();
    await expect(page.getByRole('alert')).toContainText(
        'No request was retried',
    );
    await expect(page.getByLabel('Email address')).toBeVisible();
    expect(completions).toBe(1);
    await expect(
        page.getByRole('heading', { name: 'Choose a restaurant' }),
    ).toHaveCount(0);
});

test('the browser completes configured TOTP after fresh password proof', async ({
    page,
}) => {
    await password(page, 'totp@example.test');
    await expect(page.getByLabel('Authenticator code')).toBeVisible();
    const code = execFileSync(
        'php',
        [
            '-r',
            'require "vendor/autoload.php"; echo (new PragmaRX\\Google2FA\\Google2FA)->getCurrentOtp("JBSWY3DPEHPK3PXP");',
        ],
        { encoding: 'utf8' },
    );
    await page.getByLabel('Authenticator code').fill(code);
    await page
        .getByRole('button', { name: 'Verify code', exact: true })
        .click();
    await expect(
        page.getByRole('heading', { name: 'Choose a restaurant' }),
    ).toBeVisible();
});

test('the browser signs a real WebAuthn assertion and still requires configured MFA', async ({
    page,
    context,
}) => {
    const cdp = await context.newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    const { authenticatorId } = await cdp.send(
        'WebAuthn.addVirtualAuthenticator',
        {
            options: {
                protocol: 'ctap2',
                transport: 'internal',
                hasResidentKey: true,
                hasUserVerification: true,
                isUserVerified: true,
                automaticPresenceSimulation: true,
            },
        },
    );
    const credential = JSON.parse(
        readFileSync(
            join(
                dirname(process.env.MECHERO_BROWSER_DATABASE!),
                'passkey.json',
            ),
            'utf8',
        ),
    );
    await cdp.send('WebAuthn.addCredential', { authenticatorId, credential });
    await page.goto('/dashboard-login');
    await page
        .getByRole('button', { name: 'Sign in with a passkey', exact: true })
        .click();
    await expect(page.getByLabel('Authenticator code')).toBeVisible();
    await page
        .getByRole('button', { name: 'Use a recovery code', exact: true })
        .click();
    await page.getByLabel('Recovery code').fill('browser-recovery-code');
    await page
        .getByRole('button', { name: 'Verify code', exact: true })
        .click();
    await expect(
        page.getByRole('heading', { name: 'Choose a restaurant' }),
    ).toBeVisible();
});

test('cancelling the browser passkey prompt consumes its server challenge', async ({
    page,
    context,
}) => {
    const cdp = await context.newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    const { authenticatorId } = await cdp.send(
        'WebAuthn.addVirtualAuthenticator',
        {
            options: {
                protocol: 'ctap2',
                transport: 'internal',
                hasResidentKey: true,
                hasUserVerification: true,
                isUserVerified: true,
                automaticPresenceSimulation: false,
            },
        },
    );
    const credential = JSON.parse(
        readFileSync(
            join(
                dirname(process.env.MECHERO_BROWSER_DATABASE!),
                'passkey.json',
            ),
            'utf8',
        ),
    );
    await cdp.send('WebAuthn.addCredential', { authenticatorId, credential });
    await page.goto('/dashboard-login');
    await page
        .getByRole('button', { name: 'Sign in with a passkey', exact: true })
        .click();
    await expect(
        page.getByRole('button', {
            name: 'Cancel passkey sign-in',
            exact: true,
        }),
    ).toBeVisible();
    const cancelled = page.waitForResponse(
        (response) =>
            response.url().endsWith('/dashboard-auth/passkey-challenge') &&
            response.request().method() === 'DELETE',
    );
    await page
        .getByRole('button', { name: 'Cancel passkey sign-in', exact: true })
        .click();
    expect((await cancelled).status()).toBe(204);
    await expect(page.getByRole('alert')).toContainText(
        'Passkey sign-in cancelled',
    );
    expect(
        (await context.cookies()).some(
            (cookie) => cookie.name === 'mechero_dashboard_passkey_local',
        ),
    ).toBe(false);
    await expect(
        page.getByRole('button', { name: 'Sign in', exact: true }),
    ).toBeEnabled();
});

test('a form opened before another tab signs in cannot submit under the replacement session', async ({
    page,
    context,
}) => {
    await password(page, 'test@example.com');
    await page.getByRole('link', { name: 'Test restaurant' }).click();
    await page.getByRole('link', { name: 'Products', exact: true }).click();
    await page.getByRole('link', { name: 'New product' }).click();
    await page.getByLabel('Product name').fill('Stale tab draft');
    const newer = await context.newPage();
    await password(newer, 'test@example.com');
    await expect(
        newer.getByRole('link', { name: 'Test restaurant' }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(
        page.getByRole('heading', { name: 'Access unavailable' }),
    ).toBeVisible();
    await page.getByRole('link', { name: 'Choose a restaurant' }).click();
    await expect(
        page.getByRole('link', { name: 'Test restaurant' }),
    ).toBeVisible();
});

test('accounts without configured MFA complete without another prompt and missing Web Locks disable sign-in', async ({
    page,
    context,
}) => {
    await password(page, 'test@example.com');
    await expect(
        page.getByRole('heading', { name: 'Choose a restaurant' }),
    ).toBeVisible();
    const unsupported = await context.newPage();
    await unsupported.addInitScript(() => {
        Reflect.deleteProperty(Object.getPrototypeOf(navigator), 'locks');
    });
    await unsupported.goto('/dashboard-login');
    await expect(unsupported.getByRole('alert')).toContainText('Web Locks');
    await expect(
        unsupported.getByRole('button', { name: 'Sign in', exact: true }),
    ).toBeDisabled();
    await expect(
        unsupported.getByRole('button', {
            name: 'Sign in with a passkey',
            exact: true,
        }),
    ).toBeDisabled();
});
