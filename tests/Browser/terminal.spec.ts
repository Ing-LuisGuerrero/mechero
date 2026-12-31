import { expect, test, type Page, type Request } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import type { Ticket } from '../../resources/js/components/ticket-grid';

function sql(query: string) {
    execFileSync('php', [
        '-r',
        `(new PDO('sqlite:'.getenv('MECHERO_BROWSER_DATABASE')))->exec($argv[1]);`,
        query,
    ]);
}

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
    await signIn(second, '/login?dashboard=1', 'directory@example.test');
    const account = await context.newPage();
    const dashboard = await context.newPage();
    const service = await context.newPage();
    await signIn(account, '/login', 'directory@example.test');
    await dashboard.goto('/dashboard');
    await expect(
        dashboard.getByRole('link', { name: 'Casa Norte' }),
    ).toBeVisible();
    await signIn(service, '/service-login', 'service@example.test');
    await page.goto('/service-login');
    await page.getByRole('link', { name: 'Set up a shared terminal' }).click();
    await page.getByRole('link', { name: 'Cancel' }).click();
    await expect(page).toHaveURL(/\/service-login$/);
    for (const tab of [account, dashboard, service]) {
        await tab.reload();
        await expect(tab).not.toHaveURL(/login(?:\?dashboard=1)?$/);
    }
    const pending = await context.newPage();
    await signIn(pending, '/service-login', 'stale@example.test');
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
        await expect(page).toHaveURL(/login(?:\?dashboard=1)?$/);
    }
    await second.reload();
    await expect(
        second.getByRole('link', { name: 'Casa Norte' }),
    ).toBeVisible();
    await second.close();
});

