import { expect, test, type Page } from '@playwright/test';

async function signIn(page: Page, path: string, email: string) {
    await page.goto(path);
    await page.getByLabel('Email address').fill(email);
    await page.locator('#password').fill('password');
    await page.locator('button[type=submit]').click();
    await expect(page.getByLabel('Email address')).toHaveCount(0);
}

test('switching to a terminal clears personal tabs, history and incomplete sign-ins only in this browser', async ({
    page,
    context,
    browser,
    baseURL,
}) => {
    const second = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    await signIn(second, '/dashboard-login', 'directory@example.test');
    const account = await context.newPage();
    const dashboard = await context.newPage();
    const service = await context.newPage();
    await signIn(account, '/login', 'leaving@example.test');
    await signIn(dashboard, '/dashboard-login', 'directory@example.test');
    await signIn(service, '/service-login', 'service@example.test');
    await page.goto('/service-login');
    await page.getByRole('link', { name: 'Set up a shared terminal' }).click();
    await page.getByRole('link', { name: 'Cancel' }).click();
    await expect(page).toHaveURL(/\/service-login$/);
    for (const tab of [account, dashboard, service]) {
        await tab.reload();
        await expect(tab).not.toHaveURL(/login$/);
    }
    const pending = await context.newPage();
    await signIn(pending, '/dashboard-login', 'stale@example.test');
    await expect(pending.getByLabel('Authenticator code')).toBeVisible();
    await page.goto('/terminal');
    await page.getByRole('button', { name: 'Switch to terminal mode' }).click();
    for (const tab of [page, account, dashboard, service, pending]) {
        await expect(
            tab.getByText('This browser is in terminal mode'),
        ).toBeVisible();
        await expect(tab.locator('body')).not.toContainText(
            /Alma Reyes|Casa Norte|Casa Verde|@example.test/,
        );
    }
    const cookies = (await context.cookies()).map((c) => c.name);
    expect(cookies).toContain('__Host-mechero_terminal_mode');
    expect(
        cookies.filter((name) =>
            /mechero_(dashboard|personal_service)/.test(name),
        ),
    ).toEqual([]);
    await page.goBack();
    await expect(
        page.getByText('This browser is in terminal mode'),
    ).toBeVisible();
    await page.goto('/settings/profile');
    await expect(page).toHaveURL(/\/terminal$/);
    await page.getByRole('button', { name: 'Leave terminal mode' }).click();
    await expect(
        page.getByRole('link', { name: 'Sign in', exact: true }),
    ).toBeVisible();
    for (const path of ['/settings/profile', '/dashboard', '/service']) {
        await page.goto(path);
        await expect(page).toHaveURL(/login$/);
    }
    await second.reload();
    await expect(
        second.getByRole('link', { name: 'Casa Norte' }),
    ).toBeVisible();
    await second.close();
});

async function approve(target: Page, admin: Page, scan: boolean) {
    const code = await target.locator('dd').first().innerText();
    const id = await target.locator('dd').last().innerText();
    await expect(
        target.getByRole('img', { name: 'Pairing request QR code' }),
    ).toHaveJSProperty('complete', true);
    if (scan) {
        await signIn(admin, `/dashboard#pair=${code}`, 'service@example.test');
        await admin.getByRole('link', { name: 'Casa Verde' }).click();
    } else await admin.goto('/casa-verde/terminals');
    await admin.getByRole('button', { name: 'Centro' }).click();
    await admin.getByRole('button', { name: 'Pair a terminal' }).click();
    if (scan) await expect(admin.getByLabel('Request code')).toHaveValue(code);
    else await admin.getByLabel('Request code').fill(code);
    await admin.getByLabel('Terminal name').fill('Reception');
    await admin.getByRole('button', { name: 'Review pairing' }).click();
    await admin.getByLabel('Terminal ID on the shared screen').fill(id);
    await admin.getByLabel('Your account password').fill('password');
    await admin.getByRole('button', { name: 'Confirm pairing' }).click();
    await expect(admin.getByText('Finish on the terminal')).toBeVisible();
    await admin.getByRole('button', { name: 'Done', exact: true }).click();
    await target.getByRole('button', { name: 'Check approval' }).click();
    await expect(target.getByText('Casa Verde · Centro')).toBeVisible();
    await expect(target.locator('body')).not.toContainText('@example.test');
}

test('the QR destination and manual code both require approval and can be cancelled on the original screen', async ({
    page,
    browser,
    baseURL,
}) => {
    const admin = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    await page.goto('/terminal');
    await page.getByRole('button', { name: 'Switch to terminal mode' }).click();
    for (const scan of [true, false]) {
        await page.getByRole('button', { name: 'Start pairing' }).click();
        await approve(page, admin, scan);
        await page.getByRole('button', { name: 'Cancel pairing' }).click();
        await expect(
            page.getByRole('button', { name: 'Start pairing' }),
        ).toBeVisible();
        await expect(
            admin.getByText('No terminals in this branch.'),
        ).toBeVisible();
    }
    await admin.close();
});

test('a lost final response leaves one usable device and a cancelled renewal keeps the original deadline', async ({
    page,
    context,
    browser,
    baseURL,
}) => {
    const admin = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    await page.goto('/terminal');
    await page.getByRole('button', { name: 'Switch to terminal mode' }).click();
    await page.getByRole('button', { name: 'Start pairing' }).click();
    await approve(page, admin, true);
    const proofs = async () =>
        (await context.cookies()).filter((c) =>
            c.name.startsWith('__Host-mechero_device_'),
        );
    const [proof] = await proofs();
    expect(
        proof.secure &&
            proof.httpOnly &&
            proof.domain === 'localhost' &&
            proof.path === '/',
    ).toBeTruthy();
    await page.route(
        '**/terminal/pairing/complete',
        async (route) => {
            const result = await route.fetch();
            expect(result.ok()).toBe(true);
            await route.abort();
        },
        { times: 1 },
    );
    await page.getByRole('button', { name: 'Complete pairing' }).click();
    await expect(page.getByText(/Reload to check/)).toBeVisible();
    await page.reload();
    const deadline = await page.getByText(/Authorized until/).innerText();
    await page.getByRole('button', { name: 'Renew authorization' }).click();
    await approve(page, admin, false);
    await page.getByRole('button', { name: 'Cancel pairing' }).click();
    await expect(page.getByText(deadline)).toBeVisible();
    expect((await proofs()).map((c) => c.name)).toEqual([proof.name]);
    await page.getByRole('button', { name: 'Renew authorization' }).click();
    await approve(page, admin, false);
    await page.getByRole('button', { name: 'Complete pairing' }).click();
    await expect(page.getByText(/Authorized until/)).toBeVisible();
    const renewed = await proofs();
    expect(renewed).toHaveLength(1);
    expect(renewed[0].name).not.toBe(proof.name);
    await admin.getByRole('button', { name: 'Centro' }).click();
    await expect(
        admin.getByRole('heading', { name: /Reception #/ }),
    ).toHaveCount(1);
    await admin.getByRole('button', { name: 'Revoke access' }).click();
    await admin.getByRole('button', { name: 'Confirm revocation' }).click();
    await expect(admin.getByText('revoked', { exact: true })).toBeVisible();
    await page.reload();
    await expect(
        page.getByRole('button', { name: 'Start pairing' }),
    ).toBeVisible();
    await admin.close();
});