async function approve(
    target: Page,
    admin: Page,
    scan: boolean,
    restaurant = 'Casa Verde',
) {
    const code = await target.locator('dd').first().innerText();
    const id = await target.locator('dd').last().innerText();
    await expect(
        target.getByRole('img', { name: 'Pairing request QR code' }),
    ).toHaveJSProperty('complete', true);
    if (scan) {
        const login = admin.waitForRequest(
            (request) =>
                request.method() === 'POST' &&
                request.url().endsWith('/login?dashboard=1'),
        );
        await signIn(
            admin,
            `/dashboard#pair=${code}`,
            restaurant === 'Casa Verde'
                ? 'service@example.test'
                : 'terminal@example.test',
        );
        expect((await login).postData()).not.toContain(code);
        await admin.getByRole('link', { name: restaurant }).click();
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
    await expect(target.getByText(`${restaurant} · Centro`)).toBeVisible();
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

async function openService(page: Page, admin: Page) {
    await page.goto('/terminal');
    await page.getByRole('button', { name: 'Switch to terminal mode' }).click();
    await page.getByRole('button', { name: 'Start pairing' }).click();
    await approve(page, admin, true, 'Casa Cobre');
    await page.getByRole('button', { name: 'Complete pairing' }).click();
    await page.getByRole('link', { name: 'Open Service' }).click();
    await expect(page.getByText('Select your name')).toBeVisible();
}

async function unlock(page: Page, name = 'Alma Vidal', pin = '047293') {
    await page.getByRole('button', { name }).click();
    await page.getByLabel('Six-digit Service PIN').fill(pin);
    await page.getByRole('button', { name: 'Unlock Service' }).click();
}

test('a shared workspace discards the previous employee across late responses and history', async ({
    page,
    browser,
    baseURL,
}) => {
    const admin = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    await openService(page, admin);
    await admin.close();
    const ana = () => unlock(page, 'Ana López', '385107');
    const empty = page.getByText('Sin funciones asignadas');
    const lock = page.getByRole('button', { name: 'Lock', exact: true });
    const change = page.getByRole('button', { name: 'Switch employee' });
    await ana();
    const floor = page.getByText('3 free / 3 total');
    await expect(floor).toBeVisible();
    for (const width of [1280, 320, 360]) {
        await page.setViewportSize({ width, height: 740 });
        await expect(page.getByText('Ana López')).toBeVisible();
        await expect(page.getByText('Casa Cobre')).toBeVisible();
        await expect(page.getByText('Centro')).toBeVisible();
        await expect(page.getByText('Switch branch')).toHaveCount(0);
        await expect(lock).toBeInViewport();
        await expect(change).toBeInViewport();
        const menu = page.getByRole('navigation', { name: 'Service' });
        await expect(menu).toBeInViewport();
        const top = (await menu.boundingBox())!.y;
        expect(top > (await floor.boundingBox())!.y).toBe(width < 768);
        await page.getByRole('button', { name: 'Patio' }).click();
        await page.getByRole('button', { name: 'List' }).click();
        await expect(page.getByRole('listitem')).toHaveCount(2);
        await expect(page.getByText('2 free / 2 total')).toBeVisible();
        await page.getByRole('button', { name: 'All zones' }).click();
        await page.getByRole('button', { name: 'Floor' }).click();
    }
    await lock.click();
    await expect(page.getByText('Select your name')).toBeVisible();
    await expect(floor).toHaveCount(0);
    await ana();
    await expect(floor).toBeVisible();
    const held = Promise.withResolvers<void>();
    const release = Promise.withResolvers<void>();
    await page.route(
        '**/terminal/activity',
        async (route) => {
            const response = await route.fetch();
            held.resolve();
            await release.promise;
            await route.fulfill({ response });
        },
        { times: 1 },
    );
    await page.keyboard.press('a');
    await held.promise;
    await change.click();
    await unlock(page, 'Carlos Díaz', '689204');
    await expect(empty).toBeVisible();
    const late = page.waitForResponse('**/terminal/activity');
    release.resolve();
    expect((await (await late).json()).actor.name).toBe('Ana López');
    const check = async () => {
        await expect(
            page.getByRole('heading', { name: 'Carlos Díaz' }),
        ).toBeVisible();
        await expect(empty).toBeVisible();
        await expect(page.getByRole('navigation')).toHaveCount(0);
        await expect(page.locator('body')).not.toContainText(
            /Patio|Window|free \/|seats/,
        );
        await expect(page.getByText('Ana López')).toHaveCount(0);
    };
    await check();
    await page.reload();
    await check();
    await page.goto('/terminal');
    await page.goBack();
    await check();
    await lock.click();
    await expect(page.getByText('Select your name')).toBeVisible();
});

test('switching ends access in both tabs even if the next employee cancels or a lock fails', async ({
    page,
    context,
    browser,
    baseURL,
}) => {
    const admin = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    await openService(page, admin);
    const tab = await context.newPage();
    await tab.goto('/terminal/service');
    await expect(tab.locator('li')).toHaveText([
        'Alma Vidal',
        'Ana López',
        'Carlos Díaz',
        'Inés Luna',
        'Mario Cruz',
    ]);
    await expect(tab.locator('body')).not.toContainText(/@|PIN|owner|Floor/i);
    await page.route(
        '**/terminal/unlock',
        (route) => route.fulfill({ status: 429 }),
        { times: 1 },
    );
    await unlock(page);
    await expect(page.getByRole('alert')).toContainText(
        'No PIN attempt was counted',
    );
    await unlock(page, 'Alma Vidal', '731905');
    await expect(page.getByRole('alert')).toContainText('Could not unlock');
    await tab.getByRole('button', { name: 'Mario Cruz' }).click();
    await tab.getByLabel('Six-digit Service PIN').fill('456');
    await unlock(page);
    for (const view of [page, tab]) {
        await expect(
            view.getByRole('heading', { name: 'Alma Vidal' }),
        ).toBeVisible();
        await expect(view.locator('input')).toHaveCount(0);
    }
    await tab.getByRole('button', { name: 'Switch employee' }).click();
    await expect(page.getByText('Select your name')).toBeVisible();
    await tab.getByRole('button', { name: 'Mario Cruz' }).click();
    await expect(tab.getByLabel('Six-digit Service PIN')).toHaveValue('');
    await tab.getByRole('button', { name: 'Cancel' }).click();
    await page.reload();
    await unlock(page, 'Inés Luna', '731905');
    await expect(tab.getByRole('heading', { name: 'Inés Luna' })).toBeVisible();
    await page.route('**/terminal/lock', (route) => route.abort(), {
        times: 1,
    });
    await page.getByRole('button', { name: 'Lock', exact: true }).click();
    await expect(tab.getByText(/Lock not confirmed/)).toBeVisible();
    for (const view of [page, tab]) {
        await expect(view.getByText('Sin funciones asignadas')).toHaveCount(0);
        await expect(view.getByText('Inés Luna')).toHaveCount(0);
    }
    await page.reload();
    const retry = Promise.withResolvers<void>();
    await page.route(
        '**/terminal/lock',
        async (route) => {
            await retry.promise;
            await route.continue();
        },
        { times: 1 },
    );
    await page.getByRole('button', { name: 'Retry lock' }).click();
    try {
        await expect(page.getByText('Locking…')).toBeVisible();
        await expect(page.getByText('Sin funciones asignadas')).toHaveCount(0);
        await expect(page.getByText('Inés Luna')).toHaveCount(0);
    } finally {
        retry.resolve();
    }
    await expect(tab.getByText('Select your name')).toBeVisible();
    await admin.close();
});

test('suspending a branch locks its terminal and an old review cannot suspend it again after reactivation', async ({
    page,
    browser,
    baseURL,
}) => {
    const owner = await browser.newContext({
        baseURL,
        ignoreHTTPSErrors: true,
    });
    const admin = await owner.newPage();
    await openService(page, admin);
    await unlock(page);
    await expect(page.getByText('Sin funciones asignadas')).toBeVisible();

    await admin.setViewportSize({ width: 360, height: 740 });
    const stale = await owner.newPage();
    for (const tab of [admin, stale]) {
        await tab.goto('/casa-cobre/establishment');
        await tab
            .getByRole('button', { name: 'Suspend branch /centro' })
            .click();
        await expect(tab.getByRole('dialog')).toContainText('Centro /centro');
    }
    const dialog = admin.getByRole('dialog');
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(admin.getByText('Service available')).toBeVisible();
    await admin.getByRole('button', { name: 'Suspend branch /centro' }).click();
    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await admin.route('**/centro/suspend', async (route) => {
        await gate;
        await route.continue();
    });
    const confirm = dialog.getByRole('button', { name: 'Suspend branch' });
    await confirm.click();
    try {
        await expect(confirm).toBeDisabled();
        await expect(confirm).toContainText('Suspending');
        await expect(
            dialog.getByRole('button', { name: 'Cancel' }),
        ).toBeDisabled();
    } finally {
        release();
    }
    await expect(admin.getByText('Service suspended')).toBeVisible();
    await page.reload();
    await expect(page.getByRole('alert')).toContainText('unavailable');
    await expect(page.locator('body')).not.toContainText(
        /Alma Vidal|Inés Luna|Select your name/,
    );

    await admin.getByRole('button', { name: 'Review reactivation' }).click();
    await expect(dialog).toContainText('Staff must unlock terminals again');
    await dialog.getByRole('button', { name: 'Reactivate branch' }).click();
    await expect(admin.getByText('Service available')).toBeVisible();
    await page.getByRole('button', { name: 'Check again' }).click();
    await expect(page.getByText('Select your name')).toBeVisible();
    await unlock(page);
    await expect(page.getByText('Sin funciones asignadas')).toBeVisible();
    await stale
        .getByRole('dialog')
        .getByRole('button', { name: 'Suspend branch' })
        .click();
    await expect(stale.getByRole('alert')).toContainText('The branch changed');
    await page.reload();
    await expect(page.getByText('Sin funciones asignadas')).toBeVisible();
    await owner.close();
});

test('a resumed terminal rechecks deadlines, stale selections, branch access and remote revocation without renewing on reads', async ({
    page,
    browser,
    baseURL,
}) => {
    const admin = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    await openService(page, admin);
    const branch =
        "WHERE slug = 'centro' AND restaurant_id = (SELECT id FROM teams WHERE slug = 'casa-cobre')";
    const resume = () =>
        page.evaluate(() =>
            document.dispatchEvent(new Event('visibilitychange')),
        );
    await page.getByRole('button', { name: 'Alma Vidal' }).click();
    await page.getByLabel('Six-digit Service PIN').fill('047293');
    sql(
        `UPDATE branches SET is_active = 0 ${branch}; UPDATE branches SET is_active = 1 ${branch}`,
    );
    await page.getByRole('button', { name: 'Unlock Service' }).click();
    await expect(page.getByRole('alert')).toContainText('Could not unlock');
    let activities = 0;
    page.on('request', (request) => {
        if (request.url().endsWith('/terminal/activity')) activities++;
    });
    for (const column of ['idle_expires_at', 'absolute_expires_at']) {
        await unlock(page);
        await expect(page.getByText('Sin funciones asignadas')).toBeVisible();
        const before = activities;
        await page.mouse.move(540, 280);
        await resume();
        await expect(page.getByText('Sin funciones asignadas')).toBeVisible();
        expect(activities).toBe(before);
        const input = page.waitForResponse('**/terminal/activity');
        await page.keyboard.press('a');
        expect((await input).ok()).toBe(true);
        sql(
            `UPDATE terminal_employee_sessions SET ${column} = datetime('now','-1 second')`,
        );
        let release!: () => void;
        const gate = new Promise<void>((resolve) => {
            release = resolve;
        });
        await page.route(
            '**/terminal/screen',
            async (route) => {
                await gate;
                await route.continue();
            },
            { times: 1 },
        );
        await resume();
        await expect(page.getByText('Checking access…')).toBeVisible();
        await expect(page.getByText('Alma Vidal')).toHaveCount(0);
        release();
        await expect(page.getByText('Select your name')).toBeVisible();
    }
    await unlock(page);
    await expect(page.getByText('Sin funciones asignadas')).toBeVisible();
    sql(`UPDATE branches SET is_active = 0 ${branch}`);
    await resume();
    await expect(page.getByRole('alert')).toContainText('unavailable');
    await expect(page.getByText('Alma Vidal')).toHaveCount(0);
    sql(`UPDATE branches SET is_active = 1 ${branch}`);
    await page.getByRole('button', { name: 'Check again' }).click();
    await unlock(page);
    await expect(page.getByText('Sin funciones asignadas')).toBeVisible();
    await admin.getByRole('button', { name: 'Centro' }).click();
    await admin.getByRole('button', { name: 'Revoke access' }).last().click();
    await admin.getByRole('button', { name: 'Confirm revocation' }).click();
    await expect(
        admin.getByText('revoked', { exact: true }).last(),
    ).toBeVisible();
    await resume();
    await expect(page.getByRole('alert')).toContainText('unavailable');
    await expect(page.getByText('Alma Vidal')).toHaveCount(0);
    await admin.close();
});

async function checkExhaustedAutosave(page: Page) {
    const click = (name: string) =>
        page.getByRole('button', { name, exact: true }).click();
    await click('Edit Burger');
    const edits: { operation: string; note: string; version: number }[] = [];
    await page.route(
        '**/orders',
        async (route) => {
            edits.push(route.request().postDataJSON());
            if (edits.length > 3) return route.continue();
            await route.fetch();
            await route.abort();
        },
        { times: 5 },
    );
    const drawer = page.getByRole('dialog');
    const note = drawer.getByLabel('Note (optional)');
    await note.fill('No');
    await expect(drawer.getByText('Reconnecting…')).toBeVisible();
    await note.fill('No onion');
    await expect(drawer.getByText('Retry', { exact: true })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(note).toHaveValue('No onion');
    await click('Retry');
    await click('Done · 240.00');
    await expect(page.getByText('No onion', { exact: true })).toBeVisible();
    expect(edits).toHaveLength(5);
    expect(edits.slice(0, 4)).toEqual(Array(4).fill(edits[0]));
    expect(edits[4]).toMatchObject({
        note: 'No onion',
        version: edits[0].version + 1,
    });
    expect(edits[4].operation).not.toBe(edits[0].operation);
}

async function reviewOrder(page: Page) {
    await page.getByRole('button', { name: /Review order/ }).click();
}

async function hold(page: Page, name: string) {
    await page.getByRole('button', { name, exact: true }).click({ delay: 950 });
}

async function returnToTables(page: Page) {
    await page.getByRole('button', { name: 'Back to menu' }).click();
    await page.getByRole('button', { name: 'Tables', exact: true }).click();
}

async function checkOrders(terminal: Page, personal: Page) {
    const click = (tab: Page, name: string) =>
        tab.getByRole('button', { name, exact: true }).click();
    const open = (tab: Page) => click(tab, 'Open menu · 2');
    await open(personal);
    await expect(personal.getByRole('dialog')).toHaveCount(0);
    await expect(
        personal.getByRole('heading', { name: 'Tables' }),
    ).toBeHidden();
    await personal.getByLabel('Category').selectOption('Food');
    await expect(
        personal.getByRole('button', { name: 'Quick add Water' }),
    ).toHaveCount(0);
    await personal.getByLabel('Category').selectOption('');
    const desktop = personal.viewportSize()!;
    await personal.setViewportSize({ width: 375, height: 812 });
    await personal.getByRole('button', { name: /Food Burger/ }).click();
    await click(personal, 'Add note');
    await click(personal, 'Increase quantity');
    await personal.getByLabel('Note (optional)').fill('No onion');
    const adding = Promise.withResolvers<void>();
    const attempts: string[] = [];
    await personal.route(
        '**/orders',
        async (route) => {
            attempts.push(route.request().postData()!);
            await adding.promise;
            if (attempts.length === 1) return route.fulfill({ status: 503 });
            // Commit the second attempt, then lose both acknowledgements.
            if (attempts.length === 4) return route.continue();
            await route.fetch();
            await route.abort();
        },
        { times: 4 },
    );
    await click(personal, 'Add to unsent · 240.00');
    for (const label of [
        'Note (optional)',
        'Quantity',
        'Increase quantity',
        'Decrease quantity',
    ])
        await expect(
            personal.getByLabel(label, { exact: true }),
        ).toBeDisabled();
    const dialog = personal.getByRole('dialog');
    await expect(dialog.locator('button:enabled')).toHaveCount(0);
    await personal.keyboard.press('Escape');
    await expect(dialog).toBeVisible();
    adding.resolve();
    await expect(dialog.getByText('Reconnecting…')).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Retry' })).toBeEnabled();
    expect(attempts).toHaveLength(3);
    await expect(dialog.getByLabel('Note (optional)')).toHaveValue('No onion');
    await expect(dialog.getByLabel('Quantity', { exact: true })).toHaveValue(
        '2',
    );
    await click(personal, 'Retry');
    await expect(dialog).toBeHidden();
    expect(attempts).toHaveLength(4);
    expect(new Set(attempts).size).toBe(1);
    await reviewOrder(personal);
    await expect(personal.getByText('Unsent · 1')).toBeVisible();
    await personal.setViewportSize(desktop);
    await expect(personal.getByText('2 × Burger')).toBeVisible();
    const interrupted = Promise.withResolvers<void>();
    await personal.route(
        '**/orders',
        async (route) => {
            await route.fetch();
            interrupted.resolve();
            await route.abort();
        },
        { times: 1 },
    );
    await click(personal, 'Increase Burger');
    await interrupted.promise;
    await personal.context().setOffline(true);
    try {
        await expect(
            personal.getByRole('button', { name: 'Retry', exact: true }),
        ).toBeVisible();
    } finally {
        await personal.context().setOffline(false);
    }
    await expect(personal.getByText('3 × Burger')).toBeVisible();
    await click(personal, 'Decrease Burger');
    await expect(personal.getByText('2 × Burger')).toBeVisible();
    await checkExhaustedAutosave(personal);
    await click(personal, 'Edit Burger');
    const edits: string[] = [];
    const track = (request: Request) => {
        if (request.url().endsWith('/orders'))
            edits.push(request.postDataJSON().note);
    };
    personal.on('request', track);
    const now = Date.now();
    await personal.clock.install({ time: now });
    await personal.clock.pauseAt(now + 1000);
    const personalNote = personal.getByLabel('Note (optional)');
    await personalNote.fill('No');
    await personal.clock.runFor(300);
    await personalNote.fill('No onion\u200b');
    await personal.clock.runFor(300);
    expect(edits).toEqual([]);
    await personal.getByLabel('Quantity', { exact: true }).focus();
    await expect.poll(() => edits).toEqual(['No onion\u200b']);
    await personal.clock.resume();
    await click(personal, 'Done · 240.00');
    personal.off('request', track);
    expect(edits).toEqual(['No onion\u200b']);
    await click(personal, 'Back to menu');
    await click(terminal, 'Lock');
    await unlock(terminal, 'Inés Luna', '731905');
    await open(terminal);
    await reviewOrder(terminal);
    await expect(terminal.getByText('No onion')).toBeVisible();
    await click(terminal, 'Back to menu');
    for (const [tab, columns] of [
        [personal, 4],
        [terminal, 2],
    ] as const) {
        const cards = tab
            .getByRole('region', { name: 'Menu' })
            .getByRole('article');
        await expect(cards).toHaveCount(6);
        expect(
            await cards.evaluateAll(
                (nodes) =>
                    new Set(nodes.map((el) => el.getBoundingClientRect().left))
                        .size,
            ),
        ).toBe(columns);
    }
    await reviewOrder(terminal);
    await reviewOrder(personal);
    await expect(
        terminal.getByRole('button', { name: 'Edit Burger' }),
    ).toBeInViewport();
    expect(
        await terminal
            .getByRole('main')
            .evaluate((el) => el.scrollWidth <= el.clientWidth),
    ).toBe(true);
    await click(terminal, 'Edit Burger');
    const drawer = terminal.getByRole('dialog');
    await expect(drawer).toHaveCSS('width', '320px');
    await drawer.getByRole('button', { name: 'No onion' }).click();
    await expect(drawer).toHaveCSS('height', '703px');
    const pull = async (distance: number) => {
        const handle = drawer.getByRole('button', { name: /product$/ });
        await handle.hover();
        const box = (await handle.boundingBox())!;
        await terminal.mouse.down();
        await terminal.mouse.move(
            box.x + box.width / 2,
            box.y + box.height / 2 + distance,
            { steps: 8 },
        );
        await terminal.mouse.up();
    };
    await pull(150);
    await expect(
        drawer.getByRole('button', { name: 'No onion' }),
    ).toBeVisible();
    await expect(drawer).toHaveCSS('height', '332px');
    await pull(-100);
    await expect(drawer.getByLabel('Note (optional)')).toBeVisible();
    await expect(drawer.getByLabel('Note (optional)')).toHaveValue('No onion');
    const quantity = drawer.getByLabel('Quantity', { exact: true });
    await quantity.fill('');
    await drawer.getByLabel('Note (optional)').fill('No onion or cheese');
    await terminal.keyboard.press('Escape');
    await expect(drawer.getByRole('alert')).toContainText('Enter a quantity');
    await drawer.getByRole('button', { name: 'Close' }).click();
    await click(terminal, 'Collapse product');
    await expect(
        drawer.getByRole('button', { name: 'No onion or cheese' }),
    ).toBeInViewport({ ratio: 1 });
    await pull(120);
    await drawer.getByRole('button', { name: 'No onion or cheese' }).click();
    await expect(drawer.getByLabel('Note (optional)')).toHaveValue(
        'No onion or cheese',
    );
    await quantity.fill('2');
    await click(terminal, 'Done · 240.00');
    await expect(drawer).toBeHidden();
    await click(terminal, 'Edit Burger');
    await drawer.getByRole('button', { name: 'No onion or cheese' }).click();
    const committed = Promise.withResolvers<void>();
    const drop = Promise.withResolvers<void>();
    await terminal.route(
        '**/terminal/orders',
        async (route) => {
            await route.fetch();
            committed.resolve();
            await drop.promise;
            await route.abort();
        },
        { times: 1 },
    );
    const note = drawer.getByLabel('Note (optional)');
    await note.fill('No');
    await quantity.focus();
    await committed.promise;
    await note.fill('No onion or cheese');
    drop.resolve();
    await expect(drawer.getByText('Reconnecting…')).toBeVisible();
    await expect(note).toHaveValue('No onion or cheese');
    await click(terminal, 'Done · 240.00');
    await expect(drawer).toBeHidden();
    await click(terminal, 'Edit Burger');
    await pull(120);
    await expect(drawer).toBeHidden();
    await click(personal, 'Refresh bill');
    await expect(personal.getByText('No onion or cheese')).toBeVisible();
    for (const tab of [personal, terminal]) await click(tab, 'Edit Burger');
    await drawer.getByRole('button', { name: 'No onion or cheese' }).click();
    await personal.getByLabel('Quantity', { exact: true }).fill('3');
    await click(personal, 'Done · 360.00');
    const held = Promise.withResolvers<void>();
    const release = Promise.withResolvers<void>();
    await terminal.route(
        '**/terminal/orders',
        async (route) => {
            const response = await route.fetch();
            held.resolve();
            await release.promise;
            await route.fulfill({ response });
        },
        { times: 1 },
    );
    await terminal.getByLabel('Quantity', { exact: true }).fill('4');
    await held.promise;
    await drawer.getByLabel('Note (optional)').fill('No onion or salt');
    await quantity.fill('');
    release.resolve();
    await expect(
        drawer.getByRole('button', { name: /Review changes/ }),
    ).toBeDisabled();
    await quantity.pressSequentially('12', { delay: 120 });
    await expect(quantity).toHaveValue('12');
    await click(terminal, 'Review changes');
    await expect(
        terminal.getByText('Saved: 3 · No onion or cheese'),
    ).toBeVisible();
    await expect(
        terminal.getByText('Proposed: 12 · No onion or salt'),
    ).toBeVisible();
    await expect(
        terminal.getByRole('button', { name: 'Back to menu' }),
    ).toBeDisabled();
    await expect(terminal.getByRole('region', { name: 'Menu' })).toBeHidden();
    await click(terminal, 'Use proposed change');
    await expect(terminal.getByText('12 × Burger')).toBeVisible();
    await click(terminal, 'Back to menu');
    await terminal.route(
        '**/terminal/orders',
        async (route) => {
            await route.fetch();
            await route.abort();
        },
        { times: 1 },
    );
    await click(terminal, 'Quick add Water');
    await reviewOrder(terminal);
    await expect(terminal.getByText('Unsent · 2')).toBeVisible();
    await terminal.route(
        '**/terminal/orders',
        async (route) => {
            await route.fetch();
            await route.abort();
        },
        { times: 1 },
    );
    await click(terminal, 'Remove Water');
    await expect(terminal.getByText('Unsent · 1')).toBeVisible();
    await expect(
        terminal.getByText(/removed or sent on another device/),
    ).toHaveCount(0);
    const waterAttempts: { automatic_retry?: boolean; operation: string }[] =
        [];
    await click(terminal, 'Back to menu');
    let deniedAt = 0;
    await terminal.route(
        '**/terminal/orders',
        async (route) => {
            waterAttempts.push(route.request().postDataJSON());
            if (waterAttempts.length === 2) {
                deniedAt = Date.now();
                return route.fulfill({
                    status: 429,
                    headers: { 'Retry-After': '1' },
                });
            }
            if (waterAttempts.length === 3) return route.continue();
            const response = await route.fetch();
            expect(response.status()).toBe(200);
            await terminal.route(
                '**/terminal/screen',
                (r) =>
                    r.fulfill({ status: 429, headers: { 'Retry-After': '1' } }),
                { times: 1 },
            );
            await route.fulfill({ response, body: '{"actor":' });
        },
        { times: 3 },
    );
    await click(terminal, 'Quick add Water');
    const retry = terminal.getByRole('button', { name: 'Retry', exact: true });
    await expect(retry).toBeEnabled();
    expect(Date.now() - deniedAt).toBeGreaterThanOrEqual(1000);
    expect(waterAttempts).toHaveLength(2);
    await retry.click();
    await expect(terminal.getByText('1 × Water')).toBeVisible();
    expect(waterAttempts).toEqual([
        waterAttempts[0],
        { ...waterAttempts[0], automatic_retry: true },
        waterAttempts[0],
    ]);
    await expect(terminal.getByText('Unsent · 2')).toBeVisible();
    await hold(personal, 'Send to preparation · 360.00');
    await expect(personal.getByText(/The round changed/)).toBeVisible();
    const ticket = terminal.getByRole('complementary', { name: 'Ticket' });
    await click(terminal, 'Back to menu');
    await terminal.getByLabel('Category').selectOption('Food');
    await reviewOrder(terminal);
    await ticket.getByLabel('Table details').click();
    await click(terminal, 'Update guest count');
    const count = drawer.getByRole('spinbutton', { name: 'Guest count' });
    await expect(
        terminal.getByRole('heading', { name: 'Tables' }),
    ).toBeHidden();
    await expect(count).toBeInViewport();
    await expect(count).toHaveValue('4');
    await expect(drawer).toHaveCount(1);
    await expect(drawer).toContainText('This does not change the bill.');
    await expect(drawer.getByRole('button', { name: 'Save' })).toBeDisabled();
    await count.fill('2');
    await click(terminal, 'Decrease guest count');
    await expect(count).toHaveValue('1');
    await expect(
        drawer.getByRole('button', { name: 'Decrease guest count' }),
    ).toBeDisabled();
    await click(terminal, 'Increase guest count');
    await click(terminal, 'Increase guest count');
    await expect(count).toHaveValue('3');
    await click(terminal, 'Save');
    await expect(ticket).toContainText('3 guests');
    await click(terminal, 'Back to menu');
    await expect(
        terminal.getByRole('button', { name: 'Quick add Burger' }),
    ).toBeVisible();
    await expect(
        terminal.getByRole('button', { name: 'Quick add Water' }),
    ).toHaveCount(0);
    await reviewOrder(terminal);
    await ticket.getByLabel('Table details').click();
    await expect(ticket).toContainText('12 × Burger');
    await expect(ticket).toContainText('1 × Water');
    await expect(ticket).toContainText('Send to preparation · 1450.00');
    const sending = Promise.withResolvers<void>();
    const roundCommitted = Promise.withResolvers<void>();
    await personal.route(
        '**/orders',
        async (route) => {
            await route.fetch();
            roundCommitted.resolve();
            await sending.promise;
            await route.abort();
        },
        { times: 1 },
    );
    await hold(personal, 'Send to preparation · 1450.00');
    await expect(
        personal.getByRole('button', { name: 'Back to menu', exact: true }),
    ).toBeDisabled();
    await roundCommitted.promise;
    await click(terminal, 'Update guest count');
    await terminal.getByRole('spinbutton', { name: 'Guest count' }).fill('5');
    await click(terminal, 'Save');
    await expect(ticket).toContainText('5 guests');
    sending.resolve();
    await expect(personal.getByText('Round 1 was already sent.')).toBeVisible();
    await hold(terminal, 'Send to preparation · 1450.00');
    await expect(terminal.getByText('Round 1 was already sent.')).toBeVisible();
    await expect(ticket).toContainText('5 guests');
    await personal.reload();
    await open(personal);
    await reviewOrder(personal);
    await expect(
        personal.getByRole('complementary', { name: 'Ticket' }),
    ).toContainText('5 guests');
    await expect(personal.getByText('No onion or salt')).toBeVisible();
    await expect(personal.getByText('MXN 1450.00')).toBeVisible();
    await expect(personal.getByText('Pending', { exact: true })).toBeVisible();
    await expect(personal.getByText('Ready', { exact: true })).toBeVisible();
    await returnToTables(terminal);
    await returnToTables(personal);
}

test('personal Service and a stale terminal see the same party without exposing bill details to floor readers', async ({
    page,
    browser,
    baseURL,
}) => {
    const context = await browser.newContext({
        baseURL,
        ignoreHTTPSErrors: true,
    });
    const personal = await context.newPage();
    test.setTimeout(60000);
    await openService(page, personal);
    await unlock(page, 'Inés Luna', '731905');
    await page.setViewportSize({ width: 320, height: 740 });
    await signIn(personal, '/service-login', 'terminal@example.test');
    await personal.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    const observer = await context.newPage();
    await observer.goto(personal.url());
    await expect(observer.getByText('3 free / 3 total')).toBeVisible();
    const seat = (tab: Page) =>
        tab.getByRole('button', { name: 'Open bill', exact: true });
    for (const tab of [personal, page]) {
        await tab.getByRole('button', { name: 'Open bill · 2' }).click();
        await tab.getByLabel('Guest count').fill(tab === personal ? '7' : '3');
    }
    await expect(personal.getByText(/exceeds the table/)).toBeVisible();
    await expect(page.getByText(/exceeds the table/)).toHaveCount(0);
    const committed = Promise.withResolvers<void>();
    const deliver = Promise.withResolvers<void>();
    await personal.route('**/bills', async (route) => {
        if (route.request().method() !== 'POST') return route.continue();
        const response = await route.fetch();
        committed.resolve();
        await deliver.promise;
        await route.fulfill({ response });
    });
    await seat(personal).click();
    await committed.promise;
    await seat(page).click();
    await expect(
        page.getByText('Table 2 changed. Check the updated floor.'),
    ).toBeVisible();
    await observer.getByRole('button', { name: 'List' }).click();
    await expect(observer.getByText('2 free / 3 total')).toBeVisible();
    await expect(observer.getByText(/7 guests/)).toBeVisible();
    await page.getByRole('button', { name: 'List' }).click();
    await expect(page.getByText(/7 guests/)).toBeVisible();
    await page.getByRole('button', { name: 'Open menu · 2' }).click();
    await reviewOrder(page);
    await page.getByLabel('Table details').click();
    await expect(
        page.getByRole('complementary', { name: 'Ticket' }),
    ).toContainText('Inés Luna');
    await returnToTables(page);
    await page.getByRole('button', { name: 'Open bill · Window' }).click();
    await page.getByLabel('Guest count').fill('5');
    await expect(page.getByText(/exceeds the table/)).toHaveCount(0);
    // The confirmed opening must update the terminal even if the next poll stalls.
    const resumePolling = Promise.withResolvers<void>();
    await page.route('**/terminal/screen', async (route) => {
        await resumePolling.promise;
        await route.continue();
    });
    await seat(page).click();
    await expect(page.getByText('1 free / 3 total')).toBeVisible();
    resumePolling.resolve();
    await personal.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    );
    await expect(personal.getByText('1 free / 3 total')).toBeAttached();
    // A delayed opening must not undo the newer read, even before another poll.
    const resumeReads = Promise.withResolvers<void>();
    await personal.route('**/bills', async (route) => {
        await resumeReads.promise;
        await route.continue();
    });
    deliver.resolve();
    await expect(personal.getByRole('dialog')).toHaveCount(0);
    expect(await personal.getByText('1 free / 3 total').count()).toBe(1);
    await expect(
        personal.getByRole('button', { name: 'Open bill · Window' }),
    ).toHaveCount(0);
    resumeReads.resolve();
    await personal.unrouteAll({ behavior: 'wait' });
    await observer.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    );
    await expect(observer.getByText('1 free / 3 total')).toBeVisible();
    await expect(
        observer.getByRole('button', { name: 'List' }),
    ).toHaveAttribute('aria-pressed', 'true');
    await observer.close();
    const edit = async (tab: Page, table: string, count: string) => {
        const target = tab.getByRole('button', {
            name: `Open menu · ${table}`,
        });
        if (tab === page) await target.click({ delay: 600 });
        else await target.press('Shift+Enter');
        await expect(tab.getByRole('dialog')).toHaveCount(1);
        await tab.getByRole('spinbutton', { name: 'Guest count' }).fill(count);
    };
    await edit(personal, '2', '2');
    const corrected = Promise.withResolvers<void>();
    const deliverCorrection = Promise.withResolvers<void>();
    await personal.route('**/bills', async (route) => {
        if (route.request().method() !== 'POST') return route.continue();
        const response = await route.fetch();
        corrected.resolve();
        await deliverCorrection.promise;
        await route.fulfill({ response });
    });
    await personal.getByRole('button', { name: 'Save', exact: true }).click();
    await corrected.promise;
    await expect(personal.locator('[role=dialog] button:enabled')).toHaveCount(
        0,
    );
    await expect(personal.getByRole('spinbutton')).not.toBeEditable();
    await page.reload();
    await edit(page, '2', '4');
    await expect(page.getByText(/exceeds the table/)).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Save', exact: true }),
    ).toBeInViewport({ ratio: 1 });
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByText(/4 guests/)).toBeVisible();
    // Deliver the older correction only after the newer count has reached this tab.
    await personal.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    );
    await expect(personal.getByRole('dialog')).toContainText('4 guests');
    deliverCorrection.resolve();
    await expect(personal.getByRole('spinbutton')).toHaveCount(0);
    await expect(personal.getByText(/4 guests/)).toBeVisible();
    await personal.unrouteAll({ behavior: 'wait' });
    await personal.reload();
    await expect(personal.getByText(/4 guests/)).toBeVisible();
    await personal.getByRole('button', { name: 'List' }).click();
    await expect(personal.getByText(/4 guests/)).toBeVisible();
    await edit(personal, '2', '9');
    await personal
        .getByRole('dialog')
        .getByRole('button', { name: 'Cancel' })
        .click();
    await personal.reload();
    await personal.getByRole('button', { name: 'Open menu · 2' }).click();
    await reviewOrder(personal);
    await expect(personal.getByRole('complementary')).toContainText('4 guests');
    await returnToTables(personal);
    await edit(page, 'Window', '8');
    await expect(page.getByText(/exceeds the table/)).toHaveCount(0);
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByText(/8 guests/)).toBeVisible();
    await checkOrders(page, personal);
    await page.getByRole('button', { name: 'Switch employee' }).click();
    await unlock(page, 'Ana López', '385107');
    await expect(page.getByText(/8 guests/)).toBeVisible();
    await expect(
        page.getByRole('button', {
            name: /Open bill|Open menu|View bill details|Update guest count/,
        }),
    ).toHaveCount(0);
    // Commit the write but withhold its response. Recovery must only read.
    let submissions = 0;
    await personal.route('**/bills', async (route) => {
        if (route.request().method() !== 'POST') return route.continue();
        submissions++;
        await route.fetch();
    });
    await personal.getByRole('button', { name: 'Open bill · 10' }).click();
    await personal.getByLabel('Guest count').fill('6');
    await seat(personal).click();
    await expect(personal.getByText('0 free / 3 total')).toBeVisible({
        timeout: 13000,
    });
    await expect(personal.getByRole('dialog')).toHaveCount(0);
    await expect(personal.getByText(/6 guests/)).toBeVisible();
    expect(submissions).toBe(1);
    await personal.unrouteAll();
    await edit(personal, 'Window', '3');
    sql(`UPDATE bills SET visit_ended_at = CURRENT_TIMESTAMP WHERE dining_table_id IN (
        SELECT dining_tables.id FROM dining_tables JOIN branches ON branches.id = dining_tables.branch_id
        JOIN teams ON teams.id = branches.restaurant_id WHERE teams.slug = 'casa-cobre' AND dining_tables.name = 'Window'
    )`);
    await personal.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(
        personal.getByText('This table changed. Check the updated floor.'),
    ).toBeVisible();
    await expect(personal.getByRole('dialog')).toHaveCount(0);
    await expect(
        personal.getByRole('button', { name: 'Open bill · Window' }),
    ).toHaveAttribute('aria-expanded', 'false');
    await context.close();
});

test('the assigned owner reviews unsent dishes and resumes the same bill across Service and a terminal', async ({
    browser,
    baseURL,
}) => {
    test.setTimeout(145000);
    sql(`INSERT INTO dining_tables(branch_id, name, applied_at, is_active)
        SELECT branch_id, 'Booth', CURRENT_TIMESTAMP, 1 FROM dining_tables WHERE name='Window'
        AND branch_id IN (SELECT branches.id FROM branches JOIN teams ON teams.id=branches.restaurant_id WHERE teams.slug='casa-cobre')`);
    const page = await browser.newPage({
        baseURL,
        ignoreHTTPSErrors: true,
        hasTouch: true,
    });
    const personal = await browser.newPage({
        baseURL,
        ignoreHTTPSErrors: true,
        viewport: { width: 375, height: 812 },
        hasTouch: true,
    });
    await openService(page, personal);
    await unlock(page, 'Inés Luna', '731905');
    await signIn(personal, '/service-login', 'terminal@example.test');
    await personal.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    const click = (tab: Page, name: string) =>
        tab.getByRole('button', { name, exact: true }).click();
    await click(personal, 'Open bill · Booth');
    await personal.getByLabel('Guest count').fill('2');
    await click(personal, 'Open bill');
    await click(personal, 'Open menu · Booth');
    for (const product of ['Burger', 'Burger', 'Citrus salad', 'Espresso'])
        await click(personal, `Quick add ${product}`);
    await reviewOrder(personal);
    const send = personal.getByRole('button', {
        name: 'Send to preparation · 380.00',
    });
    await send.tap();
    await send.click({ delay: 350 });
    await send.hover();
    await personal.mouse.down();
    await personal.mouse.move(1, 1);
    await personal.waitForTimeout(900);
    await personal.mouse.up();
    await send.hover();
    await personal.mouse.down();
    await expect(send).toHaveAccessibleDescription('Release to confirm');
    await personal.mouse.move(1, 1);
    await send.hover();
    await personal.mouse.up();
    await expect(personal.getByRole('dialog')).toHaveCount(0);
    await expect(personal.getByText('Unsent · 4')).toBeVisible();
    await expect(send).toHaveAccessibleDescription('Hold to confirm');
    await send.focus();
    await personal.keyboard.down('Enter');
    await personal.keyboard.down('Enter');
    await personal.keyboard.up('Enter');
    await expect(send).toHaveAccessibleDescription('Press again to confirm');
    await expect(personal.getByRole('dialog')).toHaveCount(0);
    await personal.keyboard.press('Escape');
    await expect(send).toHaveAccessibleDescription('Hold to confirm');
    await send.press('Space');
    await expect(send).toHaveAccessibleDescription('Press again to confirm');
    await send.press('Enter');
    await expect(personal.getByText('MXN 380.00')).toBeVisible();
    const dessert = async () => {
        await click(personal, 'Back to menu');
        await click(personal, 'Quick add Chocolate cake');
        await reviewOrder(personal);
        await click(personal, 'Guest requested bill');
        await expect(personal.getByText('1 × Chocolate cake')).toBeVisible();
        await expect(
            personal.getByRole('button', { name: 'Discard unsent items' }),
        ).toBeEnabled();
    };
    await dessert();
    await personal.setViewportSize({ width: 568, height: 320 });
    const cake = personal.getByText('1 × Chocolate cake');
    await cake.scrollIntoViewIfNeeded();
    await expect(cake).toBeInViewport({ ratio: 1 });
    await expect(personal.getByText('MXN 380.00')).toBeInViewport({ ratio: 1 });
    await personal.setViewportSize({ width: 375, height: 812 });
    await click(personal, 'Back to order');
    await expect(
        personal.getByRole('button', { name: 'Edit Chocolate cake' }),
    ).toBeVisible();
    await page.reload();
    await click(page, 'Open menu · Booth');
    await reviewOrder(page);
    await expect(page.getByText('1 × Chocolate cake')).toBeVisible();
    await click(personal, 'Guest requested bill');
    await expect(
        personal.getByRole('button', { name: 'Discard unsent items' }),
    ).toBeEnabled();
    await click(page, 'Increase Chocolate cake');
    await expect(page.getByText('2 × Chocolate cake')).toBeVisible();
    const repeatTouch = async (
        tab: Page,
        name: string,
        replacement: string,
        duration = 0,
    ) => {
        const button = tab.getByRole('button', { name, exact: true });
        await expect(button).toBeEnabled();
        const box = (await button.boundingBox())!;
        const x = box.x + box.width / 2;
        const y = box.y + box.height / 2;
        const writes: string[] = [];
        const track = (request: Request) => {
            if (!request.url().endsWith('/orders')) return;
            const { action } = request.postDataJSON();
            if (action !== 'view') writes.push(action);
        };
        if (duration) {
            const session = await tab.context().newCDPSession(tab);
            tab.on('request', track);
            await session.send('Input.dispatchTouchEvent', {
                type: 'touchStart',
                touchPoints: [{ x, y }],
            });
            await tab.waitForTimeout(duration);
            await expect(button).toHaveAccessibleDescription(
                'Release to confirm',
            );
            expect(writes).toEqual([]);
            await session.send('Input.dispatchTouchEvent', {
                type: 'touchEnd',
                touchPoints: [],
            });
            await session.detach();
        } else await tab.touchscreen.tap(x, y);
        const next = tab.getByRole('button', {
            name: replacement,
            exact: true,
        });
        await expect(next).toBeVisible();
        await expect(next).toBeDisabled();
        // Land on the replacement action, even when the ticket remounts.
        await tab.waitForTimeout(160);
        await tab.touchscreen.tap(x, y);
        await expect(next).toBeEnabled();
        if (duration) {
            tab.off('request', track);
            expect(writes).toEqual([
                name === 'Discard unsent items' ? 'discard' : 'request-payment',
            ]);
        }
    };
    await repeatTouch(personal, 'Discard unsent items', 'Review changes', 1300);
    await expect(personal.getByText(/This bill changed/)).toBeVisible();
    await expect(personal.getByText('2 × Chocolate cake')).toBeVisible();
    await expect(
        personal.getByRole('button', { name: /Send to preparation/ }),
    ).toHaveCount(0);
    await personal.setViewportSize({ width: 568, height: 320 });
    await click(page, 'Increase Chocolate cake');
    await expect(page.getByText('3 × Chocolate cake')).toBeVisible();
    await click(personal, 'Review changes');
    await expect(personal.getByText('3 × Chocolate cake')).toBeVisible();
    await expect(
        personal.getByRole('button', { name: /Send to preparation/ }),
    ).toHaveCount(0);
    await repeatTouch(
        personal,
        'Review changes',
        'Send to preparation · 285.00',
    );
    await expect(personal.getByText('MXN 380.00')).toBeVisible();
    await personal.setViewportSize({ width: 375, height: 812 });
    await click(personal, 'Decrease Chocolate cake');
    await expect(personal.getByText('2 × Chocolate cake')).toBeVisible();
    await click(personal, 'Decrease Chocolate cake');
    await click(personal, 'Guest requested bill');
    await personal
        .getByRole('button', { name: 'Discard unsent items' })
        .click({ delay: 900 });
    await expect(personal.getByText('1 × Chocolate cake')).toBeVisible();
    await repeatTouch(
        personal,
        'Discard unsent items',
        'Confirm bill request',
        1300,
    );
    await expect(personal.getByText('MXN 380.00')).toBeVisible();
    await personal.setViewportSize({ width: 568, height: 320 });
    await repeatTouch(
        personal,
        'Confirm bill request',
        'Resume ordering',
        2000,
    );
    await personal.setViewportSize({ width: 375, height: 812 });
    await expect(
        personal.getByRole('heading', { name: 'Awaiting payment' }),
    ).toBeVisible();
    await hold(page, 'Send to preparation · 285.00');
    await expect(
        page.getByRole('heading', { name: 'Awaiting payment' }),
    ).toBeVisible();
    await page.reload();
    await expect(page.getByText('Awaiting payment')).toBeVisible();
    await click(page, 'List');
    await expect(page.getByText('Awaiting payment')).toBeVisible();
    await click(page, 'View bill details · Booth');
    await expect(page.getByText('MXN 380.00')).toBeVisible();
    await expect(
        page.getByText('Pending', { exact: true }).first(),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Update guest count' }),
    ).toHaveCount(0);
    const resume = async (tab: Page, width: number, height: number) => {
        await tab.setViewportSize({ width, height });
        await repeatTouch(tab, 'Resume ordering', 'Review order');
        await expect(tab.getByLabel('Search menu')).toBeVisible();
        await expect(tab.getByRole('dialog')).toHaveCount(0);
    };
    await resume(page, 568, 320);
    await page.setViewportSize({ width: 1280, height: 720 });
    await personal.reload();
    await click(personal, 'Open menu · Booth');
    await reviewOrder(personal);
    await dessert();
    await hold(personal, 'Send to preparation · 95.00');
    await expect(personal.getByText('MXN 475.00')).toBeVisible();
    await hold(personal, 'Confirm bill request');
    await expect(
        personal.getByRole('heading', { name: 'Awaiting payment' }),
    ).toBeVisible();
    await page.reload();
    await click(page, 'View bill details · Booth');
    await resume(page, 375, 812);
    await page.setViewportSize({ width: 1280, height: 720 });
    await click(page, 'Quick add Water');
    await reviewOrder(page);
    await hold(page, 'Send to preparation · 10.00');
    await expect(page.getByText('MXN 485.00')).toBeVisible();
    await click(page, 'Guest requested bill');
    await expect(
        page.getByRole('button', { name: 'Confirm bill request' }),
    ).toBeEnabled();
    const committed = Promise.withResolvers<void>();
    const deliver = Promise.withResolvers<void>();
    await page.route(
        '**/terminal/orders',
        async (route) => {
            const response = await route.fetch();
            committed.resolve();
            await deliver.promise;
            await route.fulfill({ response });
        },
        { times: 1 },
    );
    await hold(page, 'Confirm bill request');
    await committed.promise;
    await click(page, 'Switch employee');
    await unlock(page, 'Ana López', '385107');
    await expect(page.getByText('Awaiting payment')).toBeVisible();
    deliver.resolve();
    await page.unrouteAll({ behavior: 'wait' });
    await expect(page.getByRole('complementary')).toHaveCount(0);
    await expect(
        page.getByRole('button', { name: 'Resume ordering' }),
    ).toHaveCount(0);
    await personal.reload();
    await click(personal, 'View bill details · Booth');
    await expect(personal.getByText('MXN 485.00')).toBeVisible();
    await expect(personal.getByText('Ready', { exact: true })).toBeVisible();
    const floor = Promise.withResolvers<void>();
    await personal.route('**/bills', async (route) => {
        const response = await route.fetch();
        // A guest count change makes the late floor render observable.
        const json = await response.json();
        json.tables.find(
            (table: { name: string }) => table.name === 'Booth',
        ).visit.guests = 3;
        await floor.promise;
        await route.fulfill({ response, json });
    });
    await resume(personal, 375, 812);
    await personal.getByRole('button', { name: /Food Burger/ }).click();
    await click(personal, 'Add note');
    const note = personal.getByLabel('Note (optional)');
    await note.fill('No onion');
    floor.resolve();
    await expect(personal.getByText('3 guests', { exact: true })).toBeVisible();
    await personal.unrouteAll({ behavior: 'wait' });
    await expect(note).toHaveValue('No onion');
    await click(personal, 'Add to unsent · 120.00');
    await reviewOrder(personal);
    await expect(personal.getByText('No onion', { exact: true })).toBeVisible();

    await click(page, 'Switch employee');
    await unlock(page, 'Inés Luna', '731905');
    await click(page, 'Open menu · Booth');
    await reviewOrder(page);
    const reviewAfterChange = async () => {
        const release = Promise.withResolvers<void>();
        await personal.route(
            '**/orders',
            async (route) => {
                const response = await route.fetch();
                await release.promise;
                await route.fulfill({ response });
            },
            { times: 1 },
        );
        await click(personal, 'Guest requested bill');
        const ticket = personal.getByRole('complementary');
        try {
            await expect(
                ticket.getByText('Checking total and unsent items…'),
            ).toBeVisible();
            await expect(ticket.getByRole('button')).toHaveCount(0);
        } finally {
            release.resolve();
        }
        await expect(ticket.getByText(/This bill changed/)).toBeVisible();
        await expect(ticket.getByText('MXN 605.00')).toBeVisible();
        await expect(
            ticket.getByRole('button', {
                name: /Discard unsent items|Confirm bill request|Send to preparation/,
            }),
        ).toHaveCount(0);
        // Confirm and Discard used to swap under this exact touch point.
        await personal.touchscreen.tap(187, 730);
        await expect(
            ticket.getByRole('button', { name: 'Review changes' }),
        ).toBeEnabled();
        await click(personal, 'Review changes');
        await expect(
            ticket.getByRole('button', { name: 'Guest requested bill' }),
        ).toBeEnabled();
    };
    await hold(page, 'Send to preparation · 120.00');
    await expect(page.getByText('MXN 605.00')).toBeVisible();
    await reviewAfterChange();
    await click(page, 'Back to menu');
    await click(page, 'Quick add Chocolate cake');
    await reviewOrder(page);
    await expect(
        page.getByRole('button', { name: 'Edit Chocolate cake' }),
    ).toBeVisible();
    await reviewAfterChange();
    await expect(
        personal.getByRole('button', { name: 'Edit Chocolate cake' }),
    ).toBeVisible();
    await hold(page, 'Send to preparation · 95.00');
    await expect(page.getByText('MXN 700.00')).toBeVisible();
    await page.setViewportSize({ width: 568, height: 320 });
    await click(page, 'Guest requested bill');
    await repeatTouch(page, 'Confirm bill request', 'Resume ordering', 2000);
    await page.reload();
    await expect(page.getByText('Awaiting payment')).toBeVisible();
    await personal.reload();
    await click(personal, 'View bill details · Booth');
    await resume(personal, 568, 320);

    // A remote floor refresh can replace the button before the finger lifts.
    for (const local of [personal, page]) {
        const remote = local === personal ? page : personal;
        for (const tab of [local, remote]) {
            await tab.reload();
            await click(tab, 'Open menu · Booth');
            await reviewOrder(tab);
            await click(tab, 'Guest requested bill');
        }
        const confirm = local.getByRole('button', {
            name: 'Confirm bill request',
        });
        await expect(confirm).toBeEnabled();
        const box = (await confirm.boundingBox())!;
        const x = box.x + box.width / 2;
        const y = box.y + box.height / 2;
        const session = await local.context().newCDPSession(local);
        await session.send('Input.dispatchTouchEvent', {
            type: 'touchStart',
            touchPoints: [{ x, y }],
        });
        await expect(confirm).toHaveAccessibleDescription('Release to confirm');
        await hold(remote, 'Confirm bill request');
        const replacement = local.getByRole('button', {
            name: 'Resume ordering',
        });
        await expect(replacement).toBeEnabled({ timeout: 22000 });
        expect(
            await replacement.evaluate(
                (button, point) =>
                    button.contains(
                        document.elementFromPoint(point.x, point.y),
                    ),
                { x, y },
            ),
        ).toBe(true);
        await session.send('Input.dispatchTouchEvent', {
            type: 'touchEnd',
            touchPoints: [],
        });
        await session.detach();
        await expect(replacement).toBeEnabled();
        await local.reload();
        await click(local, 'View bill details · Booth');
        await expect(replacement).toBeEnabled();
        await replacement.press('Enter');
        await expect(local.getByLabel('Search menu')).toBeVisible();
    }
    await page.close();
    await personal.close();
});

function addServiceTable(name: string) {
    sql(`INSERT INTO dining_tables(branch_id, name, applied_at, is_active)
        SELECT branch_id, '${name}', CURRENT_TIMESTAMP, 1 FROM dining_tables WHERE name='Window'
        AND branch_id IN (SELECT branches.id FROM branches JOIN teams ON teams.id=branches.restaurant_id WHERE teams.slug='casa-cobre')`);
}

const button = (tab: Page, name: string) =>
    tab.getByRole('button', { name, exact: true });

async function openBill(tab: Page, table: string, guests: string) {
    await button(tab, `Open bill · ${table}`).click();
    await tab.getByLabel('Guest count').fill(guests);
    await button(tab, 'Open bill').click();
    await expect(button(tab, `Open menu · ${table}`)).toBeEnabled();
}

async function startOwnerVisit(page: Page, table: string) {
    addServiceTable(table);
    await signIn(page, '/service-login', 'terminal@example.test');
    await page.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    await openBill(page, table, '2');
}

async function reviewCancellation(tab: Page, table: string) {
    await button(tab, `Open menu · ${table}`).click();
    await reviewOrder(tab);
    await button(tab, 'Cancel bill').click();
    await tab.getByLabel('Duplicate seating').check();
    return button(tab, 'Confirm cancellation');
}

async function cancelBill(tab: Page, table: string) {
    const confirm = await reviewCancellation(tab, table);
    await confirm.click({ delay: 1350 });
    await expect(tab.getByText(`cancelled · Table ${table}`)).toBeVisible();
}

test('owners must give a reason and review the latest unsent items in both Service modes', async ({
    page,
    browser,
    baseURL,
}) => {
    test.setTimeout(60000);
    addServiceTable('Fountain');
    const personal = await browser.newPage({
        baseURL,
        ignoreHTTPSErrors: true,
    });
    const waiter = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    await openService(page, personal);
    await unlock(page, 'Inés Luna', '731905');
    await signIn(personal, '/service-login', 'terminal@example.test');
    await signIn(waiter, '/service-login', 'mario-cruz@example.test');
    for (const tab of [personal, waiter])
        await tab.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    for (const owner of [page, personal]) {
        await owner.reload();
        await openBill(owner, 'Fountain', '3');
        await button(owner, 'Open menu · Fountain').click();
        await reviewOrder(owner);
        await button(owner, 'Cancel bill').click();
        const confirm = button(owner, 'Confirm cancellation');
        await expect(confirm).toBeDisabled();
        await owner.getByLabel('Opened by mistake').check();
        await button(owner, 'Back to order').click();
        await button(owner, 'Cancel bill').click();
        await expect(owner.getByLabel('Opened by mistake')).not.toBeChecked();
        await owner.getByLabel('Other', { exact: true }).check();
        const note = owner.getByLabel('Note (required)');
        await note.fill('   ');
        await expect(confirm).toBeDisabled();
        await note.fill('Moved to the patio');
        const sent = owner.waitForRequest(
            (r) =>
                r.url().endsWith('/orders') &&
                r.postDataJSON().action === 'cancel',
        );
        await confirm.click({ delay: 1350 });
        const original = await sent;
        await expect(
            owner.getByText(/cancelled · Table Fountain/),
        ).toBeVisible();
        await expect(button(owner, 'Open bill · Fountain')).toBeEnabled();

        await waiter.reload();
        await openBill(waiter, 'Fountain', '3');
        await button(waiter, 'Open menu · Fountain').click();
        await button(waiter, 'Quick add Burger').click();
        await reviewOrder(waiter);
        await expect(waiter.getByText('1 × Burger')).toBeVisible();
        await expect(button(waiter, 'Cancel bill')).toHaveCount(0);

        const replay = await owner.request.post(original.url(), {
            headers: original.headers(),
            data: original.postData()!,
        });
        expect(replay.status()).toBe(403);
        await owner.reload();
        await button(owner, 'View bill details · Fountain').click();
        await button(owner, 'Cancel bill').click();
        await expect(owner.getByText(/Bill #\d+ · Mario Cruz/)).toBeVisible();
        await expect(owner.getByText('1 × Burger')).toBeVisible();
        const discard = button(owner, 'Discard items and cancel bill');
        await owner.getByLabel('Duplicate seating').check();
        await button(waiter, 'Increase Burger').click();
        await expect(waiter.getByText('2 × Burger')).toBeVisible();
        await discard.click({ delay: 1350 });
        await expect(owner.getByText(/This bill changed/)).toBeVisible();
        await expect(owner.getByText('2 × Burger')).toBeVisible();
        await button(owner, 'Review changes').click();
        await button(owner, 'Cancel bill').click();
        await expect(discard).toBeDisabled();
        await owner.getByLabel('Duplicate seating').check();
        if (owner === personal)
            sql("UPDATE dining_tables SET is_active=0 WHERE name='Fountain'");
        await discard.click({ delay: 1350 });
        await expect(
            owner.getByText(/cancelled · Table Fountain/),
        ).toBeVisible();
        await expect(
            owner.getByRole('heading', { name: 'Tables' }),
        ).toBeVisible();
        await expect(button(owner, 'Open bill · Fountain')).toHaveCount(
            owner === personal ? 0 : 1,
        );
        await expect(button(owner, 'View bill details · Fountain')).toHaveCount(
            0,
        );
    }
    await waiter.close();
    await personal.close();
});

test('a stale guest correction cannot follow a cancelled bill into the next visit', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Gazebo');
    const peer = await context.newPage();
    await peer.goto(page.url());
    await page.route('**/bills', (route) =>
        route.request().method() === 'GET' ? route.abort() : route.continue(),
    );
    const menu = button(page, 'Open menu · Gazebo');
    await menu.press('Shift+Enter');
    await page.getByLabel('Guest count', { exact: true }).fill('5');
    await cancelBill(peer, 'Gazebo');
    // Even the previous guest count matches: only the visit ID distinguishes the parties.
    await openBill(peer, 'Gazebo', '2');
    await button(page, 'Save').click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.getByText(/This table changed/)).toBeVisible();
    await expect(
        page.getByRole('listitem').filter({ has: menu }),
    ).toContainText('2 guests');
});

test('a guest count change invalidates the cancellation confirmation', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Sunroom');
    const peer = await context.newPage();
    await peer.goto(page.url());
    const confirm = await reviewCancellation(page, 'Sunroom');
    await page.route('**/bills', (route) => route.fulfill({ status: 503 }));
    await button(peer, 'Open menu · Sunroom').press('Shift+Enter');
    await peer.getByLabel('Guest count', { exact: true }).fill('7');
    await button(peer, 'Save').click();
    await expect(peer.getByRole('dialog')).toHaveCount(0);
    await confirm.click({ delay: 1350 });
    await expect(page.getByText(/This bill changed/)).toBeVisible();
    await button(page, 'Review changes').click();
    await button(page, 'Cancel bill').click();
    await expect(page.getByRole('complementary')).toContainText('7 guests');
    await expect(page.getByLabel('Duplicate seating')).not.toBeChecked();
    await expect(confirm).toBeDisabled();
});

test('even a free preparation round prevents cancellation of a previously empty bill', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Hyacinth');
    const peer = await context.newPage();
    await peer.goto(page.url());
    const confirm = await reviewCancellation(page, 'Hyacinth');
    sql(`INSERT INTO products(restaurant_id, name, category_id, currency, price, published)
        SELECT restaurant_id, 'Bread', category_id, currency, 0,
            json_set(published, '$.name', 'Bread', '$.price', '0.00')
        FROM products WHERE name='Burger' AND restaurant_id=(SELECT id FROM teams WHERE slug='casa-cobre')`);
    try {
        await button(peer, 'Open menu · Hyacinth').click();
        await button(peer, 'Quick add Bread').click();
        await reviewOrder(peer);
        await hold(peer, 'Send to preparation · 0.00');
        await expect(peer.getByText('Unsent · 0')).toBeVisible();
        await expect(button(peer, 'Cancel bill')).toHaveCount(0);
    } finally {
        sql(
            `UPDATE products SET published=NULL WHERE name='Bread' AND restaurant_id=(SELECT id FROM teams WHERE slug='casa-cobre')`,
        );
    }
    await confirm.click({ delay: 1350 });
    await expect(page.getByText('1 × Bread')).toBeVisible();
    await expect(button(page, 'Cancel bill')).toHaveCount(0);
});

test('Check bill reads an uncertain cancellation without repeating it', async ({
    page,
}) => {
    await startOwnerVisit(page, 'Mulberry');
    const confirm = await reviewCancellation(page, 'Mulberry');
    const actions: string[] = [];
    await page.route('**/orders', (route) => {
        const action = route.request().postDataJSON().action;
        actions.push(action);
        if (action === 'cancel') return route.fulfill({ status: 503 });
        return route.continue();
    });
    await confirm.click({ delay: 1350 });
    await button(page, 'Check bill').click();
    await expect(button(page, 'Cancel bill')).toBeEnabled();
    expect(actions).toEqual(['cancel', 'view']);
    await button(page, 'Cancel bill').click();
    await expect(page.getByLabel('Duplicate seating')).not.toBeChecked();
    await expect(confirm).toBeDisabled();
});

test('a narrow menu identifies the table and returns to its place in either layout', async ({
    page,
}) => {
    sql(`WITH RECURSIVE nums(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM nums WHERE i<40)
        INSERT INTO dining_tables(branch_id, name, applied_at, is_active)
        SELECT branch_id, 'Outdoor terrace ' || i, CURRENT_TIMESTAMP, 1 FROM dining_tables, nums
        WHERE name='Window' AND branch_id IN (SELECT branches.id FROM branches JOIN teams
            ON teams.id=branches.restaurant_id WHERE teams.slug='casa-cobre')`);
    await page.setViewportSize({ width: 320, height: 568 });
    await signIn(page, '/service-login', 'terminal@example.test');
    await page.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    const table = 'Outdoor terrace 40';
    await page.getByRole('button', { name: `Open bill · ${table}` }).click();
    await page.getByLabel('Guest count').fill('4');
    await page.getByRole('button', { name: 'Open bill', exact: true }).click();
    const target = page.getByRole('button', { name: `Open menu · ${table}` });
    const title = page.getByRole('heading', { name: `Table ${table}` });
    for (const layout of ['Floor', 'List']) {
        await page.getByRole('button', { name: layout, exact: true }).click();
        await target.evaluate((el) => el.scrollIntoView({ block: 'center' }));
        const position = await page.evaluate(() => window.scrollY);
        expect(position).toBeGreaterThan(568);
        await target.click();
        await page.getByLabel('Search menu').waitFor();
        await expect(title).toBeInViewport({ ratio: 1 });
        expect(
            await title.evaluate(
                (el) =>
                    el.scrollWidth === el.clientWidth &&
                    el.scrollHeight === el.clientHeight,
            ),
        ).toBe(true);
        await reviewOrder(page);
        await page.getByLabel('Table details').click();
        await expect(page.locator('details')).toContainText(`Table ${table}`);
        await returnToTables(page);
        await expect(target).toBeFocused();
        expect(await page.evaluate(() => window.scrollY)).toBe(position);
    }
    await target.click();
    await reviewOrder(page);
    await page.getByLabel('Table details').click();
    await page.getByRole('button', { name: 'Update guest count' }).click();
    await page.getByLabel('Guest count', { exact: true }).fill('6');
    sql(`UPDATE bills SET visit_ended_at = CURRENT_TIMESTAMP WHERE dining_table_id IN (
        SELECT id FROM dining_tables WHERE name = 'Outdoor terrace 40')`);
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    const notice = page.getByText(
        'This table changed. Check the updated floor.',
    );
    await expect(notice).toBeInViewport({ ratio: 1 });
    const available = page.getByRole('button', {
        name: `Open bill · ${table}`,
    });
    await expect(available).toBeInViewport({ ratio: 1 });
    await expect(available).toBeFocused();
    await page.getByRole('button', { name: 'Dismiss notice' }).click();
    await expect(notice).toBeHidden();
    await expect(available).toBeInViewport();
});

test('leaving a failed conflict resolution does not replay the uncertain change', async ({
    page,
    context,
}) => {
    sql(`INSERT INTO dining_tables(branch_id, name, applied_at, is_active)
        SELECT branch_id, 'Garden', CURRENT_TIMESTAMP, 1 FROM dining_tables WHERE name='Window'
        AND branch_id IN (SELECT branches.id FROM branches JOIN teams ON teams.id=branches.restaurant_id WHERE teams.slug='casa-cobre')`);
    await signIn(page, '/service-login', 'terminal@example.test');
    await page.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    const click = (tab: Page, name: string) =>
        tab.getByRole('button', { name, exact: true }).click();
    await click(page, 'Open bill · Garden');
    await page.getByLabel('Guest count').fill('4');
    await click(page, 'Open bill');
    await click(page, 'Open menu · Garden');
    await click(page, 'Quick add Burger');
    await reviewOrder(page);
    await expect(page.getByRole('complementary')).toContainText('1 × Burger');
    const peer = await context.newPage();
    await peer.goto(page.url());
    await click(peer, 'Open menu · Garden');
    await reviewOrder(peer);
    await click(peer, 'Increase Burger');
    await expect(peer.getByRole('complementary')).toContainText('2 × Burger');
    await click(page, 'Remove Burger');
    await expect(
        page.getByRole('button', { name: 'Keep saved' }),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Back to menu' }),
    ).toBeDisabled();
    let writes = 0;
    await page.route('**/orders', async (route) => {
        if (route.request().postDataJSON().action === 'view')
            return route.continue();
        writes++;
        if (writes === 1) await route.fetch();
        await route.abort();
    });
    await click(page, 'Use proposed change');
    await expect(page.getByRole('button', { name: 'Retry' })).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Tables', exact: true }),
    ).toBeEnabled();
    const attempts = writes;
    await click(page, 'Tables');
    await click(page, 'Open menu · Garden');
    await reviewOrder(page);
    await expect(page.getByRole('complementary')).toContainText('Unsent · 0');
    expect(writes).toBe(attempts);
});

async function grantServiceRole(
    admin: Page,
    employee: string,
    grants: { permissions: string[] } | { stations: string[] },
) {
    const click = (name: string) =>
        admin.getByRole('button', { name, exact: true }).click();
    await admin.goto('/casa-cobre/roles');
    await click('New role');
    await admin.getByLabel('Custom Service role').check();
    if ('stations' in grants) {
        for (const station of grants.stations)
            await admin.getByLabel(station, { exact: true }).check();
    } else {
        for (const name of grants.permissions) {
            await admin.getByRole('checkbox', { name, exact: true }).check();
            await admin
                .getByRole('group', { name, exact: true })
                .getByLabel(/All branches/)
                .check();
        }
    }
    const name = `${employee} ${'stations' in grants ? 'tickets' : 'tables'}`;
    await admin.getByLabel('Role name').fill(name);
    await click('Review role');
    await expect(admin.getByText(/Service: No/)).toBeVisible();
    await click('Create role');
    await expect(admin.getByRole('status')).toContainText('Role created');
    await admin.getByRole('link', { name: 'Employees', exact: true }).click();
    await admin
        .getByRole('button', { name: `${employee}, employee #` })
        .click();
    await admin
        .getByRole('link', { name: `Manage roles for ${employee}` })
        .click();
    const role = admin.getByRole('article').filter({ hasText: name });
    await role.getByText('Review assignment').click();
    if ('stations' in grants)
        await expect(
            admin.getByText('Gains access', { exact: true }),
        ).toHaveCount(grants.stations.length);
    await click('Assign role');
    await expect(role.getByText('Review removal')).toBeVisible();
}

test('table history follows the active visit and reader across reuse, revocation and a late terminal response', async ({
    page,
    browser,
    baseURL,
}) => {
    test.setTimeout(90000);
    const owner = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    const click = (tab: Page, name: string) =>
        tab.getByRole('button', { name, exact: true }).click();
    const timeline = (tab: Page) =>
        tab.getByRole('dialog', { name: 'Table history' });
    const seat = async (tab: Page, table: string, guests: string) => {
        await click(tab, `Open bill · ${table}`);
        await tab.getByLabel('Guest count').fill(guests);
        await click(tab, 'Open bill');
        await expect(tab.getByRole('dialog')).toHaveCount(0);
    };
    const releaseTable = (table: string) =>
        sql(`UPDATE bills SET visit_ended_at=CURRENT_TIMESTAMP
        WHERE visit_ended_at IS NULL AND dining_table_id IN (SELECT dining_tables.id FROM dining_tables
        JOIN branches ON branches.id=dining_tables.branch_id JOIN teams ON teams.id=branches.restaurant_id
        WHERE teams.slug='casa-cobre' AND dining_tables.name='${table}')`);
    releaseTable('2');
    releaseTable('10');
    await openService(page, owner);
    try {
        await grantServiceRole(owner, 'Ana López', {
            permissions: ['Open bill', 'View own table history'],
        });
        await grantServiceRole(owner, 'Alma Vidal', {
            permissions: ['View floor', 'View any table history'],
        });
        await grantServiceRole(owner, 'Carlos Díaz', {
            permissions: ['View floor', 'View bill details'],
        });
        await unlock(page, 'Ana López', '385107');
        await seat(page, '2', '1');
        await signIn(owner, '/service-login', 'terminal@example.test');
        await owner.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
        await seat(owner, '10', '2');
        for (const count of ['9', '4', '3']) {
            await owner
                .getByRole('button', { name: 'Open menu · 10', exact: true })
                .press('Shift+Enter');
            await owner.getByRole('spinbutton').fill(count);
            if (count === '9') {
                await click(owner, 'View table history');
                await expect(
                    timeline(owner).getByRole('heading', { level: 3 }),
                ).toHaveText(['Visit opened · 2 guests']);
                await timeline(owner)
                    .getByRole('button', { name: 'Close' })
                    .click();
                await expect(owner.getByRole('spinbutton')).toHaveValue('9');
            }
            await click(owner, count === '9' ? 'Cancel' : 'Save');
            await expect(owner.getByRole('dialog')).toHaveCount(0);
        }
        await owner.reload();
        await click(owner, 'Open menu · 10');
        await reviewOrder(owner);
        await owner.getByLabel('Table details').click();
        await click(owner, 'View table history');
        const counts = [
            'Visit opened · 2 guests',
            'Guest count · 2 → 4',
            'Guest count · 4 → 3',
        ];
        await expect(
            timeline(owner).getByRole('heading', { level: 3 }),
        ).toHaveText(counts);
        await expect(timeline(owner)).toContainText(
            'Initial waiter: Inés Luna',
        );
        await expect(
            timeline(owner).getByText('Changed by Inés Luna'),
        ).toHaveCount(2);
        await expect(timeline(owner).locator('time')).toHaveCount(3);
        await expect(timeline(owner).getByRole('button')).toHaveCount(1);
        await click(owner, 'Close');
        await returnToTables(owner);
        await click(owner, 'View bill details · 2');
        await click(owner, 'View table history');
        await expect(timeline(owner)).toContainText('Opened by Ana López');
        await click(owner, 'Close');

        await page.reload();
        await expect(
            page.getByRole('button', { name: 'View table history · 10' }),
        ).toHaveCount(0);
        await click(page, 'View table history · 2');
        await expect(timeline(page)).toContainText('Opened by Ana López');
        sql(
            `DELETE FROM role_assignments WHERE role_snapshot_id IN (SELECT id FROM role_snapshots WHERE name='Ana López tables')`,
        );
        await expect(page.getByText('Opened by Ana López')).toHaveCount(0, {
            timeout: 10000,
        });
        await page.reload();
        await expect(
            page.getByRole('heading', { name: 'Tables' }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: /View table history/ }),
        ).toHaveCount(0);

        await click(page, 'Switch employee');
        await unlock(page);
        await page.setViewportSize({ width: 320, height: 640 });
        await click(page, 'View table history · 10');
        await expect(
            timeline(page).getByRole('heading', { level: 3 }),
        ).toHaveText(counts);
        await expect(
            timeline(page).getByRole('button', { name: 'Close' }),
        ).toBeInViewport();
        await owner.reload();
        await cancelBill(owner, '10');
        await seat(owner, '10', '6');
        await expect(page.getByText('Guest count · 4 → 3')).toHaveCount(0, {
            timeout: 10000,
        });
        await page.reload();
        await click(page, 'View table history · 10');
        await expect(
            timeline(page).getByRole('heading', { level: 3 }),
        ).toHaveText(['Visit opened · 6 guests']);
        await click(page, 'Close');

        const peer = await page.context().newPage();
        await peer.goto(page.url());
        const held = Promise.withResolvers<void>();
        const release = Promise.withResolvers<void>();
        const delivered = Promise.withResolvers<void>();
        await page.route(
            '**/terminal/bills/*/history?*',
            async (route) => {
                const response = await route.fetch();
                expect((await response.json()).opening.employee).toBe(
                    'Ana López',
                );
                held.resolve();
                await release.promise;
                await route.fulfill({ response });
                delivered.resolve();
            },
            { times: 1 },
        );
        await click(page, 'View table history · 2');
        await held.promise;
        await click(peer, 'Switch employee');
        await unlock(peer, 'Carlos Díaz', '689204');
        await expect(
            page.getByRole('heading', { name: 'Carlos Díaz' }),
        ).toBeVisible();
        release.resolve();
        await delivered.promise;
        await expect(timeline(page)).toHaveCount(0);
        await expect(page.getByText('Opened by Ana López')).toHaveCount(0);
        await click(page, 'View bill details · 10');
        await expect(page.getByText(/Bill #/)).toBeVisible();
        await expect(button(page, 'Cancel bill')).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: /View table history/ }),
        ).toHaveCount(0);
    } finally {
        sql(
            `DELETE FROM role_assignments WHERE role_snapshot_id IN (SELECT id FROM role_snapshots WHERE name IN ('Ana López tables','Alma Vidal tables','Carlos Díaz tables'))`,
        );
        await owner.close();
    }
});

test('station readers follow real submissions and discard late tickets after a switch', async ({
    page,
    browser,
    baseURL,
}) => {
    test.setTimeout(90000);
    const device = () => browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    const admin = await device();
    await openService(page, admin);
    sql(`DELETE FROM role_assignments WHERE role_snapshot_id IN (SELECT id FROM role_snapshots WHERE name='Floor reader' AND restaurant_id=(SELECT id FROM teams WHERE slug='casa-cobre'));
        UPDATE bills SET visit_ended_at=CURRENT_TIMESTAMP WHERE dining_table_id IN (SELECT dining_tables.id FROM dining_tables JOIN branches ON branches.id=dining_tables.branch_id JOIN teams ON teams.id=branches.restaurant_id WHERE teams.slug='casa-cobre');`);
    const click = (tab: Page, name: string) =>
        tab.getByRole('button', { name, exact: true }).click();
    await grantServiceRole(admin, 'Ana López', { stations: ['Bar'] });
    await grantServiceRole(admin, 'Alma Vidal', {
        stations: ['General preparation'],
    });
    await grantServiceRole(admin, 'Carlos Díaz', {
        stations: ['Kitchen', 'Bar'],
    });
    const personal = async (email: string) => {
        const tab = await device();
        await signIn(tab, '/service-login', email + '@example.test');
        await tab.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
        return tab;
    };
    const waiter = await personal('terminal');
    const general = await personal('alma-vidal');
    const bar = await personal('ana-lopez');
    await unlock(page, 'Carlos Díaz', '689204');
    await expect(page.getByText('Choose stations')).toBeVisible();
    await click(page, 'Kitchen');
    await click(page, 'Bar');
    await click(page, 'View tickets');
    for (const tab of [page, general, bar]) {
        await expect(tab.getByText('No tickets waiting')).toBeVisible();
        await expect(tab.getByRole('button', { name: 'Mesas' })).toHaveCount(0);
    }
    await click(waiter, 'Open bill · Window');
    await waiter.getByLabel('Guest count').fill('4');
    await click(waiter, 'Open bill');
    await click(waiter, 'Open menu · Window');
    const add = (dish: string) => click(waiter, `Quick add ${dish}`);
    for (const dish of [
        'Burger',
        'Burger',
        'Lemonade',
        'Citrus salad',
        'Water',
    ])
        await add(dish);
    await reviewOrder(waiter);
    await expect(page.getByText('No tickets waiting')).toBeVisible();
    const send = () =>
        waiter
            .getByRole('button', { name: /Send to preparation/ })
            .click({ delay: 950 });
    await send();
    const cards = page.getByRole('article');
    await expect(cards).toHaveCount(2);
    await expect(cards.first().getByText('1 × Burger')).toHaveCount(2);
    await expect(cards.last()).toContainText('1 × Lemonade');
    await expect(bar.getByRole('article')).toContainText('1 × Lemonade');
    await expect(general.getByRole('article')).toContainText(
        '1 × Citrus salad',
    );
    await expect(bar.locator('body')).not.toContainText(
        /Burger|Citrus|Water|MXN|Kitchen/,
    );
    await expect(general.locator('body')).not.toContainText(
        /Burger|Lemonade|Water|MXN/,
    );
    await expect(page.locator('body')).not.toContainText(/Citrus|Water|MXN/);
    const order = (await cards.first().innerText()).match(/#\d+/)![0];
    for (const card of [
        cards.last(),
        general.getByRole('article'),
        bar.getByRole('article'),
    ]) {
        await expect(card).toContainText(order);
        await expect(card).toContainText('Table Window · Round 1');
    }
    await expect(cards.first()).toHaveClass(/border-orange-500/);
    await expect(cards.first()).not.toHaveClass(/border-orange-500/, {
        timeout: 13000,
    });
    await expect(cards.getByText('New')).toHaveCount(2);
    await page.reload();
    await expect(cards).toHaveCount(2);
    await expect(cards.first()).not.toHaveClass(/border-orange-500/);
    await page.evaluate(() => {
        const key = Object.keys(localStorage).find((key) =>
            key.startsWith('mechero-stations:'),
        )!;
        const kitchen = localStorage.getItem(key)!.split(',')[0];
        localStorage.setItem(
            `mechero-stations:${kitchen.split(':')[0]}:device`,
            kitchen,
        );
    });
    await page.reload();
    await expect(cards).toHaveCount(1);
    await expect(cards).toContainText('Burger');
    await click(page, 'Stations');
    await click(page, 'Bar');
    await click(page, 'View tickets');
    await expect(cards).toHaveCount(2);
    await click(waiter, 'Back to menu');
    sql(
        `UPDATE work_areas SET effective=json_set(effective,'$.active',json('false')) WHERE json_extract(effective,'$.name')='Bar' AND branch_id IN (SELECT id FROM branches WHERE restaurant_id=(SELECT id FROM teams WHERE slug='casa-cobre'))`,
    );
    await add('Lemonade');
    for (let i = 0; i < 12; i++) await add('Burger');
    await reviewOrder(waiter);
    await send();
    await expect(general.getByRole('article').last()).toContainText('Lemonade');
    await expect(bar.getByRole('article')).toHaveCount(1);
    await expect(bar.getByRole('article')).toContainText('Round 1');
    await page.setViewportSize({ width: 360, height: 530 });
    await expect(
        cards.filter({ hasText: 'Round 2' }).locator('li'),
    ).toHaveCount(12);
    const stack = cards.filter({ hasText: 'Round 2' });
    await expect(
        stack.getByRole('button', { name: /^Sheet 1 of/ }),
    ).toHaveAttribute('aria-pressed', 'true');
    await expect(
        page.getByRole('button', { name: '1 new below' }),
    ).toBeVisible();
    await click(page, '1 new below');
    await expect(page.getByRole('button', { name: /new above/ })).toBeVisible();
    await expect(cards.filter({ hasText: 'Round 2' }).first()).toBeInViewport({
        ratio: 1,
    });
    await stack.getByRole('button', { name: /^Sheet 2 of/ }).click();
    const tabs = stack.getByRole('button', { name: /^Sheet / });
    await expect(tabs).toHaveCount(3);
    for (let i = 3; i <= 12; i++) {
        const next = stack.getByRole('button', { name: `Sheet ${i} of 12` });
        expect(
            await next.evaluate((button) => {
                const strip = button.parentElement!;
                return strip.scrollWidth <= strip.clientWidth;
            }),
        ).toBe(true);
        await next.click();
        await expect(next).toHaveAttribute('aria-pressed', 'true');
    }
    await expect(stack.getByText('New')).toBeVisible();
    await expect(stack.getByRole('listitem').first()).toContainText('Burger');
    await expect(page.locator('body')).toHaveJSProperty('scrollWidth', 360);
    sql(
        `UPDATE order_lines SET status='Ready' WHERE name='Lemonade' AND id IN (SELECT line_id FROM preparation_requests WHERE destination='Bar')`,
    );
    await expect(cards.filter({ hasText: 'Lemonade' })).toContainText('Ready');
    await expect(cards.filter({ hasText: 'Lemonade' })).not.toContainText(
        'New',
    );
    await expect(cards.first()).toContainText('New');
    const readStations = () =>
        Promise.all(
            [page, bar, general].map(async (tab) => {
                const response = await tab.waitForResponse('**/tickets?*');
                expect(response.ok()).toBe(true);
                const tickets: Ticket[] = await response.json();
                return tickets.map(({ elapsedMs, ...ticket }) => {
                    expect(elapsedMs).toBeGreaterThan(0);
                    return ticket;
                });
            }),
        );
    const submitted = await readStations();
    expect(submitted.map((tickets) => tickets.length)).toEqual([3, 1, 2]);
    await click(waiter, 'Guest requested bill');
    await hold(waiter, 'Confirm bill request');
    await expect(
        waiter.getByRole('heading', { name: 'Awaiting payment' }),
    ).toBeVisible();
    expect(await readStations()).toEqual(submitted);
    await click(waiter, 'Resume ordering');
    await expect(waiter.getByLabel('Search menu')).toBeVisible();
    expect(await readStations()).toEqual(submitted);
    await expect(
        stack.getByRole('button', { name: 'Sheet 12 of 12' }),
    ).toHaveAttribute('aria-pressed', 'true');
    const held = Promise.withResolvers<void>(),
        release = Promise.withResolvers<void>(),
        delivered = Promise.withResolvers<void>();
    await page.route(
        '**/tickets?*',
        async (route) => {
            const response = await route.fetch();
            held.resolve();
            await release.promise;
            await route.fulfill({ response });
            delivered.resolve();
        },
        { times: 1 },
    );
    await held.promise;
    await click(page, 'Switch employee');
    await unlock(page, 'Ana López', '385107');
    await expect(cards).toHaveCount(1);
    release.resolve();
    await delivered.promise;
    await expect(cards).toContainText('Lemonade');
    await expect(page.getByText(/Burger/)).toHaveCount(0);
    sql(
        `DELETE FROM role_assignments WHERE role_snapshot_id IN (SELECT id FROM role_snapshots WHERE name='Ana López tickets')`,
    );
    for (const tab of [page, bar])
        await expect(tab.getByText('Sin funciones asignadas')).toBeVisible({
            timeout: 10000,
        });
    sql(
        `UPDATE branches SET is_active=0 WHERE restaurant_id=(SELECT id FROM teams WHERE slug='casa-cobre')`,
    );
    await expect(general.getByRole('article')).toHaveCount(0);
    await expect(
        general.getByRole('region', { name: 'Preparation' }),
    ).toHaveCount(0);
    sql(
        `UPDATE branches SET is_active=1 WHERE restaurant_id=(SELECT id FROM teams WHERE slug='casa-cobre')`,
    );
    await Promise.all([admin, bar, general, waiter].map((tab) => tab.close()));
});

test('an owner delegates guest edits with one on-device approval in personal Service and on a shared terminal', async ({
    page,
    browser,
    baseURL,
}) => {
    test.setTimeout(90000);
    const admin = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    const personal = await browser.newPage({
        baseURL,
        ignoreHTTPSErrors: true,
    });
    const button = (tab: Page, name: string) =>
        tab.getByRole('button', { name, exact: true });
    await openService(page, admin);
    for (const name of ['Courtyard', 'Corner', 'Garden bench', 'Side table']) {
        sql(`INSERT INTO dining_tables(branch_id, name, applied_at, is_active, capacity)
            SELECT id, '${name}', CURRENT_TIMESTAMP, 1, 3 FROM branches
            WHERE restaurant_id=(SELECT id FROM teams WHERE slug='casa-cobre')`);
    }
    for (const employee of ['Alma Vidal', 'Carlos Díaz']) {
        const waiter = employee === 'Alma Vidal';
        const name = waiter ? 'Reviewed guest edits' : 'Guest approver';
        await admin.goto('/casa-cobre/roles');
        await button(admin, 'New role').click();
        await admin.getByLabel('Custom Service role').check();
        if (waiter) {
            for (const grant of ['View floor', 'Open bill']) {
                await admin.getByLabel(grant, { exact: true }).check();
                await admin
                    .getByRole('group', { name: grant, exact: true })
                    .getByLabel(/All branches/)
                    .check();
            }
            await admin.getByLabel('Requires approval').check();
            const edit = admin.getByRole('group', {
                name: 'Update guest count',
            });
            await edit.getByLabel('Selected branches').check();
            await edit.getByLabel('Centro').check();
        } else {
            await admin.getByLabel('Approve others: guest count').check();
            await admin.getByLabel(/All branches/).check();
        }
        await admin.getByLabel('Role name').fill(name);
        await button(admin, 'Review role').click();
        const preview = admin
            .locator('section')
            .filter({ has: button(admin, 'Create role') });
        await expect(
            preview.getByText(
                waiter ? 'Update guest count · Requires approval' : 'Denied',
                { exact: true },
            ),
        ).toBeVisible();
        await button(admin, 'Create role').click();
        await expect(admin.getByRole('status')).toContainText('Role created');
        await admin
            .getByRole('link', { name: 'Employees', exact: true })
            .click();
        await admin
            .getByRole('button', { name: `${employee}, employee #` })
            .click();
        await admin
            .getByRole('link', { name: `Manage roles for ${employee}` })
            .click();
        const role = admin.getByRole('article').filter({ hasText: name });
        await role.getByText('Review assignment').click();
        await expect(
            button(
                admin,
                waiter
                    ? 'Centro, Update guest count: Denied → Requires approval'
                    : 'Centro, Approve others: guest count: Gains access',
            ),
        ).toBeVisible();
        await button(admin, 'Assign role').click();
        await expect(role.getByText('Review removal')).toBeVisible();
    }

    const owner = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    await signIn(owner, '/service-login', 'terminal@example.test');
    await owner.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    await personal.clock.install();
    await signIn(personal, '/service-login', 'alma-vidal@example.test');
    await personal.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    await personal.setViewportSize({ width: 320, height: 740 });
    async function seat(tab: Page, name: string) {
        await button(tab, `Open bill · ${name}`).click();
        await tab.getByLabel('Guest count', { exact: true }).fill('2');
        await button(tab, 'Open bill').click();
        await expect(button(tab, `Update guest count · ${name}`)).toBeVisible();
    }
    for (const tab of [personal, page]) {
        if (tab === page) await unlock(page);
        const name = tab === personal ? 'Courtyard' : 'Corner';
        await seat(tab, name);
        const edit = button(tab, `Update guest count · ${name}`);
        await edit.click();
        const count = tab.getByRole('spinbutton', { name: 'Guest count' });
        await count.fill('4');
        const approval = tab.getByRole('dialog', {
            name: 'Approve guest count',
        });
        await expect(approval).toHaveCount(0);
        const otherTable = tab.locator('li').filter({ hasText: 'Side table' });
        if (tab === personal) {
            await openBill(owner, 'Side table', '3');
            await owner.close();
            await expect(otherTable).toContainText('Available');
            // Let the activity refresh for Save update the other table before the POST returns.
            await tab.clock.fastForward(1100);
            await tab.route('**/bills', async (route) => {
                if (route.request().method() === 'POST')
                    await expect(otherTable).toContainText('3 guests');
                await route.continue();
            });
        }
        await button(tab, 'Save').click();
        await expect(approval).toContainText('Requested by Alma Vidal');
        if (tab === personal) {
            await tab.unroute('**/bills');
            await expect(otherTable).toContainText('3 guests');
        }
        await expect(approval).toContainText(`Centro · Table ${name}`);
        await expect(approval.getByText('2', { exact: true })).toBeVisible();
        await expect(approval.getByText('4 guests')).toBeVisible();
        await expect(button(tab, 'Alma Vidal')).toHaveCount(0);
        const pin = approval.getByLabel('Six-digit Service PIN');
        const minimize = tab.getByRole('button', { name: /^Minimize · / });
        if (tab === personal) {
            await minimize.click();
            sql(`UPDATE service_approvals SET expires_at=datetime('now','-1 second') WHERE pending_session IS NOT NULL
                AND dining_table_id IN (SELECT id FROM dining_tables WHERE name='Courtyard')`);
            await seat(tab, 'Garden bench');
            await button(tab, 'Review expired').click();
            await expect(pin).toHaveCount(0);
            await button(tab, 'Back').click();
            await expect(count).toHaveValue('4');
            await button(tab, 'Save').click();
            await approval.getByRole('searchbox').fill('carl');
            await expect(button(tab, 'Inés Luna')).toHaveCount(0);
            await button(tab, 'Carlos Díaz').click();
            await pin.fill('731905');
            await button(tab, 'Approve').click();
            await expect(approval.getByRole('alert')).toContainText(
                'Could not verify',
            );
            await expect(pin).toHaveValue('');
            await pin.fill('689204');
        } else {
            await button(tab, 'Carlos Díaz').click();
            await pin.fill('689204');
            await minimize.click();
            await expect(edit.locator('..')).toContainText('2 guests');
            await tab.getByRole('button', { name: /^Approval · / }).click();
            await expect(pin).toHaveValue('');
            await admin
                .getByRole('article')
                .filter({ hasText: 'Guest approver' })
                .getByText('Review removal')
                .click();
            await button(admin, 'Remove role').click();
            await expect(admin.getByText('Role removed.')).toBeVisible();
            await expect(button(tab, 'Carlos Díaz')).toHaveCount(0, {
                timeout: 10000,
            });
            await expect(button(tab, 'Inés Luna')).toHaveAttribute(
                'aria-pressed',
                'true',
            );
            await pin.fill('731905');
        }
        const release = Promise.withResolvers<void>();
        await tab.route(
            '**/approvals',
            async (route) => {
                await release.promise;
                await route.continue();
            },
            { times: 1 },
        );
        await button(tab, 'Approve').click();
        await expect(button(tab, 'Approve')).toBeDisabled();
        await expect(button(tab, 'Back')).toBeDisabled();
        await expect(minimize).toBeDisabled();
        await expect(pin).toHaveJSProperty('readOnly', true);
        release.resolve();
        await expect(approval).toHaveCount(0);
        await expect(edit.locator('..')).toContainText('4 guests');
        await tab.reload();
        await expect(
            tab.getByRole('heading', { name: 'Alma Vidal' }),
        ).toBeVisible();
        await expect(edit.locator('..')).toContainText('4 guests');
        await expect(
            tab.getByRole('button', { name: /^Approval · / }),
        ).toHaveCount(0);
    }
    await personal.close();
    await admin.close();
});

test('the station grid preserves FIFO rows, all dish lines and reading position across arrivals', async ({
    page,
}) => {
    // Control queue sizes independently of the real submissions exercised above.
    let sizes = [2, 4, 5, 3];
    const dishes = [
        'Grilled chicken',
        'Roasted potatoes',
        'Tomato soup',
        'Fish tacos',
        'Caesar salad',
        'Mushroom risotto',
        'Beef sliders',
        'French fries',
        'Steak sandwich',
        'Avocado toast',
        'Shrimp pasta',
        'Garlic bread',
    ];
    let unavailable = false;
    await page.route('**/tickets?*', (route) =>
        unavailable
            ? route.fulfill({ status: 503 })
            : route.fulfill({
                  json: sizes.map((count, i) => ({
                      id: `${i}:kitchen`,
                      table: String(i + 8),
                      order: i + 101,
                      round: 1,
                      station: 'Kitchen',
                      elapsedMs: 125000,
                      lines: Array.from({ length: count }, (_, j) => ({
                          quantity: 1,
                          name: dishes[(j + i) % dishes.length],
                          status: 'Pending',
                          note:
                              j === 3 ? 'No onions, salsa on the side.' : null,
                      })),
                  })),
              }),
    );
    await page.setViewportSize({ width: 1366, height: 1440 });
    await signIn(page, '/service-login', 'queue@example.test');
    await page.getByRole('link', { name: 'Centro at Casa Oliva' }).click();
    const bars = page.getByRole('button', { name: /^Bar #\d+$/ });
    await expect(bars).toHaveCount(2);
    expect(new Set(await bars.allTextContents()).size).toBe(2);
    await expect(page.getByText('General preparation (virtual)')).toBeVisible();
    await expect(page.getByText(/^General preparation #\d+$/)).toBeVisible();
    await page.getByRole('button', { name: 'Kitchen' }).click();
    await page.getByRole('button', { name: 'View tickets' }).click();
    const cards = page.getByRole('article');
    const layout = () =>
        cards.evaluateAll((nodes) =>
            nodes.map((node) => {
                const { left, top, bottom } = node.getBoundingClientRect();
                return {
                    left,
                    top,
                    bottom,
                    count: node.querySelectorAll('li').length,
                };
            }),
        );
    await expect(cards).toHaveCount(4);
    const [a, b, c, d] = await layout();
    expect([a.top, b.top, c.top]).toEqual([a.top, a.top, a.top]);
    expect(d.left).toBe(a.left);
    expect(d.top).toBeGreaterThan(b.bottom);
    // Larger text must reduce the column count even at the same viewport width.
    const enlarged = await page.addStyleTag({
        content: 'html { font-size: 22px }',
    });
    const larger = await layout();
    expect(larger[0].left).toBe(larger[2].left);
    expect(larger[0].top).toBe(larger[1].top);
    await enlarged.evaluate((style) => style.remove());
    await page.setViewportSize({ width: 800, height: 1440 });
    const two = await layout();
    expect(two[0].left).toBe(two[2].left);
    expect(two[1].left).toBe(two[3].left);
    expect(two[2].top).toBeGreaterThan(two[1].bottom);
    expect(two[2].top).toBe(two[3].top);
    expect(two.map((card) => card.count)).toEqual(sizes);

    sizes = [18, 2, 5];
    await page.setViewportSize({ width: 1920, height: 1080 });
    await expect(cards).toHaveCount(3);
    const first = cards.filter({ hasText: '#101' });
    const sheets = first.getByRole('button', { name: /^Sheet / });
    await expect(sheets.first()).toBeVisible();
    const before = await layout();
    expect(before[1].left - before[0].left).toBeGreaterThan(
        1.9 * (before[2].left - before[1].left),
    );
    const names = [];
    for (const sheet of await sheets.all()) {
        await sheet.click();
        await expect(sheet).toHaveAttribute('aria-pressed', 'true');
        names.push(
            ...(await first
                .getByRole('listitem')
                .locator('p:first-child')
                .allTextContents()),
        );
        expect(await layout()).toEqual(before);
    }
    expect(names).toEqual(
        Array.from(
            { length: 18 },
            (_, j) => `1 × ${dishes[j % dishes.length]}`,
        ),
    );
    sizes = [18, 2, 5, ...Array(15).fill(3)];
    await expect(cards).toHaveCount(18);
    expect((await layout()).slice(0, 3)).toEqual(before);
    await expect(sheets.last()).toHaveAttribute('aria-pressed', 'true');
    await expect(cards.getByText('New')).toHaveCount(18);
    const scroll = () =>
        first.evaluate((card) => card.parentElement!.scrollTop);
    await first.evaluate((card) => (card.parentElement!.scrollTop = 300));
    expect(await scroll()).toBe(300);
    unavailable = true;
    await expect(page.getByText(/Unable to refresh tickets/)).toBeVisible();
    await expect(cards).toHaveCount(0);
    unavailable = false;
    await expect(cards).toHaveCount(18);
    await expect(sheets.last()).toHaveAttribute('aria-pressed', 'true');
    await expect.poll(scroll).toBe(300);
    await first.evaluate((card) => (card.parentElement!.scrollTop = 0));
    await page.setViewportSize({ width: 390, height: 760 });
    await expect(first.locator('li')).toHaveCount(18);
    await expect(
        page.getByRole('button', { name: '16 new below' }),
    ).toBeVisible();
    await cards
        .filter({ hasText: '#110' })
        .evaluate((el) => el.scrollIntoView({ block: 'center' }));
    await expect(
        page.getByRole('button', { name: '8 new above' }),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: '7 new below' }),
    ).toBeVisible();
    await page.getByRole('button', { name: '7 new below' }).click();
    await expect(cards.filter({ hasText: '#112' })).toBeInViewport({
        ratio: 1,
    });
    sizes = [1, 1, 1];
    await expect(cards.locator('li')).toHaveCount(3);
    sizes = [4, 4, 4];
    await expect(cards.locator('li')).toHaveCount(12);
    await expect(
        cards.locator('strong').filter({ hasText: 'Note:' }),
    ).toHaveCount(3);
});

test.describe('Preparation reading position', () => {
    async function openBoard(
        page: Page,
        sizes: number[],
        note: string | null = null,
    ) {
        await page.route('**/tickets?*', (route) =>
            route.fulfill({
                json: sizes.map((count, i) => ({
                    id: `${i}:1`,
                    table: String(i + 1),
                    round: 1,
                    order: 100 + i,
                    station: 'Kitchen',
                    elapsedMs: 805000,
                    lines: Array.from({ length: count }, (_, j) => ({
                        name: `Dish ${j + 1}`,
                        quantity: 1,
                        note: j === 1 ? note : null,
                        status: 'Pending',
                    })),
                })),
            }),
        );
        await signIn(page, '/service-login', 'queue@example.test');
        await page.getByRole('link', { name: 'Centro at Casa Oliva' }).click();
        await page.getByRole('button', { name: 'Kitchen' }).click();
        await page.getByRole('button', { name: 'View tickets' }).click();
        const cards = page.getByRole('article');
        await expect(cards).toHaveCount(sizes.length);
        return cards;
    }

    test('a long note remains readable without hiding the next sheet', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 360, height: 530 });
        const cards = await openBoard(
            page,
            [12, 3],
            'Extra note '.repeat(89) + 'Last word',
        );
        const first = cards.first();
        const neighbor = () => cards.last().evaluate((card) => card.offsetTop);
        const top = await neighbor();
        await first.getByRole('button', { name: /^Sheet 2 of/ }).click();
        const note = first.getByText(/Last word/);
        await note.evaluate((el) => el.scrollIntoView({ block: 'end' }));
        // The last word must be reachable, not merely the first visible fragment.
        expect(
            await note.evaluate((el) => {
                const range = document.createRange();
                range.selectNodeContents(el.lastChild!);
                const last = Array.from(range.getClientRects()).at(-1)!;
                return el.contains(
                    document.elementFromPoint(
                        last.left + 1,
                        last.top + last.height / 2,
                    ),
                );
            }),
        ).toBe(true);
        await first.getByRole('button', { name: /^Sheet 3 of/ }).click();
        await expect(first.getByRole('listitem').first()).toContainText(
            'Dish 3',
        );
        await expect(first.getByRole('listitem').first()).toBeInViewport({
            ratio: 1,
        });
        expect(await neighbor()).toBe(top);
    });

    test('enlarged sheet controls do not overlap the remaining counts', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 360, height: 530 });
        const first = (await openBoard(page, [12], 'No onions')).first();
        await page.addStyleTag({ content: 'html { font-size: 22px }' });
        for (const width of [360, 320]) {
            await page.setViewportSize({ width, height: 530 });
            const tab = await first.getByRole('button').last().boundingBox();
            const counts = await first.getByText(/more/).boundingBox();
            const tabs = first.getByRole('button');
            expect(tab!.y).toBe((await tabs.first().boundingBox())!.y);
            await tabs.last().scrollIntoViewIfNeeded();
            await expect(tabs.last()).toBeInViewport({ ratio: 1 });
            expect(
                tab!.x + tab!.width <= counts!.x ||
                    tab!.y + tab!.height <= counts!.y,
            ).toBe(true);
            expect(await first.evaluate((c) => c.scrollWidth)).toBe(
                await first.evaluate((c) => c.clientWidth),
            );
        }
    });

    for (const action of ['retry', 'cancel']) {
        async function interrupt(page: Page) {
            const cards = page.getByRole('article');
            if (action === 'retry') {
                await page.route(
                    '**/tickets?*',
                    (route) => route.fulfill({ status: 503 }),
                    { times: 1 },
                );
                await expect(
                    page.getByText(/Unable to refresh tickets/),
                ).toBeVisible();
                await expect(cards).toHaveCount(0);
            } else {
                await page.getByRole('button', { name: 'Stations' }).click();
                await expect(cards).toHaveCount(0);
                await page
                    .getByRole('button', { name: /^Bar #/ })
                    .first()
                    .click();
                await page.getByRole('button', { name: 'Cancel' }).click();
            }
        }

        test(`restores the position inside a long note after ${action}`, async ({
            page,
        }) => {
            await page.setViewportSize({ width: 360, height: 530 });
            const cards = await openBoard(
                page,
                [12, 12],
                'Extra note '.repeat(89) + 'Last word',
            );
            const first = cards.first();
            const secondSheet = first.getByRole('button', {
                name: /^Sheet 2 of/,
            });
            await secondSheet.click();
            const pane = first.getByRole('list').locator('..');
            await pane.evaluate((el) => (el.scrollTop = 400));
            await expect(pane).toHaveJSProperty('scrollTop', 400);
            const other = cards.last();
            await other.getByRole('button', { name: /^Sheet 2 of/ }).click();
            const otherPane = other.getByRole('list').locator('..');
            await otherPane.evaluate((el) => (el.scrollTop = 125));
            await interrupt(page);
            await expect(secondSheet).toHaveAttribute('aria-pressed', 'true');
            await expect(pane).toHaveJSProperty('scrollTop', 400);
            await expect(otherPane).toHaveJSProperty('scrollTop', 125);
            await first.getByRole('button', { name: /^Sheet 3 of/ }).click();
            await expect(pane).toHaveJSProperty('scrollTop', 0);
            await secondSheet.click();
            await expect(pane).toHaveJSProperty('scrollTop', 0);
            await page.getByRole('button', { name: 'Stations' }).click();
            await page
                .getByRole('button', { name: /^Bar #/ })
                .first()
                .click();
            await page.getByRole('button', { name: 'View tickets' }).click();
            await other.getByRole('button', { name: /^Sheet 2 of/ }).click();
            await expect(otherPane).toHaveJSProperty('scrollTop', 0);
        });

        test(`preserves the live row widths, scroll and sheet after ${action}`, async ({
            page,
        }) => {
            await page.setViewportSize({ width: 1920, height: 1080 });
            const sizes = [15];
            const cards = await openBoard(page, sizes);
            await cards.first().getByRole('button').last().click();
            sizes.push(...Array(15).fill(5));
            await expect(cards).toHaveCount(16);
            await cards
                .first()
                .evaluate((c) => (c.parentElement!.scrollTop = 480));
            const positions = () =>
                cards.evaluateAll((nodes) =>
                    nodes.map((c) => {
                        const { x, y, width } = c.getBoundingClientRect();
                        return [x, y, width];
                    }),
                );
            const before = await positions();
            expect(before[0][2]).toBeGreaterThan(before[1][2]);
            await interrupt(page);
            await expect(cards).toHaveCount(16);
            expect(await positions()).toEqual(before);
            await expect(
                cards.first().getByRole('button', { name: 'Sheet 2 of 2' }),
            ).toHaveAttribute('aria-pressed', 'true');
        });
    }
});
