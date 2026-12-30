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
    await expect(drawer.getByText('Retry edit', { exact: true })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(note).toHaveValue('No onion');
    await click('Retry edit');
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
    await expect(button(personal, 'Retry add')).toBeEnabled();
    expect(attempts).toHaveLength(3);
    await expect(dialog.getByLabel('Note (optional)')).toHaveValue('No onion');
    await expect(dialog.getByLabel('Quantity', { exact: true })).toHaveValue(
        '2',
    );
    await click(personal, 'Retry add');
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
        await expect(button(personal, 'Retry edit')).toBeVisible();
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
    const retry = button(terminal, 'Retry add');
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
}

async function startOwnerVisit(page: Page, table: string) {
    addServiceTable(table);
    await signIn(page, '/service-login', 'terminal@example.test');
    await page.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    await openBill(page, table, '2');
    await button(page, `Open menu · ${table}`).waitFor();
}

async function correctGuests(page: Page, table: string, ...counts: string[]) {
    const open = button(page, `Open menu · ${table}`);
    await expect(page.locator('body')).toHaveJSProperty('inert', false);
    for (const count of counts) {
        await open.press('Shift+Enter');
        await page.getByRole('spinbutton', { name: 'Guest count' }).fill(count);
        await button(page, 'Save').click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(
            page.getByRole('listitem').filter({ has: open }),
        ).toContainText(`${count} guests`);
    }
}

async function reviewCancellation(tab: Page, table: string) {
    await button(tab, `Open menu · ${table}`).click();
    await reviewOrder(tab);
    await button(tab, 'Cancel bill').click();
    await tab.getByLabel('Duplicate seating').check();
    const confirm = button(tab, 'Confirm cancellation');
    await expect(confirm).toBeEnabled();
    return confirm;
}

async function cancelBill(tab: Page, table: string) {
    const confirm = await reviewCancellation(tab, table);
    await confirm.press('Enter');
    await confirm.press('Enter');
    await expect(tab.getByText(`cancelled · Table ${table}`)).toBeVisible();
}

async function holdCancellation(tab: Page) {
    const committed = Promise.withResolvers<void>();
    const deliver = Promise.withResolvers<void>();
    await tab.route(
        '**/orders',
        async (route) => {
            const response = await route.fetch();
            const data = await response.json();
            expect((data.actor?.orders ?? data).cancelled).toBe(true);
            committed.resolve();
            await deliver.promise;
            await route.fulfill({ response });
        },
        { times: 1 },
    );
    const confirm = button(tab, 'Confirm cancellation');
    await confirm.press('Enter');
    await confirm.press('Enter');
    await committed.promise;
    return deliver.resolve;
}

async function refreshFloor(tab: Page) {
    await tab.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    );
}

// Activity can overlap work. Start another read without a visibility change
// (which now locks the workspace) or advancing the timeout of a pending write.
async function holdFloorRead(
    tab: Page,
    trigger = async () => {
        await tab.clock.setFixedTime(
            (await tab.evaluate(() => Date.now())) + 1100,
        );
        await tab.keyboard.press('Shift');
    },
    path = '**/bills',
) {
    const start = Promise.withResolvers<void>();
    const read = Promise.withResolvers<void>();
    const deliver = Promise.withResolvers<void>();
    await tab.route(
        path,
        async (route) => {
            expect(route.request().method()).toBe('GET');
            await start.promise;
            const response = await route.fetch();
            read.resolve();
            await deliver.promise;
            await route.fulfill({ response });
        },
        { times: 1 },
    );
    const requested = tab.waitForRequest(path);
    await trigger();
    const request = await requested;
    return {
        read: () => {
            start.resolve();
            return read.promise;
        },
        deliver: async () => {
            deliver.resolve();
            const response = await request.response();
            expect(response?.ok()).toBe(true);
            await response!.finished();
            // Let the floor render before checking fields that should survive the response.
            await tab.evaluate(
                () =>
                    new Promise<void>((done) =>
                        requestAnimationFrame(() =>
                            requestAnimationFrame(() => done()),
                        ),
                    ),
            );
        },
    };
}

async function reopenInAnotherTab(page: Page, table: string) {
    const remote = await page.context().newPage();
    await startOwnerVisit(remote, table);
    await cancelBill(remote, table);
    await Promise.all([
        page.waitForResponse('**/bills'),
        page.goto(remote.url()),
    ]);
    await expect(button(page, `Open bill · ${table}`)).toBeEnabled();
    await openBill(remote, table, '2');
    await button(remote, `Open menu · ${table}`).waitFor();
    return remote;
}

async function crossFloorReads(page: Page, change: () => Promise<void>) {
    await page.route('**/bills', (route) => route.continue());
    const current = await holdFloorRead(page);
    const stale = await holdFloorRead(page);
    await stale.read();
    await change();
    await current.read();
    await current.deliver();
    return stale.deliver;
}

test('an owner cancels only the reviewed visit, including a waiter’s draft, in both Service modes', async ({
    page,
    browser,
    baseURL,
}) => {
    test.setTimeout(90000);
    addServiceTable('Fountain');
    const personal = await browser.newPage({
        baseURL,
        ignoreHTTPSErrors: true,
        viewport: { width: 375, height: 812 },
        hasTouch: true,
    });
    const waiter = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    await openService(page, personal);
    await unlock(page, 'Inés Luna', '731905');
    await signIn(personal, '/service-login', 'terminal@example.test');
    await signIn(waiter, '/service-login', 'mario-cruz@example.test');
    for (const tab of [personal, waiter])
        await tab.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    async function seat(tab: Page) {
        await tab.reload();
        await openBill(tab, 'Fountain', '3');
        await button(tab, 'Open menu · Fountain').click();
    }
    for (const owner of [page, personal]) {
        await seat(owner);
        await reviewOrder(owner);
        const cancel = button(owner, 'Cancel bill');
        await cancel.click();
        await expect(
            owner.getByRole('heading', { name: 'Table Fountain' }),
        ).toBeVisible();
        await expect(owner.getByText(/Bill #\d+ · Inés Luna/)).toBeVisible();
        const confirm = button(owner, 'Confirm cancellation');
        await expect(confirm).toBeDisabled();
        await owner.getByLabel('Opened by mistake').check();
        await button(owner, 'Back to order').click();
        await cancel.click();
        await expect(owner.getByLabel('Opened by mistake')).not.toBeChecked();
        await owner.getByLabel('Other', { exact: true }).check();
        const note = owner.getByLabel('Note (required)');
        await note.fill('Moved');
        await expect(confirm).toBeEnabled();
        await confirm.press('Enter');
        await expect(confirm).toHaveAccessibleDescription(
            'Press again to confirm',
        );
        // An input update can change the submitted note without blurring the button.
        await note.evaluate((input: HTMLInputElement) => {
            input.setRangeText(
                ' to the patio',
                input.value.length,
                input.value.length,
            );
            input.dispatchEvent(new InputEvent('input', { bubbles: true }));
        });
        await expect(note).toHaveValue('Moved to the patio');
        await expect(confirm).toBeFocused();
        await expect(confirm).toHaveAccessibleDescription('Hold to confirm');
        await note.fill(' \u200b\u2800\u2066 ');
        await expect(confirm).toBeDisabled();
        await note.fill('Moved\0 to the patio');
        await expect(note).toHaveValue('Moved\0 to the patio');
        await expect(confirm).toBeDisabled();
        await expect(owner.getByRole('alert')).toContainText(/note/);
        await note.fill('Moved to the patio');
        // Make the server reject this submission without changing the local input.
        await owner.route(
            '**/orders',
            (route) =>
                route.continue({
                    postData: {
                        ...route.request().postDataJSON(),
                        note: '\u2066\0Patio',
                    },
                }),
            { times: 1 },
        );
        await confirm.press('Enter');
        await confirm.press('Enter');
        await expect(owner.getByRole('alert')).toContainText(/reason and note/);
        await expect(note).toBeFocused();
        await expect(owner.getByLabel('Other', { exact: true })).toBeChecked();
        await expect(note).toHaveValue('Moved to the patio');
        await note.fill('Moved to a different table');
        await expect(owner.getByRole('alert')).toHaveCount(0);
        const gate = Promise.withResolvers<void>();
        await owner.route(
            '**/orders',
            async (route) => {
                await gate.promise;
                await route.continue();
            },
            { times: 1 },
        );
        const sent = owner.waitForRequest('**/orders');
        await confirm.click({ delay: 1350 });
        const original = await sent;
        await expect(note).not.toBeEditable();
        await expect(owner.getByLabel('Other', { exact: true })).toBeDisabled();
        await expect(button(owner, 'Back to order')).toBeDisabled();
        await expect(button(owner, 'Cancelling…')).toBeDisabled();
        await expect(
            owner.getByRole('complementary').locator('button:enabled'),
        ).toHaveCount(0);
        gate.resolve();
        const notice = owner.getByText(/Bill #\d+ cancelled · Table Fountain/);
        await expect(notice).toBeVisible();
        await expect(button(owner, 'Open bill · Fountain')).toBeEnabled();

        await seat(waiter);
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
        await expect(cancel).toBeEnabled();
        if (owner === personal)
            sql("UPDATE dining_tables SET is_active=0 WHERE name='Fountain'");
        await cancel.click();
        await expect(owner.getByText(/Only active tables/)).toBeVisible();
        await expect(owner.getByText(/Bill #\d+ · Mario Cruz/)).toBeVisible();
        await expect(owner.getByText('1 × Burger')).toBeVisible();
        await expect(button(owner, 'Increase Burger')).toHaveCount(0);
        const discard = button(owner, 'Discard items and cancel bill');
        await owner.getByLabel('Other', { exact: true }).check();
        await note.fill('\ufff9');
        await expect(button(owner, 'Back to order')).toBeEnabled();
        await expect(discard).toBeDisabled();
        await expect(owner.getByRole('alert')).toContainText('visible text');
        await expect(note).toBeInViewport({ ratio: 1 });
        await owner.getByLabel('Guests left before ordering').check();
        await button(waiter, 'Increase Burger').click();
        await expect(waiter.getByText('2 × Burger')).toBeVisible();
        await discard.click({ delay: 1350 });
        await expect(owner.getByText(/This bill changed/)).toBeVisible();
        await expect(owner.getByText('2 × Burger')).toBeVisible();
        await button(owner, 'Review changes').click();
        await cancel.click();
        await expect(discard).toBeDisabled();
        await owner.getByLabel('Guests left before ordering').check();
        await discard.click({ delay: 1350 });
        await expect(notice).toBeVisible();
        await owner.reload();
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

test('checking an uncertain cancellation can retry the read but requires a fresh cancellation review', async ({
    page,
}) => {
    await startOwnerVisit(page, 'Mulberry');
    const confirm = await reviewCancellation(page, 'Mulberry');
    const actions: string[] = [];
    await page.route('**/orders', (route) => {
        actions.push(route.request().postDataJSON().action);
        if (actions.length <= 2) return route.fulfill({ status: 503 });
        return route.continue();
    });
    await confirm.press('Enter');
    await confirm.press('Enter');
    await expect(button(page, 'Check bill')).toBeEnabled();
    await expect(page.getByRole('button', { name: /^Retry/ })).toHaveCount(0);
    await button(page, 'Check bill').click();
    await expect(page.getByRole('alert')).toContainText(
        'Could not load the bill',
    );
    await button(page, 'Reload bill').click();
    await expect(button(page, 'Cancel bill')).toBeEnabled();
    await expect(confirm).toHaveCount(0);
    await button(page, 'Cancel bill').click();
    await expect(page.getByLabel('Duplicate seating')).not.toBeChecked();
    await expect(confirm).toBeDisabled();
    expect(actions).toEqual(['cancel', 'view', 'view', 'view']);
});

test('a corrected guest count requires a new reason and confirmation, with or without a floor refresh', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Sunroom');
    const remote = await context.newPage();
    await remote.goto(page.url());
    async function correct(guests: string) {
        await button(remote, 'Open menu · Sunroom').press('Shift+Enter');
        await remote.getByLabel('Guest count', { exact: true }).fill(guests);
        await button(remote, 'Save').click();
        await expect(remote.getByRole('dialog')).toHaveCount(0);
    }
    await button(page, 'Open menu · Sunroom').click();
    await button(page, 'Quick add Burger').click();
    await reviewOrder(page);
    const ticket = page.getByRole('complementary');
    const reason = page.getByLabel('Duplicate seating');
    const discard = button(page, 'Discard items and cancel bill');
    await button(page, 'Cancel bill').click();
    await expect(ticket).toContainText('2 guests');
    await reason.check();

    // Only the ticket response can supply the new count while floor reads fail.
    await page.route('**/bills', (route) => route.fulfill({ status: 503 }));
    await correct('7');
    await expect(discard).toBeEnabled();
    await discard.press('Enter');
    await discard.press('Enter');
    await expect(ticket).toContainText('This bill changed');
    await expect(ticket).toContainText('7 guests');
    await expect(ticket).toContainText('1 × Burger');
    await button(page, 'Review changes').click();
    await button(page, 'Cancel bill').click();
    await expect(ticket).toContainText('7 guests');
    await expect(reason).not.toBeChecked();
    await reason.check();
    await expect(discard).toBeEnabled();
    await discard.press('Enter');
    await expect(discard).toHaveAccessibleDescription('Press again to confirm');

    await correct('4');
    await page.unrouteAll({ behavior: 'wait' });
    await refreshFloor(page);
    await expect(ticket).toContainText('4 guests');
    await expect(ticket).toContainText('This bill changed');
    await button(page, 'Review changes').click();
    await button(page, 'Cancel bill').click();
    await expect(reason).not.toBeChecked();
    await expect(discard).toBeDisabled();
    await reason.check();
    await expect(discard).toBeEnabled();
    await discard.press('Enter');
    await expect(discard).toHaveAccessibleDescription('Press again to confirm');
    await discard.press('Enter');
    await expect(page.getByText(/cancelled · Table Sunroom/)).toBeVisible();
});

test('reusing a table name requires a new cancellation review on both ticket and floor updates', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Solarium');
    const confirm = await reviewCancellation(page, 'Solarium');
    const reason = page.getByLabel('Duplicate seating');
    const remote = await context.newPage();
    await page.route('**/bills', (route) => route.fulfill({ status: 503 }));
    sql("UPDATE dining_tables SET name='Palm room' WHERE name='Solarium'");
    addServiceTable('Solarium');
    await remote.goto(page.url());
    await openBill(remote, 'Solarium', '4');
    await button(remote, 'Open menu · Solarium').waitFor();

    // Only the rejection can tell this tab which table it actually reviewed.
    await confirm.press('Enter');
    await confirm.press('Enter');
    for (const name of ['Palm room', 'Rose room']) {
        await expect(page.getByText(/This bill changed/)).toBeVisible();
        await expect(
            page.getByRole('heading', { name: `Table ${name}` }),
        ).toBeVisible();
        await button(page, 'Review changes').click();
        await button(page, 'Cancel bill').click();
        await expect(reason).not.toBeChecked();
        await expect(confirm).toBeDisabled();
        await reason.check();
        await expect(confirm).toBeEnabled();
        await confirm.press('Enter');
        await expect(confirm).toHaveAccessibleDescription(
            'Press again to confirm',
        );
        if (name === 'Palm room') {
            sql(
                "UPDATE dining_tables SET name='Rose room' WHERE name='Palm room'",
            );
            await page.unrouteAll({ behavior: 'wait' });
            await refreshFloor(page);
        }
    }
    await confirm.press('Enter');
    await expect(page.getByText(/cancelled · Table Rose room/)).toBeVisible();
    await expect(button(page, 'Open bill · Rose room')).toBeEnabled();
    await expect(
        page.getByRole('listitem').filter({ hasText: 'Solarium' }),
    ).toContainText('4 guests');
});

test('a delayed opening and an unfinished form cannot claim a newly released table', async ({
    page,
    browser,
    baseURL,
}) => {
    addServiceTable('Courtyard');
    const context = await browser.newContext({
        baseURL,
        ignoreHTTPSErrors: true,
    });
    const waiter = await context.newPage();
    await signIn(page, '/service-login', 'terminal@example.test');
    await signIn(waiter, '/service-login', 'mario-cruz@example.test');
    for (const tab of [page, waiter])
        await tab.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    const editing = await context.newPage();
    await editing.goto(waiter.url());
    await button(editing, 'Open bill · Courtyard').click();
    await editing.getByLabel('Guest count').fill('5');

    const submit = Promise.withResolvers<void>();
    await waiter.route('**/bills', async (route) => {
        if (route.request().method() === 'POST') await submit.promise;
        await route.continue();
    });
    await openBill(waiter, 'Courtyard', '3');
    await expect(button(waiter, 'Opening…')).toBeDisabled();
    await openBill(page, 'Courtyard', '2');
    await cancelBill(page, 'Courtyard');
    await expect(button(page, 'Open bill · Courtyard')).toBeEnabled();

    const result = waiter.waitForResponse(
        (r) => r.request().method() === 'POST' && r.url().endsWith('/bills'),
    );
    submit.resolve();
    expect((await (await result).json()).opened).toBe(false);
    await expect(
        waiter.getByText('Table Courtyard changed. Check the updated floor.'),
    ).toBeVisible();
    await expect(button(waiter, 'Open bill · Courtyard')).toBeEnabled();
    await refreshFloor(editing);
    await expect(editing.getByRole('dialog')).toHaveCount(0);
    await expect(editing.getByText(/This table changed/)).toBeVisible();
    await openBill(page, 'Courtyard', '7');
    await expect(
        page.getByRole('listitem').filter({ hasText: 'Courtyard' }),
    ).toContainText('7 guests');
    await context.close();
});

test('a floor read started before cancellation can see the next visit', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Balcony');
    const confirm = await reviewCancellation(page, 'Balcony');
    await page.clock.install();
    await confirm.press('Enter');
    await expect(confirm).toHaveAccessibleDescription('Press again to confirm');
    // The next keydown starts the activity check just before the cancellation POST.
    await page.clock.fastForward(1100);
    const pending = await holdFloorRead(page, () => confirm.press('Enter'));
    await expect(button(page, 'Open bill · Balcony')).toBeEnabled();

    const remote = await context.newPage();
    await remote.goto(page.url());
    await openBill(remote, 'Balcony', '7');
    await button(remote, 'Open menu · Balcony').waitFor();
    await pending.read();
    await pending.deliver();
    await expect(
        page.getByRole('listitem').filter({ hasText: 'Balcony' }),
    ).toContainText('7 guests');
});

test('a personal floor read started before saving guests can replace the corrected visit', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Lantern');
    const menu = button(page, 'Open menu · Lantern');
    await menu.click();
    await reviewOrder(page);
    await page.getByLabel('Table details').click();
    await button(page, 'Update guest count').click();
    await page.getByRole('spinbutton', { name: 'Guest count' }).fill('5');
    await page.clock.install();
    await page.clock.fastForward(1100);
    const pending = await holdFloorRead(page, () =>
        button(page, 'Save').click(),
    );
    await expect(page.getByLabel('Table details')).toContainText('5 guests');

    const remote = await context.newPage();
    await remote.goto(page.url());
    await cancelBill(remote, 'Lantern');
    await openBill(remote, 'Lantern', '7');
    await button(remote, 'Open menu · Lantern').waitFor();
    await pending.read();
    await pending.deliver();
    await expect(menu).toBeVisible();
    await expect(
        page.getByRole('listitem').filter({ has: menu }),
    ).toContainText('7 guests');
    await expect(button(page, 'Cancel bill')).toHaveCount(0);
});

for (const [sequence, table] of [
    ['poll then receipt', 'Pier'],
    ['receipt then poll', 'Harbor'],
    ['poll then menu then receipt', 'Quay'],
]) {
    test(`a terminal keeps the next visit across a cancellation: ${sequence}`, async ({
        page,
        browser,
        baseURL,
    }) => {
        const owner = await browser.newPage({
            baseURL,
            ignoreHTTPSErrors: true,
        });
        await page.clock.install();
        await openService(page, owner);
        await startOwnerVisit(owner, table);
        await unlock(page, 'Inés Luna', '731905');
        await reviewCancellation(page, table);
        // Keep interception active while the two one-shot routes overlap.
        await page.route('**/terminal/**', (route) => route.continue());
        const pending = await holdFloorRead(
            page,
            () => page.clock.runFor(15000),
            '**/terminal/screen',
        );
        const deliver = await holdCancellation(page);
        const menu = button(page, `Open menu · ${table}`);
        const notice = page.getByText(`cancelled · Table ${table}`);
        const search = page.getByLabel('Search menu');
        const openEarly = sequence === 'poll then menu then receipt';
        try {
            if (sequence === 'receipt then poll') {
                deliver();
                await expect(
                    button(page, `Open bill · ${table}`),
                ).toBeEnabled();
            }
            await owner.reload();
            await openBill(owner, table, '7');
            await button(owner, `Open menu · ${table}`).waitFor();
            await pending.read();
            await pending.deliver();
            await expect(
                page.getByRole('listitem').filter({ has: menu }),
            ).toContainText('7 guests');
            if (openEarly) {
                await expect(notice).toHaveCount(0);
                await menu.click();
                await expect(search).toBeVisible();
                await search.fill('Burger');
            }
        } finally {
            deliver();
            await owner.close();
        }
        if (openEarly) {
            await expect(notice).toHaveCount(1);
            await expect(search).toHaveValue('Burger');
            await button(page, 'Tables').click();
        }
        await expect(notice).toBeVisible();
        await expect(
            page.getByRole('listitem').filter({ has: menu }),
        ).toContainText('7 guests');
        await expect(button(page, `Open bill · ${table}`)).toHaveCount(0);
    });
}

for (const [mode, first, table] of [
    ['terminal', 'floor', 'Bay'],
    ['terminal', 'receipt', 'Cove'],
    ['personal', 'floor', 'Marina'],
    ['personal', 'receipt', 'Jetty'],
]) {
    test(`${mode} Service keeps a table hidden after deactivation during cancellation (${first} first)`, async ({
        page,
        browser,
        baseURL,
    }) => {
        const admin = await browser.newPage({
            baseURL,
            ignoreHTTPSErrors: true,
        });
        const terminal = mode === 'terminal';
        await page.clock.install();
        if (terminal) {
            await openService(page, admin);
            addServiceTable(table);
            await unlock(page, 'Inés Luna', '731905');
            await openBill(page, table, '2');
        } else {
            await startOwnerVisit(page, table);
            await signIn(admin, '/login?dashboard=1', 'terminal@example.test');
        }
        await admin.goto('/casa-cobre/establishment');
        await admin.getByRole('button', { name: /Tables for Centro/i }).click();
        const row = admin
            .getByRole('dialog')
            .getByRole('listitem')
            .filter({ hasText: table });
        await row.getByRole('button', { name: 'Change status' }).click();
        await button(admin, 'Save draft').click();
        await row.getByRole('button', { name: 'Review status' }).click();
        await button(admin, 'Queue change').click();
        await button(admin, 'Review cutoff (1)').click();
        await expect(admin.getByRole('dialog')).toContainText(
            'Active → Inactive',
        );

        await reviewCancellation(page, table);
        const path = terminal ? '**/terminal/screen' : '**/bills';
        // Only this poll and the cancellation receipt may update the floor.
        await page.route(path, (route) => route.fulfill({ status: 503 }));
        const floor = await holdFloorRead(
            page,
            () => page.clock.runFor(15000),
            path,
        );
        const deliver = await holdCancellation(page);
        try {
            await button(admin, 'Apply next-period changes').click();
            await expect(row).toContainText('Inactive · Applied');
            await floor.read();
            if (first === 'floor') await floor.deliver();
            deliver();
            await expect(
                page.getByText(`cancelled · Table ${table}`),
            ).toBeVisible();
            if (first === 'receipt') await floor.deliver();
            await expect(page.getByText(table, { exact: true })).toHaveCount(0);
            await expect(button(page, `Open bill · ${table}`)).toHaveCount(0);
        } finally {
            deliver();
            await admin.close();
        }
    });
}

test('crossed floor reads remove an inactive table when its visit ends', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Atrium');
    sql("UPDATE dining_tables SET is_active=0 WHERE name='Atrium'");
    await page.reload();
    const row = page.getByRole('listitem').filter({ hasText: 'Atrium' });
    await expect(row).toContainText('Mesa inactiva');
    const remote = await context.newPage();
    await remote.goto(page.url());
    await page.route('**/bills', (route) => route.continue());
    const after = await holdFloorRead(page);
    const before = await holdFloorRead(page);
    await before.read();
    await cancelBill(remote, 'Atrium');
    await after.read();
    await before.deliver();
    await after.deliver();
    await expect(row).toHaveCount(0);
});

test('crossed floor reads preserve a cancellation reviewed after a guest correction', async ({
    page,
}) => {
    const remote = await reopenInAnotherTab(page, 'Terrace');
    await button(remote, 'Open menu · Terrace').press('Shift+Enter');
    await remote.getByLabel('Guest count', { exact: true }).fill('7');
    const deliverStale = await crossFloorReads(page, async () => {
        await button(remote, 'Save').click();
        await expect(remote.getByRole('dialog')).toHaveCount(0);
    });

    const confirm = await reviewCancellation(page, 'Terrace');
    const ticket = page.getByRole('complementary');
    await expect(ticket).toContainText('7 guests');
    const other = page.getByLabel('Other', { exact: true });
    const note = page.getByLabel('Note (required)');
    await other.check();
    await note.fill('Moved to the patio');
    await deliverStale();
    await expect(ticket).toContainText('7 guests');
    await expect(other).toBeChecked();
    await expect(note).toHaveValue('Moved to the patio');
    await confirm.press('Enter');
    await confirm.press('Enter');
    await expect(page.getByText(/cancelled · Table Terrace/)).toBeVisible();
});

async function holdAddedBurger(page: Page) {
    await page.getByRole('button', { name: /Food Burger/ }).click();
    const note = page.getByLabel('Note (optional)');
    await note.fill('Extra cheese');

    const committed = Promise.withResolvers<void>();
    const drop = Promise.withResolvers<void>();
    const writes: Request[] = [];
    await page.route('**/orders', async (route) => {
        if (route.request().postDataJSON().action !== 'add')
            return route.continue();
        writes.push(route.request());
        if (writes.length > 1) return route.continue();
        const response = await route.fetch();
        expect((await response.json()).draft).toHaveLength(1);
        committed.resolve();
        await drop.promise;
        await route.abort();
    });
    await button(page, 'Add to unsent · 120.00').click();
    await committed.promise;
    return { note, writes, drop: drop.resolve };
}

test('an unconfirmed add keeps its operation through a failed bill refresh after two guest corrections', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Portico');
    const remote = await context.newPage();
    await remote.goto(page.url());
    await button(page, 'Open menu · Portico').click();
    const { note, writes, drop } = await holdAddedBurger(page);
    try {
        await page.route(
            '**/orders',
            (route) => {
                expect(route.request().postDataJSON().action).toBe('view');
                return route.fulfill({ status: 503 });
            },
            { times: 1 },
        );
        await correctGuests(remote, 'Portico', '3', '4');
        const floor = page.waitForResponse('**/bills');
        await refreshFloor(page);
        await floor;
        await expect(note).toBeVisible();
        await expect(note).toBeDisabled();
    } finally {
        drop();
    }

    await expect(page.getByRole('alert')).toContainText(
        'Could not load the bill',
    );
    await button(page, 'Reload bill').click();
    await expect(note).toHaveValue('Extra cheese');
    await expect(note).not.toBeEditable();
    expect(writes).toHaveLength(1);
    await button(page, 'Retry add').click();
    await expect(page.getByRole('dialog')).toBeHidden();
    expect(writes).toHaveLength(2);
    expect(writes[1].postDataJSON()).toEqual(writes[0].postDataJSON());
    await button(remote, 'Open menu · Portico').click();
    await reviewOrder(remote);
    await expect(remote.getByText('Unsent · 1')).toBeVisible();
    await expect(remote.getByText('Extra cheese')).toBeVisible();
    await expect(button(remote, 'Send to preparation · 120.00')).toBeEnabled();
});

async function loseWriteReplies(page: Page, loss: 'before' | 'after') {
    const writes: Request[] = [];
    await page.route('**/orders', async (route) => {
        if (route.request().postDataJSON().action === 'view')
            return route.continue();
        writes.push(route.request());
        if (writes.length > 3) return route.continue();
        if (loss === 'after') expect((await route.fetch()).ok()).toBe(true);
        await route.fulfill({ status: 503 });
    });
    return writes;
}

test('reconnecting can replay an edit with its original ID but cannot remove the item', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Agate');
    await button(page, 'Open menu · Agate').click();
    await button(page, 'Quick add Water').click();
    await reviewOrder(page);
    for (const [action, retry, result] of [
        ['Increase Water', 'Retry edit', '2 × Water'],
        ['Remove Water', 'Retry removal', 'Unsent · 0'],
    ]) {
        const writes: Request[] = [];
        await page.route('**/orders', async (route) => {
            writes.push(route.request());
            if (writes.length > 3) return route.continue();
            if (writes.length === 3) await context.setOffline(true);
            await route.abort('internetdisconnected');
        });
        await button(page, action).click();
        const recover = button(page, retry);
        await expect(recover).toBeEnabled();
        await context.setOffline(false);
        if (action === 'Remove Water') {
            await recover.press('Enter');
            await expect(recover).toHaveAccessibleDescription(
                'Press again to confirm',
            );
            expect(writes).toHaveLength(3);
            await recover.press('Enter');
        }
        await expect(page.getByText(result)).toBeVisible();
        expect(writes.map((r) => r.postDataJSON())).toEqual(
            Array(4).fill(writes[0].postDataJSON()),
        );
        await page.unrouteAll({ behavior: 'wait' });
    }
});

for (const [action, loss, table] of [
    ['Increase', 'before', 'Pine'],
    ['Remove', 'before', 'Maple'],
    ['Increase', 'after', 'Spruce'],
    ['Remove', 'after', 'Willow'],
] as const) {
    test(`a bill refresh keeps Retry for ${action} when the response is lost ${loss} commit`, async ({
        page,
        context,
    }) => {
        await startOwnerVisit(page, table);
        const peer = await context.newPage();
        await peer.goto(page.url());
        await button(page, `Open menu · ${table}`).click();
        await button(page, 'Quick add Burger').click();
        await reviewOrder(page);
        const writes = await loseWriteReplies(page, loss);
        await button(page, `${action} Burger`).click();
        const retry = button(
            page,
            action === 'Remove' ? 'Retry removal' : 'Retry edit',
        );
        await expect(retry).toBeVisible();
        await correctGuests(peer, table, '3', '4');
        const view = page.waitForResponse('**/orders');
        await refreshFloor(page);
        expect((await (await view).json()).guests).toBe(4);
        await expect(retry).toBeEnabled();
        await expect(
            page.getByRole('button', { name: /Send to preparation/ }),
        ).toHaveCount(0);
        expect(writes).toHaveLength(3);
        if (action === 'Remove') {
            await retry.click();
            await expect(retry).toHaveAccessibleDescription('Hold to confirm');
            expect(writes).toHaveLength(3);
            await retry.press('Enter');
            await retry.press('Enter');
        } else await retry.click();
        await expect(button(page, 'Back to menu')).toBeEnabled();
        const result = action === 'Remove' ? 'Unsent · 0' : '2 × Burger';
        await expect(page.getByText(result)).toBeVisible();
        await expect(page.getByLabel('Table details')).toContainText(
            '4 guests',
        );
        expect(writes.map((request) => request.postDataJSON())).toEqual(
            Array(4).fill(writes[0].postDataJSON()),
        );
        await button(peer, `Open menu · ${table}`).click();
        await reviewOrder(peer);
        await expect(peer.getByText(result)).toBeVisible();
    });
}

test('a waiter without bill details recovers the send receipt and routing warning after a refresh', async ({
    page,
    context,
    browser,
    baseURL,
}) => {
    const owner = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    const kitchen = (active: boolean) =>
        sql(`UPDATE work_areas SET effective=json_set(effective,'$.active',json('${active}'))
            WHERE json_extract(effective,'$.name')='Kitchen' AND branch_id IN
            (SELECT id FROM branches WHERE restaurant_id=(SELECT id FROM teams WHERE slug='casa-cobre'))`);
    addServiceTable('Cedar');
    try {
        await signIn(owner, '/login?dashboard=1', 'terminal@example.test');
        await grantServiceRole(
            owner,
            'Alma Vidal',
            {
                permissions: [
                    'View floor',
                    'Open bill',
                    'Take orders',
                    'Update guest count',
                ],
            },
            'Order entry',
        );
        kitchen(false);
        await signIn(page, '/service-login', 'alma-vidal@example.test');
        await page.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
        await openBill(page, 'Cedar', '2');
        await button(page, 'Open menu · Cedar').click();
        await button(page, 'Quick add Burger').click();
        await reviewOrder(page);
        const peer = await context.newPage();
        await peer.goto(page.url());
        const writes = await loseWriteReplies(page, 'after');
        await hold(page, 'Send to preparation · 120.00');
        const retry = button(page, 'Retry send');
        await expect(retry).toBeEnabled();
        await correctGuests(peer, 'Cedar', '3', '4');
        const view = page.waitForResponse('**/orders');
        await refreshFloor(page);
        const bill = await (await view).json();
        expect(bill).toMatchObject({ guests: 4, draft: [] });
        expect(bill.rounds).toBeUndefined();
        await expect(retry).toBeEnabled();
        expect(writes).toHaveLength(3);
        await hold(page, 'Retry send');
        await expect(page.getByText(/Round 1 was already sent/)).toContainText(
            'Kitchen is inactive. Sent Burger to General preparation.',
        );
        expect(writes.map((write) => write.postDataJSON())).toEqual(
            Array(4).fill(writes[0].postDataJSON()),
        );
        await signIn(owner, '/service-login', 'terminal@example.test');
        await owner.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
        await button(owner, 'View bill details · Cedar').click();
        await expect(owner.getByText('1 × Burger')).toHaveCount(1);
        await expect(owner.getByText('MXN 120.00')).toBeVisible();
    } finally {
        kitchen(true);
        almaRoles().revoke('Order entry');
        await owner.close();
    }
});

test('a vanished removal cannot hide a conflict on the next line', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Birch');
    await button(page, 'Open menu · Birch').click();
    await button(page, 'Quick add Burger').click();
    await button(page, 'Quick add Water').click();
    await reviewOrder(page);
    const peer = await context.newPage();
    await peer.goto(page.url());
    await button(peer, 'Open menu · Birch').click();
    await reviewOrder(peer);
    await button(peer, 'Increase Burger').click();
    await expect(peer.getByText('2 × Burger')).toBeVisible();
    await button(page, 'Remove Burger').click();
    await expect(
        page.getByText('Burger changed on another device'),
    ).toBeVisible();
    await button(peer, 'Remove Burger').click();
    await expect(peer.getByText('Unsent · 1')).toBeVisible();
    await button(page, 'Remove 2 × Burger').click({ delay: 1300 });
    await expect(
        page.getByText(/removed or sent on another device/),
    ).toBeVisible();

    await button(peer, 'Increase Water').click();
    await expect(peer.getByText('2 × Water')).toBeVisible();
    await button(page, 'Remove Water').click();
    await expect(
        page.getByText('Water changed on another device'),
    ).toBeVisible();
    await expect(page.getByText('Saved: 2 · No note')).toBeVisible();
    await expect(page.getByText('Proposed: Remove item')).toBeVisible();
    await button(peer, 'Increase Water').click();
    await expect(peer.getByText('3 × Water')).toBeVisible();
    const remove = button(page, 'Remove 2 × Water');
    await expect(remove).toBeEnabled();
    const box = (await remove.boundingBox())!;
    const now = Date.now();
    await page.clock.install({ time: now });
    await page.clock.pauseAt(now + 1000);
    await remove.click({ delay: 1300 });
    await expect(page.getByText('Saved: 3 · No note')).toBeVisible();
    await page.clock.runFor(179);
    await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
    await page.clock.runFor(321);
    await button(page, 'Keep saved').click();
    await expect(page.getByText('3 × Water')).toBeVisible();
    await expect(page.getByText('Unsent · 1')).toBeVisible();
});

async function sendFirstRound(tab: Page, table: string) {
    await button(tab, `Open menu · ${table}`).click();
    await button(tab, 'Quick add Burger').click();
    await reviewOrder(tab);
    await hold(tab, 'Send to preparation · 120.00');
    await expect(tab.getByText('MXN 120.00')).toBeVisible();
}

async function requestPayment(tab: Page) {
    await button(tab, 'Guest requested bill').click();
    await hold(tab, 'Confirm bill request');
    await expect(button(tab, 'Resume ordering')).toBeEnabled();
}

for (const [action, table] of [
    ['Guest requested bill', 'Coral Reef'],
    ['Cancel bill', 'Coral Bay'],
]) {
    test(`an interrupted ${action} review still requires acknowledging a new line`, async ({
        page,
        context,
    }) => {
        await startOwnerVisit(page, table);
        if (action === 'Guest requested bill')
            await sendFirstRound(page, table);
        else {
            await button(page, `Open menu · ${table}`).click();
            await reviewOrder(page);
        }
        const peer = await context.newPage();
        await peer.goto(page.url());
        await button(peer, `Open menu · ${table}`).click();
        await button(peer, 'Quick add Water').click();
        await reviewOrder(peer);
        await expect(peer.getByText('1 × Water')).toBeVisible();
        const release = Promise.withResolvers<void>();
        await page.route(
            '**/orders',
            async (route) => {
                const response = await route.fetch();
                await release.promise;
                await route.fulfill({ response });
            },
            { times: 1 },
        );
        await Promise.all([
            page.waitForRequest('**/orders'),
            button(page, action).click(),
        ]);
        try {
            await refreshFloor(page);
            await expect(page.getByText('1 × Water')).toBeVisible();
        } finally {
            release.resolve();
        }
        const send = button(page, 'Send to preparation · 10.00');
        await expect(send).toHaveCount(0);
        await button(page, 'Review changes').click();
        await expect(send).toBeEnabled();
    });
}

test('reloading a failed payment review requires acknowledging the latest note at the same total', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Bellflower');
    await sendFirstRound(page, 'Bellflower');
    await button(page, 'Guest requested bill').click();
    const peer = await context.newPage();
    await peer.goto(page.url());
    await button(peer, 'Open menu · Bellflower').click();
    await button(peer, 'Quick add Water').click();
    await reviewOrder(peer);
    async function editNote(value: string) {
        await button(peer, 'Edit Water').click();
        await peer.getByLabel('Note (optional)').fill(value);
        await button(peer, 'Done · 10.00').click();
        await expect(peer.getByText(value, { exact: true })).toBeVisible();
    }
    await editNote('No ice');
    await hold(page, 'Confirm bill request');
    await expect(page.getByText('No ice', { exact: true })).toBeVisible();
    const review = button(page, 'Review changes');
    await page.route(
        '**/orders',
        (route) => {
            expect(route.request().postDataJSON().action).toBe('view');
            return route.fulfill({ status: 503 });
        },
        { times: 1 },
    );
    await review.click();
    await expect(button(page, 'Reload bill')).toBeEnabled();
    await editNote('With lime');
    await button(page, 'Reload bill').click();
    await expect(page.getByText('With lime', { exact: true })).toBeVisible();
    await expect(page.getByText('MXN 120.00')).toBeVisible();
    const send = button(page, 'Send to preparation · 10.00');
    await expect(send).toHaveCount(0);
    await review.click();
    await expect(send).toBeEnabled();
});

test('returning to the original guest count across polls cannot restore a cancellation reason or confirmation', async ({
    page,
    context,
}) => {
    await page.clock.install();
    await startOwnerVisit(page, 'Laurel');
    const peer = await context.newPage();
    await peer.goto(page.url());
    const confirm = await reviewCancellation(page, 'Laurel');
    const other = page.getByLabel('Other', { exact: true });
    const note = page.getByLabel('Note (required)');
    await other.check();
    await note.fill('Moved outside');
    await confirm.press('Enter');
    await expect(confirm).toHaveAccessibleDescription('Press again to confirm');
    const ticket = page.getByRole('complementary');
    await expect(ticket).toContainText('2 guests');
    for (const count of ['7', '2']) {
        await correctGuests(peer, 'Laurel', count);
        await page.clock.fastForward(15000);
        await expect(ticket).toContainText(`${count} guests`);
        await expect(ticket).toContainText('This bill changed');
        await expect(confirm).toHaveCount(0);
    }
    await button(page, 'Review changes').click();
    await button(page, 'Cancel bill').click();
    await expect(other).not.toBeChecked();
    await expect(confirm).toBeDisabled();
    await other.check();
    await expect(note).toHaveValue('');
    await note.fill('Moved upstairs');
    await expect(confirm).toBeEnabled();
    await confirm.press('Enter');
    await expect(confirm).toHaveAccessibleDescription('Press again to confirm');
    await confirm.press('Enter');
    await expect(page.getByText(/cancelled · Table Laurel/)).toBeVisible();
});

test('a rejected cancellation after a free round requires another review for newly added items', async ({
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
    } finally {
        sql(
            `UPDATE products SET published=NULL WHERE name='Bread' AND restaurant_id=(SELECT id FROM teams WHERE slug='casa-cobre')`,
        );
    }
    await confirm.press('Enter');
    await confirm.press('Enter');
    const review = button(page, 'Review changes');
    await expect(review).toBeEnabled();
    await expect(page.getByText('1 × Bread')).toBeVisible();
    await button(peer, 'Back to menu').click();
    await button(peer, 'Quick add Water').click();
    await reviewOrder(peer);
    await expect(peer.getByText('1 × Water')).toBeVisible();
    await review.click();
    await expect(page.getByText('1 × Water')).toBeVisible();
    const send = button(page, 'Send to preparation · 10.00');
    await expect(send).toHaveCount(0);
    await review.click();
    await expect(send).toBeEnabled();
});

test('a removal press stays with its Water note when a preceding duplicate disappears', async ({
    page,
    context,
}) => {
    await page.clock.install();
    await startOwnerVisit(page, 'Magnolia');
    await button(page, 'Open menu · Magnolia').click();
    for (const note of ['No ice', 'With lime', 'Extra ice']) {
        await page.getByRole('button', { name: /Drinks .*Water/ }).click();
        await page.getByLabel('Note (optional)').fill(note);
        await button(page, 'Add to unsent · 10.00').click();
    }
    await reviewOrder(page);
    const peer = await context.newPage();
    await peer.goto(page.url());
    await button(peer, 'Open menu · Magnolia').click();
    await reviewOrder(peer);
    const remove = button(page, 'Remove Water');
    const pressed = await remove.nth(1).elementHandle();
    await remove.nth(1).hover();
    await page.mouse.down();
    await button(peer, 'Remove Water').first().click();
    await expect(peer.getByText('No ice', { exact: true })).toHaveCount(0);
    await returnToTables(peer);
    await correctGuests(peer, 'Magnolia', '3', '4');
    await page.clock.fastForward(15000);
    await expect(remove).toHaveCount(2);
    await expect(remove.last()).toBeEnabled();
    const actions: string[] = [];
    page.on('request', (r) => {
        if (r.url().endsWith('/orders')) actions.push(r.postDataJSON().action);
    });
    await page.mouse.up();
    await button(page, 'Refresh bill').click();
    await expect(page.getByText('With lime', { exact: true })).toBeVisible();
    await expect(page.getByText('Extra ice', { exact: true })).toBeVisible();
    expect(actions).toEqual(['view']);
    // The pressed control should move with its line, not become Extra ice.
    expect(
        await remove.first().evaluate((el, old) => el === old, pressed),
    ).toBe(true);
});

test('an interrupted Space cannot arm cancellation on release', async ({
    page,
}) => {
    await startOwnerVisit(page, 'Garnet');
    const confirm = await reviewCancellation(page, 'Garnet');
    await confirm.focus();
    await page.keyboard.down('Space');
    await page.keyboard.press('Escape');
    await page.keyboard.up('Space');
    await expect(confirm).toHaveAccessibleDescription('Hold to confirm');
    await confirm.press('Enter');
    await expect(confirm).toHaveAccessibleDescription('Press again to confirm');
    await confirm.press('Space');
    await expect(button(page, 'Open bill · Garnet')).toBeVisible();
});

test('choosing Other reveals the required note below a long cancellation review', async ({
    page,
}) => {
    await page.setViewportSize({ width: 375, height: 667 });
    await startOwnerVisit(page, 'Sapphire');
    await button(page, 'Open menu · Sapphire').click();
    for (let i = 0; i < 10; i++) await button(page, 'Quick add Water').click();
    await reviewOrder(page);
    await button(page, 'Cancel bill').click();
    await page.getByLabel('Other', { exact: true }).check();
    const note = page.getByLabel('Note (required)');
    await expect(note).toBeInViewport({ ratio: 1 });
    const confirm = button(page, 'Discard items and cancel bill');
    await expect(confirm).toBeDisabled();
    await note.fill('Duplicate visit');
    await expect(confirm).toBeEnabled();
    const title = page.getByRole('heading', { name: 'Cancel bill?' });
    await title.scrollIntoViewIfNeeded();
    await expect(note).not.toBeInViewport();
    await Promise.all([page.waitForResponse('**/orders'), refreshFloor(page)]);
    await expect(confirm).toBeEnabled();
    await expect(title).toBeInViewport();
    await expect(note).not.toBeInViewport();
    await confirm.focus();
    await page.keyboard.down('Space');
    await note.evaluate((input: HTMLInputElement) => {
        input.setRangeText('!', input.value.length, input.value.length);
        input.dispatchEvent(new InputEvent('input', { bubbles: true }));
    });
    await page.keyboard.up('Space');
    await expect(confirm).toHaveAccessibleDescription('Hold to confirm');
    // Independent assistive clicks do not need a preceding key or pointer event.
    await confirm.evaluate((button: HTMLButtonElement) => button.click());
    await expect(confirm).toHaveAccessibleDescription('Press again to confirm');
    await confirm.evaluate((button: HTMLButtonElement) => button.click());
    await expect(button(page, 'Open bill · Sapphire')).toBeVisible();
});

test.describe('A replacement action requires a fresh gesture', () => {
    test.use({
        hasTouch: true,
        reducedMotion: 'reduce',
        viewport: { width: 375, height: 812 },
    });

    for (const [source, table] of [
        ['this tab', 'Poppy'],
        ['another tab', 'Foxtail'],
    ]) {
        test(`removal protects the next item added in ${source} at the same position for exactly 500 ms`, async ({
            page,
            context,
        }) => {
            await startOwnerVisit(page, table);
            await button(page, `Open menu · ${table}`).click();
            await button(page, 'Quick add Burger').tap();
            if (source === 'this tab')
                await button(page, 'Quick add Water').tap();
            else {
                const peer = await context.newPage();
                await peer.goto(page.url());
                await button(peer, `Open menu · ${table}`).tap();
                await button(peer, 'Quick add Water').tap();
                await expect(
                    button(peer, 'Review order · 130.00'),
                ).toBeVisible();
            }
            await reviewOrder(page);
            const first = button(page, 'Remove Burger');
            const second = button(page, 'Remove Water');
            await expect(first).toBeEnabled();
            await expect(second).toHaveCount(source === 'this tab' ? 1 : 0);
            const box = (await first.boundingBox())!;
            const tap = () =>
                page.touchscreen.tap(
                    box.x + box.width / 2,
                    box.y + box.height / 2,
                );
            const now = Date.now();
            await page.clock.install({ time: now });
            await page.clock.pauseAt(now + 1000);
            await tap();
            await expect(first).toHaveCount(0);
            expect(await second.boundingBox()).toEqual(box);
            await page.clock.runFor(180);
            await tap();
            await page.clock.runFor(319);
            await expect(second).toBeDisabled();
            await page.clock.runFor(1);
            await expect(second).toBeEnabled();
            await tap();
            await expect(page.getByText('Unsent · 0')).toBeVisible();
        });
    }

    test('removing the last row protects the item scrolled under the same tap', async ({
        page,
    }) => {
        await startOwnerVisit(page, 'Redwood');
        await button(page, 'Open menu · Redwood').click();
        for (let i = 0; i < 10; i++)
            await button(page, 'Quick add Water').click();
        await button(page, 'Quick add Burger').click();
        await reviewOrder(page);
        const last = button(page, 'Remove Burger');
        await last.evaluate((el) => el.scrollIntoView({ block: 'end' }));
        const box = (await last.boundingBox())!;
        const point = { x: box.x + box.width / 2, y: box.y + 10 };
        const tap = () => page.touchscreen.tap(point.x, point.y);
        const removals: Request[] = [];
        page.on('request', (request) => {
            if (
                request.url().endsWith('/orders') &&
                request.postDataJSON().action === 'remove'
            )
                removals.push(request);
        });
        const now = Date.now();
        await page.clock.install({ time: now });
        await page.clock.pauseAt(now + 1000);
        await tap();
        await expect(last).toHaveCount(0);
        const water = button(page, 'Remove Water').last();
        const replacement = (await water.boundingBox())!;
        expect(point.y).toBeGreaterThan(replacement.y);
        expect(point.y).toBeLessThan(replacement.y + replacement.height);
        await page.clock.runFor(180);
        await tap();
        await page.clock.runFor(319);
        expect(removals).toHaveLength(1);
        await expect(water).toBeDisabled();
        await expect(button(page, 'Remove Water')).toHaveCount(10);
        await page.clock.runFor(1);
        await expect(water).toBeEnabled();
        await tap();
        await expect(button(page, 'Remove Water')).toHaveCount(9);
    });

    test('a new search result cannot inherit a Quick add tap', async ({
        page,
    }) => {
        await startOwnerVisit(page, 'Lantana');
        await button(page, 'Open menu · Lantana').click();
        const search = page.getByLabel('Search menu');
        const first = button(page, 'Quick add Burger');
        const second = button(page, 'Quick add Water');
        await search.fill('Burger');
        await expect(first).toBeEnabled();
        await expect(second).toHaveCount(0);
        const box = (await first.boundingBox())!;
        const now = Date.now();
        await page.clock.install({ time: now });
        await page.clock.pauseAt(now + 1000);
        const adds: Request[] = [];
        page.on('request', (request) => {
            if (
                request.url().endsWith('/orders') &&
                request.postDataJSON().action === 'add'
            )
                adds.push(request);
        });
        await search.fill('Water');
        await expect(search).toBeFocused();
        expect(await second.boundingBox()).toEqual(box);
        await page.clock.runFor(80);
        await search.fill('Waterx');
        await expect(second).toHaveCount(0);
        await search.fill('Water');
        await page.clock.runFor(100);
        await page.touchscreen.tap(
            box.x + box.width / 2,
            box.y + box.height / 2,
        );
        await page.clock.runFor(319);
        expect(adds).toHaveLength(0);
        await expect(second).toBeDisabled();
        await page.clock.runFor(1);
        await expect(second).toBeEnabled();
        await second.tap();
        await expect(button(page, 'Review order · 10.00')).toBeVisible();
        expect(adds).toHaveLength(1);
    });

    test('a removal press cannot follow a newer version of the row through a refresh', async ({
        page,
        context,
    }) => {
        await page.clock.install();
        await startOwnerVisit(page, 'Glacier');
        await button(page, 'Open menu · Glacier').click();
        await button(page, 'Quick add Water').click();
        await reviewOrder(page);
        const peer = await context.newPage();
        await peer.goto(page.url());
        await button(peer, 'Open menu · Glacier').click();
        await reviewOrder(peer);
        const remove = button(page, 'Remove Water');
        await remove.hover();
        await page.mouse.down();
        await button(peer, 'Increase Water').click();
        await expect(peer.getByText('2 × Water')).toBeVisible();
        await returnToTables(peer);
        await correctGuests(peer, 'Glacier', '3', '4');
        const actions: string[] = [];
        page.on('request', (r) => {
            if (r.url().endsWith('/orders'))
                actions.push(r.postDataJSON().action);
        });
        await page.clock.fastForward(15000);
        await expect(page.getByText('2 × Water')).toBeVisible();
        await expect(remove).toBeEnabled();
        await page.mouse.up();
        await button(page, 'Refresh bill').click();
        await expect(page.getByText('2 × Water')).toBeVisible();
        expect(actions).toEqual(['view', 'view']);
    });

    test('an Add press owns the original input even when the quantity changes back', async ({
        page,
    }) => {
        await startOwnerVisit(page, 'Cobalt');
        await button(page, 'Open menu · Cobalt').click();
        await page.getByRole('button', { name: /Food Burger/ }).click();
        const add = button(page, 'Add to unsent · 120.00');
        await expect(add).toBeEnabled();
        await add.hover();
        await page.mouse.down();
        await button(page, 'Increase quantity').press('Enter');
        await expect(button(page, 'Add to unsent · 240.00')).toBeEnabled();
        await button(page, 'Decrease quantity').press('Enter');
        await expect(add).toBeEnabled();
        await page.mouse.up();
        await expect(add).toBeEnabled();
        await button(page, 'Increase quantity').tap();
        await button(page, 'Add to unsent · 240.00').tap();
        await reviewOrder(page);
        await expect(page.getByText('Unsent · 1')).toBeVisible();
        await expect(page.getByText('2 × Burger')).toBeVisible();
    });

    test('a visible offer replacement interrupts Add without delaying quantity changes', async ({
        page,
        context,
    }) => {
        await startOwnerVisit(page, 'Driftwood');
        const peer = await context.newPage();
        await peer.goto(page.url());
        await button(page, 'Open menu · Driftwood').click();
        await page.getByRole('button', { name: /Food Burger/ }).click();
        await expect(button(page, 'Add to unsent · 120.00')).toBeEnabled();
        await correctGuests(peer, 'Driftwood', '3', '4');
        const now = Date.now();
        await page.clock.install({ time: now });
        await page.clock.pauseAt(now + 1000);
        await page.route(
            '**/orders',
            async (route) => {
                const response = await route.fetch();
                const json = await response.json();
                json.menu.find(
                    (item: { name: string }) => item.name === 'Burger',
                ).price = '135.00';
                await route.fulfill({ response, json });
            },
            { times: 1 },
        );
        await refreshFloor(page);
        const add = button(page, 'Add to unsent · 135.00');
        await expect(add).toBeVisible();
        await page.clock.runFor(499);
        await expect(add).toBeDisabled();
        await page.clock.runFor(1);
        await expect(add).toBeEnabled();
        await button(page, 'Increase quantity').tap();
        await expect(button(page, 'Add to unsent · 270.00')).toBeEnabled();
    });

    test('two taps on a shared terminal cannot resume a newer bill request at the same total', async ({
        page,
        browser,
        baseURL,
    }) => {
        const peer = await browser.newPage({
            baseURL,
            ignoreHTTPSErrors: true,
        });
        await openService(page, peer);
        await startOwnerVisit(peer, 'Topaz');
        await sendFirstRound(peer, 'Topaz');
        await requestPayment(peer);
        await unlock(page, 'Inés Luna', '731905');
        await button(page, 'View bill details · Topaz').click();
        const resume = button(page, 'Resume ordering');
        await expect(resume).toBeEnabled();
        const now = Date.now();
        await page.clock.install({ time: now });
        await page.clock.pauseAt(now + 1000);
        await button(peer, 'Resume ordering').click();
        await reviewOrder(peer);
        await requestPayment(peer);
        const requests: Request[] = [];
        page.on('request', (r) => {
            if (r.url().endsWith('/orders')) requests.push(r);
        });
        const box = (await resume.boundingBox())!;
        const tap = () =>
            page.touchscreen.tap(box.x + box.width / 2, box.y + box.height / 2);
        await tap();
        await expect(page.getByText(/This bill changed/)).toBeVisible();
        await page.clock.runFor(180);
        await tap();
        await page.clock.runFor(319);
        const review = button(page, 'Review changes');
        await expect(review).toBeDisabled();
        await page.clock.runFor(1);
        await expect(review).toBeEnabled();
        await expect(page.getByText('MXN 120.00')).toBeVisible();
        expect(requests).toHaveLength(1);
        await peer.reload();
        await expect(button(peer, 'View bill details · Topaz')).toBeVisible();
        await review.tap();
        await expect(resume).toBeDisabled();
        await page.clock.runFor(500);
        await resume.tap();
        await expect(page.getByLabel('Search menu')).toBeVisible();
        expect(requests.map((r) => r.postDataJSON().action)).toEqual([
            'resume-ordering',
            'view',
            'resume-ordering',
        ]);
        expect(requests[2].postDataJSON().review).not.toBe(
            requests[0].postDataJSON().review,
        );
        await peer.close();
    });

    test('a poll that replaces a paused bill request invalidates a pending Resume at the same total', async ({
        page,
        context,
    }) => {
        await page.clock.install();
        await startOwnerVisit(page, 'Ruby');
        await sendFirstRound(page, 'Ruby');
        await requestPayment(page);
        const peer = await context.newPage();
        await peer.goto(page.url());
        await button(peer, 'View bill details · Ruby').click();
        const writes = await loseWriteReplies(page, 'before');
        const resume = button(page, 'Resume ordering');
        await resume.tap();
        await expect(button(page, 'Retry resume')).toBeEnabled();
        await button(peer, 'Resume ordering').click();
        await reviewOrder(peer);
        await requestPayment(peer);

        const check = page.waitForResponse('**/orders');
        await page.clock.fastForward(15000);
        expect((await (await check).json()).awaitingPayment).toBe(true);
        const review = button(page, 'Review changes');
        await expect(review).toBeEnabled();
        await expect(button(page, 'Retry resume')).toHaveCount(0);
        await expect(resume).toHaveCount(0);
        await expect(page.getByText('MXN 120.00')).toBeVisible();
        await review.tap();
        await expect(resume).toBeEnabled();
        expect(writes).toHaveLength(3);
        await resume.tap();
        await expect(page.getByLabel('Search menu')).toBeVisible();
        expect(writes[3].postDataJSON().review).not.toBe(
            writes[0].postDataJSON().review,
        );
    });

    for (const [loss, table] of [
        ['before', 'Orchid'],
        ['after', 'Marigold'],
    ] as const) {
        test(`reloading a bill after losing discard replies ${loss} commit cannot discard again`, async ({
            page,
            context,
        }) => {
            await startOwnerVisit(page, table);
            await sendFirstRound(page, table);
            const peer = await context.newPage();
            await peer.goto(page.url());
            await button(page, 'Back to menu').click();
            await button(page, 'Quick add Water').click();
            await reviewOrder(page);
            await button(page, 'Guest requested bill').click();
            const writes = await loseWriteReplies(page, loss);
            const discard = button(page, 'Discard unsent items');
            await expect(discard).toBeEnabled();
            await discard.press('Enter');
            await discard.press('Enter');
            const recovery = page.getByRole('alert').getByRole('button');
            await expect(recovery).toHaveAccessibleName('Retry discard');
            await expect(recovery).toBeEnabled();
            await correctGuests(peer, table, '3', '4');
            await page.route(
                '**/orders',
                (route) => route.fulfill({ status: 503 }),
                { times: 1 },
            );
            await refreshFloor(page);
            await expect(
                page.getByText('Could not load the bill.'),
            ).toBeVisible();
            await expect(recovery).toHaveAccessibleName('Reload bill');
            await expect(recovery).toBeEnabled();
            const now = Date.now();
            await page.clock.install({ time: now });
            await page.clock.pauseAt(now + 1000);
            const box = (await recovery.boundingBox())!;
            const tap = () =>
                page.touchscreen.tap(
                    box.x + box.width / 2,
                    box.y + box.height / 2,
                );
            const reload = page.waitForResponse('**/orders');
            await tap();
            expect((await (await reload).json()).guests).toBe(4);
            await expect(
                page.getByText('Could not load the bill.'),
            ).toBeHidden();
            const retry = button(page, 'Retry discard');
            if (loss === 'after') {
                await expect(page.getByText(/This bill changed/)).toBeVisible();
                await expect(recovery).toHaveCount(0);
                await page.clock.runFor(500);
                await button(page, 'Review changes').tap();
                await expect(page.getByText('Unsent · 0')).toBeVisible();
                await expect(button(page, 'Confirm bill request')).toHaveCount(
                    0,
                );
            } else {
                await page.clock.runFor(179);
                await tap();
                await expect(retry).toBeDisabled();
                await page.clock.runFor(321);
                await retry.tap();
                await expect(retry).toHaveAccessibleDescription(
                    'Hold to confirm',
                );
            }
            expect(writes).toHaveLength(3);
            await page.clock.resume();
            await button(peer, `Open menu · ${table}`).click();
            await reviewOrder(peer);
            await expect(
                peer.getByText(loss === 'before' ? '1 × Water' : 'Unsent · 0'),
            ).toBeVisible();
            if (loss === 'before') {
                await retry.press('Enter');
                await expect(retry).toHaveAccessibleDescription(
                    'Press again to confirm',
                );
                await retry.press('Enter');
                await expect(
                    page.getByText('Review the confirmed total'),
                ).toBeVisible();
                expect(writes[3].postDataJSON()).toEqual(
                    writes[0].postDataJSON(),
                );
            }
            await expect(page.getByText('MXN 120.00')).toBeVisible();
        });
    }

    test('a repeated conflict reveals the new quantity and requires a new removal hold', async ({
        page,
        context,
    }) => {
        await startOwnerVisit(page, 'Opal');
        await button(page, 'Open menu · Opal').click();
        await button(page, 'Quick add Water').click();
        await reviewOrder(page);
        const peer = await context.newPage();
        await peer.goto(page.url());
        await button(peer, 'Open menu · Opal').click();
        await reviewOrder(peer);
        await button(peer, 'Edit Water').click();
        await button(peer, 'Add note').click();
        await peer
            .getByLabel('Note (optional)')
            .fill('WITHOUT LIME. '.repeat(71));
        await button(peer, 'Increase quantity').click();
        await button(peer, 'Done · 20.00').click();
        await button(page, 'Remove Water').click();
        await expect(page.getByText(/^Saved: 2/)).toBeVisible();
        await button(peer, 'Increase Water').click();
        await expect(peer.getByText('3 × Water')).toBeVisible();
        const choice = button(page, 'Remove 2 × Water');
        await choice.scrollIntoViewIfNeeded();
        await expect(
            page.getByText(/Water changed on another device/),
        ).not.toBeInViewport();
        await choice.click({ delay: 1300 });
        await expect(page.getByText(/^Saved: 3/)).toBeVisible();
        await expect(
            page.getByText(/Water changed on another device/),
        ).toBeInViewport({ ratio: 1 });
        await expect(
            page.getByRole('heading', {
                name: 'Water changed on another device',
            }),
        ).toBeFocused();
        const remove = button(page, 'Remove 3 × Water');
        await expect(remove).toBeDisabled();
        await remove.tap();
        await expect(remove).toHaveAccessibleDescription('Hold to confirm');
        await remove.click({ delay: 1300 });
        await expect(page.getByText('Unsent · 0')).toBeVisible();
        await button(peer, 'Refresh bill').click();
        await expect(peer.getByText('Unsent · 0')).toBeVisible();
    });
});

for (const [action, table, total] of [
    ['Send to preparation · 10.00', 'Dahlia', '130.00'],
    ['Discard unsent items', 'Ivy', '120.00'],
]) {
    test(`retrying ${action} during a bill request returns to total review without confirming`, async ({
        page,
    }) => {
        await startOwnerVisit(page, table);
        await sendFirstRound(page, table);
        await button(page, 'Back to menu').click();
        await button(page, 'Quick add Water').click();
        await reviewOrder(page);
        await button(page, 'Guest requested bill').click();
        await expect(page.getByText('You have unsent items')).toBeVisible();
        const writes = await loseWriteReplies(page, 'before');
        const resolve = button(page, action);
        await expect(resolve).toBeEnabled();
        await resolve.press('Enter');
        await resolve.press('Enter');
        const retry = button(
            page,
            action.startsWith('Send') ? 'Retry send' : 'Retry discard',
        );
        await expect(retry).toBeEnabled();
        await retry.press('Enter');
        await retry.press('Enter');
        await expect(button(page, 'Confirm bill request')).toBeEnabled();
        await expect(page.getByText(`MXN ${total}`)).toBeVisible();
        expect(writes.map((write) => write.postDataJSON())).toEqual(
            Array(4).fill(writes[0].postDataJSON()),
        );
        await hold(page, 'Confirm bill request');
        await expect(button(page, 'Resume ordering')).toBeEnabled();
    });
}

test('a long ticket reveals each send result without moving on a poll', async ({
    page,
    context,
}) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await page.clock.install();
    await startOwnerVisit(page, 'Tulip');
    await button(page, 'Open menu · Tulip').click();
    await button(page, 'Quick add Burger').click();
    for (let i = 0; i < 9; i++) await button(page, 'Quick add Water').click();
    await reviewOrder(page);
    const peer = await context.newPage();
    await peer.goto(page.url());
    await button(peer, 'Open menu · Tulip').click();
    await reviewOrder(peer);
    const first = button(page, 'Edit Burger');
    const last = button(page, 'Edit Water').last();
    const send = 'Send to preparation · 210.00';
    const notice = page
        .getByRole('alert')
        .filter({ hasText: 'The round changed' });
    for (const [dish, note, price] of [
        ['Burger', 'No onion', '120.00'],
        ['Water', 'No ice', '10.00'],
    ]) {
        const opposite = dish === 'Burger' ? last : first;
        await opposite.scrollIntoViewIfNeeded();
        await expect(dish === 'Burger' ? first : last).not.toBeInViewport();
        await button(peer, `Edit ${dish}`).last().click();
        await peer.getByLabel('Note (optional)').fill(note);
        await button(peer, `Done · ${price}`).click();
        await hold(page, send);
        await expect(page.getByText(note, { exact: true })).toBeInViewport({
            ratio: 1,
        });
        await expect(notice).toBeInViewport({ ratio: 1 });
        await expect(button(page, send)).toBeEnabled();
    }
    const middle = button(page, 'Edit Water').nth(3);
    await middle.focus();
    await middle.evaluate((el) => el.scrollIntoView({ block: 'center' }));
    const position = await middle.boundingBox();
    await expect(notice).not.toBeInViewport();
    const poll = page.waitForResponse('**/bills');
    await page.clock.fastForward(15000);
    await (await poll).finished();
    await page.clock.runFor(50);
    await expect(middle).toBeFocused();
    expect(await middle.boundingBox()).toEqual(position);

    await button(peer, 'Remove Water').last().click();
    await expect(peer.getByText('Unsent · 9')).toBeVisible();
    await last.scrollIntoViewIfNeeded();
    await hold(page, send);
    await expect(page.getByText('Unsent · 9')).toBeInViewport({ ratio: 1 });
    await expect(notice).toBeInViewport({ ratio: 1 });
    await expect(page.getByText('No ice')).toHaveCount(0);
    await last.scrollIntoViewIfNeeded();
    await expect(notice).not.toBeInViewport();
    await hold(page, 'Send to preparation · 200.00');
    await expect(page.getByText('Round 1 sent.')).toBeInViewport({ ratio: 1 });
    await expect(page.getByText('MXN 200.00')).toBeVisible();
});

test('the total review and payment pause come into view even at the end of a long ticket', async ({
    page,
}) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await startOwnerVisit(page, 'Ivory');
    await button(page, 'Open menu · Ivory').click();
    for (let i = 0; i < 15; i++) await button(page, 'Quick add Water').click();
    await reviewOrder(page);
    await hold(page, 'Send to preparation · 150.00');
    await button(page, 'Back to menu').click();
    await button(page, 'Quick add Burger').click();
    await reviewOrder(page);
    await button(page, 'Guest requested bill').click();
    const last = page.getByText('1 × Water').last();
    const discard = button(page, 'Discard unsent items');
    await expect(discard).toBeEnabled();
    await last.scrollIntoViewIfNeeded();
    await expect(page.getByText('You have unsent items')).not.toBeInViewport();
    await discard.click({ delay: 1300 });
    await expect(page.getByText('Review the confirmed total')).toBeFocused();
    await expect(page.getByText(/Confirming pauses orders/)).toBeInViewport({
        ratio: 1,
    });
    await button(page, 'Back to order').click();
    await button(page, 'Back to menu').click();
    await button(page, 'Quick add Burger').click();
    await reviewOrder(page);
    await button(page, 'Guest requested bill').click();
    await expect(page.getByText('You have unsent items')).toBeVisible();
    await last.scrollIntoViewIfNeeded();
    await hold(page, 'Send to preparation · 120.00');
    await expect(page.getByText('Review the confirmed total')).toBeFocused();
    await expect(page.getByText('Round 2 sent.')).toBeInViewport({ ratio: 1 });
    await expect(page.getByText(/Confirming pauses orders/)).toBeInViewport({
        ratio: 1,
    });
    await last.scrollIntoViewIfNeeded();
    await hold(page, 'Confirm bill request');
    await expect(
        page.getByRole('heading', { name: 'Awaiting payment' }),
    ).toBeInViewport({ ratio: 1 });
    await expect(page.getByText('MXN 270.00')).toBeInViewport({ ratio: 1 });
});

for (const [target, table] of [
    ['ticket row', 'Quartz'],
    ['expanded note', 'Jasper'],
]) {
    test(`a passive bill check preserves the ${target} after one or two guest corrections`, async ({
        page,
        context,
    }) => {
        await page.setViewportSize({ width: 375, height: 812 });
        await page.clock.install();
        await startOwnerVisit(page, table);
        const peer = await context.newPage();
        await peer.goto(page.url());
        await button(page, `Open menu · ${table}`).click();
        const editing = target === 'expanded note';
        const row = button(page, 'Edit Burger');
        const note = page.getByLabel('Note (optional)');
        if (!editing) {
            for (let i = 0; i < 5; i++)
                await button(page, 'Quick add Water').click();
        }
        await button(page, 'Quick add Burger').click();
        await reviewOrder(page);
        if (editing) {
            await row.click();
            await button(page, 'Add note').click();
            const saved = page.waitForResponse('**/orders');
            await note.fill('No onions');
            await (await saved).finished();
            await expect(button(page, 'Done · 120.00')).toBeEnabled();
            await note.evaluate((el: HTMLTextAreaElement) =>
                el.setSelectionRange(3, 7),
            );
        } else {
            await row.focus();
            await row.evaluate((el) => el.scrollIntoView({ block: 'center' }));
        }
        const control = editing ? note : row;
        const position = await control.boundingBox();
        const requests: string[] = [];
        const release = Promise.withResolvers<void>();
        await page.route('**/orders', async (route) => {
            requests.push(route.request().postDataJSON().action);
            await release.promise;
            await route.continue();
        });
        await correctGuests(peer, table, '3');
        const poll = page.waitForResponse('**/bills');
        await page.clock.fastForward(15000);
        await (await poll).finished();
        await expect(control).toBeFocused();
        expect(await control.boundingBox()).toEqual(position);
        expect(requests).toEqual([]);
        await correctGuests(peer, table, '4', '5');
        try {
            await page.clock.fastForward(15000);
            await expect.poll(() => requests).toEqual(['view']);
            await expect(control).toBeVisible();
            await expect(control).toBeDisabled();
            expect(await control.boundingBox()).toEqual(position);
        } finally {
            release.resolve();
        }
        await expect(control).toBeVisible();
        await expect(control).toBeFocused();
        expect(await control.boundingBox()).toEqual(position);
        if (editing) {
            await expect(note).toHaveValue('No onions');
            await expect(note).toHaveJSProperty('selectionStart', 3);
            await expect(note).toHaveJSProperty('selectionEnd', 7);
        }
        expect(requests).toEqual(['view']);
    });
}

test('held Enter after Check again cannot submit the guest form', async ({
    page,
}) => {
    await startOwnerVisit(page, 'Jasper Cove');
    await button(page, 'Open menu · Jasper Cove').press('Shift+Enter');
    const guest = page.getByLabel('Guest count', { exact: true });
    await guest.fill('6');
    await page.route('**/bills', (route) => route.fulfill({ status: 503 }), {
        times: 1,
    });
    await refreshFloor(page);
    const check = button(page, 'Check again');
    await expect(check).toBeEnabled();
    await check.focus();
    await page.keyboard.down('Enter');
    await expect(guest).toBeFocused();
    await page.keyboard.down('Enter');
    await page.keyboard.up('Enter');
    await expect(button(page, 'Save')).toBeEnabled();
    await guest.press('Enter');
    await expect(page.getByRole('dialog')).toHaveCount(0);
});

test('abandoning Remove before a return does not restore destructive focus', async ({
    page,
}) => {
    await startOwnerVisit(page, 'Elmwood');
    await button(page, 'Open menu · Elmwood').click();
    await button(page, 'Quick add Water').click();
    await reviewOrder(page);
    const remove = button(page, 'Remove Water');
    await remove.focus();
    await page.getByText('Unsent · 1').click();
    await expect(remove).not.toBeFocused();
    await Promise.all([page.waitForResponse('**/orders'), refreshFloor(page)]);
    await expect(remove).toBeEnabled();
    await expect(remove).not.toBeFocused();
    await page.keyboard.press('Enter');
    await button(page, 'Refresh bill').click();
    await expect(remove).toBeEnabled();
});

async function moveWaterToFirstRow(page: Page, table: string) {
    await startOwnerVisit(page, table);
    await button(page, `Open menu · ${table}`).click();
    await button(page, 'Quick add Burger').click();
    await button(page, 'Quick add Water').click();
    await reviewOrder(page);
    const peer = await page.context().newPage();
    await peer.goto(page.url());
    await button(peer, `Open menu · ${table}`).click();
    await reviewOrder(peer);
    await button(peer, 'Remove Burger').click();
    await expect(button(peer, 'Remove Burger')).toHaveCount(0);
}

test('a slow return protects a replacement for 500 ms from reveal', async ({
    page,
}) => {
    await moveWaterToFirstRow(page, 'Fairview');
    const burger = button(page, 'Remove Burger');
    const water = button(page, 'Remove Water');
    const box = (await burger.boundingBox())!;
    const now = Date.now();
    await page.clock.install({ time: now });
    await page.clock.pauseAt(now + 1000);
    const release = Promise.withResolvers<void>();
    await page.route(
        '**/orders',
        async (route) => {
            await release.promise;
            await route.continue();
        },
        { times: 1 },
    );
    await Promise.all([page.waitForRequest('**/orders'), refreshFloor(page)]);
    await page.clock.runFor(750);
    await expect(burger).toBeVisible();
    await expect(burger).toBeDisabled();
    release.resolve();
    await expect(burger).toHaveCount(0);
    await expect(water).toBeVisible();
    expect(await water.boundingBox()).toEqual(box);
    const click = () =>
        page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
    await page.clock.runFor(499);
    await expect(water).toBeDisabled();
    await click();
    await page.clock.runFor(1);
    await expect(water).toBeEnabled();
    await click();
    await expect(page.getByText('Unsent · 0')).toBeVisible();
});

test('a visible empty ticket forgets the previous row before the next return', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Waterfall');
    await button(page, 'Open menu · Waterfall').click();
    await button(page, 'Quick add Burger').click();
    await reviewOrder(page);
    const peer = await context.newPage();
    await peer.goto(page.url());
    await button(peer, 'Open menu · Waterfall').click();
    await reviewOrder(peer);
    await button(peer, 'Remove Burger').click();
    await expect(peer.getByText('Unsent · 0')).toBeVisible();
    const now = Date.now();
    await page.clock.install({ time: now });
    await page.clock.pauseAt(now + 1000);
    await refreshFloor(page);
    await expect(page.getByText('Unsent · 0')).toBeVisible();
    await page.clock.runFor(500);
    await button(peer, 'Back to menu').click();
    await button(peer, 'Quick add Water').click();
    await reviewOrder(peer);
    await expect(button(peer, 'Remove Water')).toBeEnabled();
    await refreshFloor(page);
    const water = button(page, 'Remove Water');
    await expect(water).toBeVisible();
    expect(await water.isEnabled()).toBe(true);
});

test('navigation during a slow bill read takes precedence over removal focus', async ({
    page,
}) => {
    await moveWaterToFirstRow(page, 'Clover Ridge');
    const water = button(page, 'Remove Water');
    await water.focus();
    const release = Promise.withResolvers<void>();
    await page.route(
        '**/orders',
        async (route) => {
            await release.promise;
            await route.continue();
        },
        { times: 1 },
    );
    await Promise.all([page.waitForRequest('**/orders'), refreshFloor(page)]);
    const branch = page.getByRole('link', { name: 'Switch branch' });
    try {
        await page.getByRole('heading', { name: 'Inés Luna' }).click();
        await page.keyboard.press('Tab');
        await expect(branch).toBeFocused();
    } finally {
        release.resolve();
    }
    await expect(button(page, 'Remove Burger')).toHaveCount(0);
    await expect(water).toBeEnabled();
    await expect(branch).toBeFocused();
});

test('moving to the Service header cancels deferred removal focus', async ({
    page,
}) => {
    await moveWaterToFirstRow(page, 'Rosehill');
    const water = button(page, 'Remove Water');
    await water.focus();
    const now = Date.now();
    await page.clock.install({ time: now });
    await page.clock.pauseAt(now + 1000);
    await refreshFloor(page);
    await expect(button(page, 'Remove Burger')).toHaveCount(0);
    await expect(water).toBeDisabled();
    await page.getByRole('heading', { name: 'Inés Luna' }).click();
    await page.keyboard.press('Tab');
    const branch = page.getByRole('link', { name: 'Switch branch' });
    await expect(branch).toBeFocused();
    await page.clock.runFor(600);
    await expect(water).toBeEnabled();
    await expect(branch).toBeFocused();
});

test('a moved line recovers edit focus after its temporary guard expires', async ({
    page,
}) => {
    await moveWaterToFirstRow(page, 'Sycamore');
    const edit = button(page, 'Edit Water');
    await edit.focus();
    await refreshFloor(page);
    await expect(button(page, 'Remove Burger')).toHaveCount(0);
    await expect(edit).toBeFocused();
});

for (const [table, remaining, limit] of [
    ['Sandstone', 60000, 15000],
    ['Flagstone', 3200, 3200],
] as const) {
    test(`personal return keeps a read-only ticket until ${limit} ms`, async ({
        page,
    }) => {
        await startOwnerVisit(page, table);
        await button(page, `Open menu · ${table}`).click();
        await button(page, 'Quick add Water').click();
        await reviewOrder(page);
        const remove = button(page, 'Remove Water');
        await expect(remove).toBeEnabled();
        const now = Date.now();
        await page.clock.install({ time: now });
        await page.clock.pauseAt(now + 1000);
        const route = '**/service-auth/session';
        await page.route(
            route,
            (r) => r.fulfill({ json: { remaining_ms: remaining } }),
            { times: 1 },
        );
        await Promise.all([
            page.waitForResponse('**/orders'),
            refreshFloor(page),
        ]);
        await expect(remove).toBeEnabled();
        await page.clock.runFor(limit - 500);
        const release = Promise.withResolvers<void>();
        await page.route(
            route,
            async (r) => {
                await release.promise;
                await r.continue();
            },
            { times: 1 },
        );
        const writes: string[] = [];
        page.on('request', (r) => {
            if (r.url().endsWith('/orders'))
                writes.push(r.postDataJSON().action);
        });
        try {
            await Promise.all([page.waitForRequest(route), refreshFloor(page)]);
            await page.clock.runFor(499);
            await expect(remove).toBeVisible();
            await expect(remove).toBeDisabled();
            await expect(
                page.getByText('Updating…', { exact: true }),
            ).toBeVisible();
            await expect(page.getByText('Last known total')).toBeVisible();
            const box = (await remove.boundingBox())!;
            await page.mouse.click(box.x + 10, box.y + 10);
            await page.clock.runFor(1);
            await expect(page.getByText('Checking access…')).toBeVisible();
            await expect(remove).toBeHidden();
        } finally {
            release.resolve();
        }
        await expect(remove).toBeEnabled();
        await expect(remove).toBeVisible();
        expect(writes).toEqual(['view']);
    });
}

test('a failed returning bill stays read-only until Reload bill succeeds', async ({
    page,
}) => {
    await startOwnerVisit(page, 'Moonrise');
    await button(page, 'Open menu · Moonrise').click();
    await button(page, 'Quick add Water').click();
    await reviewOrder(page);
    const remove = button(page, 'Remove Water');
    await expect(remove).toBeEnabled();
    await page.route('**/orders', (r) => r.fulfill({ status: 503 }), {
        times: 1,
    });
    await refreshFloor(page);
    const reload = button(page, 'Reload bill');
    await expect(reload).toBeEnabled();
    await expect(remove).toBeVisible();
    await expect(remove).toBeDisabled();
    await reload.click();
    await expect(remove).toBeEnabled();
});

test('ticket recovery gates the guest draft until Reload bill succeeds', async ({
    page,
}) => {
    await startOwnerVisit(page, 'Hemlock');
    await button(page, 'Open menu · Hemlock').click();
    await reviewOrder(page);
    await page.getByLabel('Table details').click();
    await button(page, 'Update guest count').click();
    const guest = page.getByRole('spinbutton');
    await guest.fill('8');
    const release = Promise.withResolvers<void>();
    await page.route(
        '**/orders',
        async (route) => {
            await release.promise;
            await route.fulfill({ status: 503 });
        },
        { times: 1 },
    );
    await Promise.all([page.waitForRequest('**/orders'), refreshFloor(page)]);
    try {
        await expect(guest).toBeVisible();
        await expect(guest).not.toBeEditable();
        await expect(button(page, 'Save')).toBeDisabled();
    } finally {
        release.resolve();
    }
    await button(page, 'Reload bill').click();
    await expect(guest).toHaveValue('8');
    await button(page, 'Save').click();
    await expect(page.getByLabel('Table details')).toContainText('8 guests');
    await button(page, 'Cancel bill').click();
    await expect(page.getByLabel('Opened by mistake')).toBeVisible();
});

test('a hidden guest edit ignores Escape until both the session and floor are verified', async ({
    page,
}) => {
    await startOwnerVisit(page, 'Brass');
    await button(page, 'Open menu · Brass').press('Shift+Enter');
    const guest = page.getByRole('spinbutton', { name: 'Guest count' });
    await guest.fill('8');
    await expect(guest).toBeFocused();
    await page.clock.setFixedTime(Date.now() + 16000);
    const session = await holdFloorRead(
        page,
        () => refreshFloor(page),
        '**/service-auth/session',
    );
    await session.read();
    await expect(guest).toBeHidden();
    await page.keyboard.press('Escape');
    await session.deliver();
    await expect(guest).toBeFocused();
    await expect(guest).toHaveValue('8');
    await page.keyboard.press('Escape');
    await expect(guest).toHaveCount(0);
    await expect(
        page
            .getByRole('listitem')
            .filter({ has: button(page, 'Open menu · Brass') }),
    ).toContainText('2 guests');
});

test('a returning editor stays read-only until the floor confirms table reuse', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Lilac');
    await button(page, 'Open menu · Lilac').click();
    await button(page, 'Quick add Water').click();
    await reviewOrder(page);
    await button(page, 'Edit Water').click();
    const note = page.getByLabel('Note (optional)');
    await expect(note).toBeVisible();
    const peer = await context.newPage();
    await peer.goto(page.url());
    const actions: string[] = [];
    page.on('request', (request) => {
        if (request.url().endsWith('/orders'))
            actions.push(request.postDataJSON().action);
    });
    const session = page.waitForResponse(
        (r) =>
            r.request().method() === 'GET' &&
            r.url().endsWith('/service-auth/session'),
    );
    const floor = await holdFloorRead(page, async () => {
        await note.fill('Mint only');
        await refreshFloor(page);
    });
    await (await session).finished();
    await button(peer, 'Open menu · Lilac').click();
    await reviewOrder(peer);
    await button(peer, 'Cancel bill').click();
    await peer.getByLabel('Duplicate seating').check();
    const cancel = button(peer, 'Discard items and cancel bill');
    await expect(cancel).toBeEnabled();
    await cancel.press('Enter');
    await cancel.press('Enter');
    await openBill(peer, 'Lilac', '7');
    await expect(button(peer, 'Open menu · Lilac')).toBeVisible();
    await floor.read();
    await expect(note).toBeVisible();
    await expect(note).toBeDisabled();
    await floor.deliver();
    await expect(note).toHaveCount(0);
    expect(actions).toEqual([]);
    await button(page, 'Open menu · Lilac').click();
    await reviewOrder(page);
    await expect(page.getByText('Unsent · 0')).toBeVisible();
    await expect(page.getByText('Mint only')).toHaveCount(0);
});

test('only the latest return check can restore the menu search and selection', async ({
    page,
}) => {
    await startOwnerVisit(page, 'Summit');
    await button(page, 'Open menu · Summit').click();
    const search = page.getByLabel('Search menu');
    await search.fill('Burger');
    await search.evaluate((el: HTMLInputElement) => el.setSelectionRange(1, 4));
    // Keep interception active while two one-shot routes overlap.
    await page.route('**/bills', (route) => route.continue());
    const previous = await holdFloorRead(page, () => refreshFloor(page));
    await previous.read();
    const current = await holdFloorRead(
        page,
        () => refreshFloor(page),
        '**/service-auth/session',
    );
    await current.read();
    await previous.deliver();
    await expect(search).toBeVisible();
    await expect(search).toBeDisabled();
    await current.deliver();
    await expect(search).toBeFocused();
    await expect(search).toHaveValue('Burger');
    await expect(search).toHaveJSProperty('selectionStart', 1);
    await expect(search).toHaveJSProperty('selectionEnd', 4);
    const add = button(page, 'Quick add Burger');
    await expect(add).toBeEnabled();
    await add.focus();
    const read = page.waitForResponse('**/orders');
    await refreshFloor(page);
    await (await read).finished();
    await expect(add).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(button(page, 'Review order · 120.00')).toBeVisible();
});

test('a failed return check offers a read only and restores Add focus on the same visit', async ({
    page,
}) => {
    await startOwnerVisit(page, 'Shell');
    await button(page, 'Open menu · Shell').click();
    await page.getByRole('button', { name: /Food Burger/ }).click();
    const note = page.getByLabel('Note (optional)');
    await note.fill('Very hot');
    const add = button(page, 'Add to unsent · 120.00');
    await expect(add).toBeEnabled();
    await add.focus();
    const actions: string[] = [];
    page.on('request', (request) => {
        if (request.url().endsWith('/orders'))
            actions.push(request.postDataJSON().action);
    });
    await page.route('**/bills', (route) => route.fulfill({ status: 503 }), {
        times: 1,
    });
    await refreshFloor(page);
    const check = button(page, 'Check again');
    await expect(check).toBeEnabled();
    await expect(add).toBeHidden();
    await expect(note).toBeHidden();
    expect(actions).toHaveLength(0);
    await check.press('Enter');
    await expect(add).toBeFocused();
    await expect(note).toHaveValue('Very hot');
    expect(actions).toEqual(['view']);
    await page.keyboard.press('Enter');
    await reviewOrder(page);
    await expect(page.getByText('Very hot')).toBeVisible();
    expect(actions).toEqual(['view', 'add']);
});

test('a shared terminal restores the proposal only after checking the same employee and bill', async ({
    page,
    browser,
    baseURL,
}) => {
    await page.setViewportSize({ width: 375, height: 812 });
    const owner = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    await openService(page, owner);
    await startOwnerVisit(owner, 'Cedar grove');
    await unlock(page, 'Inés Luna', '731905');
    await button(page, 'Open menu · Cedar grove').click();
    await page.getByRole('button', { name: /Food Burger/ }).click();
    await button(page, 'Add note').click();
    const note = page.getByLabel('Note (optional)');
    await note.fill('Extra pickles');
    const add = button(page, 'Add to unsent · 120.00');
    await expect(add).toBeEnabled();
    await add.focus();
    const screen = await holdFloorRead(
        page,
        () => refreshFloor(page),
        '**/terminal/screen',
    );
    await screen.read();
    await expect(note).toBeHidden();
    const read = page.waitForRequest('**/terminal/orders', { timeout: 5000 });
    await screen.deliver();
    expect((await read).postDataJSON().action).toBe('view');
    await expect(note).toHaveValue('Extra pickles');
    await expect(add).toBeFocused();
    await add.press('Enter');
    await reviewOrder(page);
    await expect(page.getByText('Unsent · 1')).toBeVisible();
    await expect(page.getByText('Extra pickles')).toBeVisible();
    await owner.close();
});

test('a pending note saves once after personal Service verifies the same session', async ({
    page,
}) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await startOwnerVisit(page, 'Linden');
    await button(page, 'Open menu · Linden').click();
    await button(page, 'Quick add Water').click();
    await reviewOrder(page);
    await button(page, 'Edit Water').click();
    await button(page, 'Add note').click();
    const note = page.getByLabel('Note (optional)');
    await note.focus();
    const now = Date.now();
    await page.clock.install({ time: now });
    await page.clock.pauseAt(now + 1000);
    const orders: Request[] = [];
    page.on('request', (request) => {
        if (request.url().endsWith('/orders')) orders.push(request);
    });
    const release = Promise.withResolvers<void>();
    await page.route(
        '**/service-auth/session',
        async (route) => {
            await release.promise;
            await route.continue();
        },
        { times: 1 },
    );
    await note.fill('Mint only');
    await note.evaluate((el: HTMLTextAreaElement) =>
        el.setSelectionRange(1, 5),
    );
    try {
        // Chrome blurs the focused field before it reports the tab hidden.
        await note.dispatchEvent('focusout');
        await refreshFloor(page);
        await expect(note).toBeDisabled();
        await expect(note).toBeVisible();
        await page.clock.runFor(800);
        expect(orders).toHaveLength(0);
    } finally {
        release.resolve();
    }
    await expect(note).toBeEnabled();
    await page.clock.runFor(1000);
    await expect(button(page, 'Done · 10.00')).toBeEnabled();
    await expect(note).toBeFocused();
    await expect(note).toHaveJSProperty('selectionStart', 1);
    await expect(note).toHaveJSProperty('selectionEnd', 5);
    expect(orders.map((request) => request.postDataJSON())).toEqual([
        expect.objectContaining({ action: 'view' }),
        expect.objectContaining({ action: 'edit', note: 'Mint only' }),
    ]);

    // Moving to another field still saves immediately, before the timer.
    await note.fill('Lemon only');
    await page.getByLabel('Quantity', { exact: true }).focus();
    await expect(button(page, 'Done · 10.00')).toBeEnabled();
    expect(orders.at(-1)?.postDataJSON()).toMatchObject({
        action: 'edit',
        note: 'Lemon only',
    });
});

test('a passive check interrupts a pending save when the edited item changed elsewhere', async ({
    page,
    context,
}) => {
    await page.clock.install();
    await startOwnerVisit(page, 'Hazel');
    await button(page, 'Open menu · Hazel').click();
    await button(page, 'Quick add Water').click();
    await reviewOrder(page);
    await button(page, 'Edit Water').click();
    const note = page.getByLabel('Note (optional)');
    const peer = await context.newPage();
    await peer.goto(page.url());
    await button(peer, 'Open menu · Hazel').click();
    await reviewOrder(peer);
    await button(peer, 'Increase Water').click();
    await expect(peer.getByText('2 × Water')).toBeVisible();
    await returnToTables(peer);
    await correctGuests(peer, 'Hazel', '3', '4');

    const actions: string[] = [];
    page.on('request', (request) => {
        if (request.url().endsWith('/orders'))
            actions.push(request.postDataJSON().action);
    });
    const poll = await holdFloorRead(page, () => page.clock.fastForward(15000));
    await poll.read();
    await page.clock.pauseAt((await page.evaluate(() => Date.now())) + 1000);
    await note.fill('No ice');
    const delivered = poll.deliver();
    const review = button(page, 'Review changes');
    await expect(review).toBeVisible();
    await page.clock.runFor(600);
    await delivered;
    await expect(note).toHaveValue('No ice');
    await expect(note).not.toBeFocused();
    await review.click();
    await expect(page.getByText('Saved: 2 · No note')).toBeVisible();
    await expect(page.getByText('Proposed: 1 · No ice')).toBeVisible();
    expect(actions).toEqual(['view']);
});

test.describe('Restoring a product after payment', () => {
    test.use({
        hasTouch: true,
        reducedMotion: 'reduce',
        viewport: { width: 375, height: 812 },
    });

    for (const [gesture, table] of [
        ['a repeated tap', 'Juniper'],
        ['a held touch', 'Clover'],
    ]) {
        test(`${gesture} on Resume cannot add the restored product`, async ({
            page,
            context,
        }) => {
            await startOwnerVisit(page, table);
            await sendFirstRound(page, table);
            const peer = await context.newPage();
            await peer.goto(page.url());
            await button(peer, `Open menu · ${table}`).click();
            await reviewOrder(peer);
            await button(page, 'Back to menu').click();
            await page.getByRole('button', { name: /Food Burger/ }).click();
            await requestPayment(peer);
            await refreshFloor(page);
            const resume = button(page, 'Resume ordering');
            await expect(resume).toBeEnabled();
            const box = (await resume.boundingBox())!;
            const point = {
                x: box.x + box.width / 2,
                y: box.y + box.height / 2,
            };
            const now = Date.now();
            await page.clock.install({ time: now });
            await page.clock.pauseAt(now + 1000);
            const touch = await context.newCDPSession(page);
            const held = gesture === 'a held touch';
            const release = Promise.withResolvers<void>();
            const adds: Request[] = [];
            await page.route('**/orders', async (route) => {
                if (route.request().postDataJSON().action === 'add') {
                    adds.push(route.request());
                    await release.promise;
                }
                await route.continue();
            });
            if (held) {
                await touch.send('Input.dispatchTouchEvent', {
                    type: 'touchStart',
                    touchPoints: [point],
                });
                await button(peer, 'Resume ordering').click();
                await expect(peer.getByLabel('Search menu')).toBeVisible();
                await refreshFloor(page);
            } else await page.touchscreen.tap(point.x, point.y);
            const add = page.getByRole('button', { name: /Add to unsent/ });
            await add.waitFor();
            await page.clock.runFor(180);
            if (!held) {
                await page.touchscreen.tap(point.x, point.y);
                await expect(add).toBeDisabled();
                const plus = button(page, 'Increase quantity');
                await plus.tap();
                await plus.tap();
                await expect(
                    page.getByLabel('Quantity', { exact: true }),
                ).toHaveValue('3');
            }
            await page.clock.runFor(319);
            await expect(add).toBeDisabled();
            await page.clock.runFor(31);
            await expect(add).toBeEnabled();
            expect(
                await add.evaluate(
                    (button, { x, y }) =>
                        button.contains(document.elementFromPoint(x, y)),
                    point,
                ),
            ).toBe(true);
            if (held)
                await touch.send('Input.dispatchTouchEvent', {
                    type: 'touchEnd',
                    touchPoints: [],
                });
            await touch.detach();
            await expect(add).toBeEnabled();
            expect(adds).toHaveLength(0);
            try {
                if (held) await add.press('Enter');
                else await add.tap();
                await expect.poll(() => adds.length).toBe(1);
                await page.clock.runFor(600);
                await expect(
                    page.getByRole('dialog').locator('button:enabled'),
                ).toHaveCount(0);
            } finally {
                release.resolve();
            }
            await reviewOrder(page);
            await expect(button(page, 'Edit Burger')).toHaveText(
                `${held ? 1 : 3} × Burger`,
            );
            await expect(page.getByText('Unsent · 1')).toBeVisible();
            expect(adds).toHaveLength(1);
        });
    }
});

for (const [change, table] of [
    ['guest corrections', 'Windowsill'],
    ['payment', 'Vista'],
]) {
    test(`a proposed note stays copyable after another tab sends the item and a refresh follows ${change}`, async ({
        page,
        context,
    }) => {
        await page.setViewportSize({ width: 375, height: 812 });
        await startOwnerVisit(page, table);
        await button(page, `Open menu · ${table}`).click();
        await button(page, 'Quick add Burger').click();
        await reviewOrder(page);
        await button(page, 'Edit Burger').click();
        await button(page, 'Add note').click();
        const peer = await context.newPage();
        await peer.goto(page.url());
        await button(peer, `Open menu · ${table}`).click();
        await reviewOrder(peer);
        await button(peer, 'Increase Burger').click();
        await expect(peer.getByText('2 × Burger')).toBeVisible();
        const note = 'No onion or salt';
        await page.getByLabel('Note (optional)').fill(note);
        await button(page, 'Review changes').click();
        await expect(page.getByText(`Proposed: 1 · ${note}`)).toBeVisible();
        await expect(
            page.getByRole('heading', {
                name: 'Burger changed on another device',
            }),
        ).toBeFocused();
        const actions: string[] = [];
        page.on('request', (request) => {
            if (request.url().endsWith('/orders'))
                actions.push(request.postDataJSON().action);
        });
        await hold(peer, 'Send to preparation · 240.00');
        await expect(peer.getByText('MXN 240.00')).toBeVisible();
        const payment = change === 'payment';
        if (payment) await requestPayment(peer);
        else {
            await returnToTables(peer);
            await correctGuests(peer, table, '3', '4');
        }
        await refreshFloor(page);
        if (payment) await button(page, 'Resume ordering').click();
        const recovered = page.getByLabel('Your note');
        await expect(recovered).toHaveValue(note);
        await expect(recovered).not.toBeEditable();
        await expect(button(page, 'Use proposed change')).toHaveCount(0);
        await button(page, 'Done').click();
        if (payment) await reviewOrder(page);
        await expect(page.getByText('Unsent · 0')).toBeVisible();
        await expect(page.getByText('2 × Burger')).toHaveCount(1);
        await expect(page.getByText('MXN 240.00')).toBeVisible();
        expect(actions).toEqual(
            payment ? ['view', 'resume-ordering'] : ['view'],
        );
    });
}

test('retrying an unconfirmed add after payment does not duplicate an item sent from another tab', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Rooftop');
    const remote = await context.newPage();
    await remote.goto(page.url());
    await button(page, 'Open menu · Rooftop').click();
    // Only the automatic retry can reveal that ordering has paused.
    await page.route('**/bills', (route) => route.fulfill({ status: 503 }));
    const { note, writes, drop } = await holdAddedBurger(page);
    try {
        await button(remote, 'Open menu · Rooftop').click();
        await reviewOrder(remote);
        await hold(remote, 'Send to preparation · 120.00');
        await expect(remote.getByText('MXN 120.00')).toBeVisible();
        await requestPayment(remote);
    } finally {
        drop();
    }

    await button(page, 'Resume ordering').click();
    await expect(note).toHaveValue('Extra cheese');
    await expect(note).not.toBeEditable();
    expect(writes).toHaveLength(2);
    await button(page, 'Retry add').click();
    await expect(page.getByRole('dialog')).toBeHidden();
    expect(writes.map((write) => write.postDataJSON())).toEqual(
        Array(3).fill(writes[0].postDataJSON()),
    );
    await page.unroute('**/bills');
    await page.reload();
    await button(page, 'Open menu · Rooftop').click();
    await reviewOrder(page);
    await expect(page.getByText('Unsent · 0')).toBeVisible();
    await expect(page.getByText('1 × Burger')).toHaveCount(1);
    await expect(page.getByText('MXN 120.00')).toBeVisible();
});

test('crossed floor reads preserve a search and unsaved note after ordering resumes', async ({
    page,
}) => {
    const remote = await reopenInAnotherTab(page, 'Pavilion');
    await sendFirstRound(remote, 'Pavilion');
    await requestPayment(remote);
    const deliverStale = await crossFloorReads(page, async () => {
        await button(remote, 'Resume ordering').press('Enter');
        await expect(remote.getByLabel('Search menu')).toBeEnabled();
    });

    await button(page, 'Open menu · Pavilion').click();
    const search = page.getByLabel('Search menu');
    const note = page.getByLabel('Note (optional)');
    await search.fill('Burger');
    await page.getByRole('button', { name: /Food Burger/ }).click();
    await note.fill('No onion');
    await deliverStale();
    await expect(search).toHaveValue('Burger');
    await expect(note).toHaveValue('No onion');
    await button(page, 'Add to unsent · 120.00').click();
    await reviewOrder(page);
    await expect(page.getByText('No onion', { exact: true })).toBeVisible();
});

for (const [action, first, table] of [
    ['resume-ordering', 'floor', 'Mezzanine'],
    ['request-payment', 'floor', 'Lounge'],
    ['resume-ordering', 'receipt', 'Deck'],
    ['request-payment', 'receipt', 'Skylight'],
]) {
    test(`the open bill follows the newer payment state after ${action} (${first} first)`, async ({
        page,
        context,
    }) => {
        const resuming = action === 'resume-ordering';
        await startOwnerVisit(page, table);
        await sendFirstRound(page, table);
        if (resuming) await requestPayment(page);
        else await button(page, 'Guest requested bill').click();

        // Commit this tab's change but deliver its receipt after the other tab reverses it.
        const committed = Promise.withResolvers<void>();
        const deliver = Promise.withResolvers<void>();
        const refresh = Promise.withResolvers<void>();
        const actions: string[] = [];
        // Only the explicitly released floor read below may reveal the reversal.
        await page.route('**/bills', (route) => route.fulfill({ status: 503 }));
        await page.route('**/orders', async (route) => {
            const change = route.request().postDataJSON().action;
            actions.push(change);
            if (change === 'view') {
                await refresh.promise;
                return route.continue();
            }
            const response = await route.fetch();
            expect((await response.json()).awaitingPayment).toBe(!resuming);
            committed.resolve();
            await deliver.promise;
            await route.fulfill({ response });
        });
        if (resuming) await button(page, 'Resume ordering').click();
        else await hold(page, 'Confirm bill request');
        await committed.promise;
        const remote = await context.newPage();
        await remote.goto(page.url());
        if (resuming) {
            await button(remote, `Open menu · ${table}`).click();
            await reviewOrder(remote);
            await requestPayment(remote);
        } else {
            await button(remote, `View bill details · ${table}`).click();
            await button(remote, 'Resume ordering').click();
            await expect(remote.getByLabel('Search menu')).toBeEnabled();
        }
        const floor = await holdFloorRead(page);
        await floor.read();
        if (first === 'floor') await floor.deliver();
        expect(actions).toEqual([action]);
        const reply = page.waitForResponse('**/orders');
        deliver.resolve();
        await (await reply).finished();

        const search = page.getByLabel('Search menu');
        const resume = button(page, 'Resume ordering');
        if (first === 'receipt') {
            await expect(resuming ? search : resume).toBeVisible();
            await floor.deliver();
        }
        // Neither old action is safe while the matching bill is still in flight.
        await expect.poll(() => actions).toEqual([action, 'view']);
        await expect(search).toBeHidden();
        await expect(resume).toBeHidden();
        refresh.resolve();
        if (resuming) {
            await expect(resume).toBeEnabled();
            await expect(search).toBeHidden();
        } else {
            await expect(search).toBeVisible();
            await reviewOrder(page);
            await expect(resume).toHaveCount(0);
        }
        await expect(page.getByText('MXN 120.00')).toBeVisible();
        expect(actions).toEqual([action, 'view']);
    });
}

for (const [mode, table] of [
    ['Add', 'Indigo'],
    ['Retry add', 'Pearl'],
]) {
    test(`a stale Resume puts review before ${mode} and reconnect without losing the proposal`, async ({
        page,
        context,
    }) => {
        const failed = mode === 'Retry add';
        if (failed) await page.setViewportSize({ width: 320, height: 667 });
        await startOwnerVisit(page, table);
        await sendFirstRound(page, table);
        const peer = await context.newPage();
        await peer.goto(page.url());
        await button(peer, `Open menu · ${table}`).click();
        await reviewOrder(peer);
        await button(page, 'Back to menu').click();
        await page.getByRole('button', { name: /Food Burger/ }).click();
        if (failed) await button(page, 'Add note').click();
        const note = page.getByLabel('Note (optional)');
        await note.fill('Mild salsa');
        await button(page, 'Increase quantity').click();
        const add = button(page, 'Add to unsent · 240.00');
        const retry = button(page, 'Retry add');
        const writes = failed ? await loseWriteReplies(page, 'before') : [];
        if (failed) {
            await add.click();
            await expect(retry).toBeEnabled();
        }
        await requestPayment(peer);
        await refreshFloor(page);
        const resume = button(page, 'Resume ordering');
        await expect(resume).toBeEnabled();
        await button(peer, 'Resume ordering').click();
        await expect(peer.getByLabel('Search menu')).toBeVisible();
        const actions: Request[] = [];
        page.on('request', (r) => {
            if (r.url().endsWith('/orders')) actions.push(r);
        });
        await resume.click();
        const review = button(page, 'Review changes');
        await expect(review).toBeEnabled();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(add).toHaveCount(0);
        await expect(retry).toHaveCount(0);
        await page.evaluate(() => window.dispatchEvent(new Event('online')));
        await review.click();
        await expect(note).toHaveValue('Mild salsa');
        await expect(page.getByLabel('Quantity', { exact: true })).toHaveValue(
            '2',
        );
        if (failed) {
            await expect(button(page, 'Mild salsa')).toBeInViewport({
                ratio: 1,
            });
            await expect(retry).toBeInViewport({ ratio: 1 });
        }
        await (failed ? retry : add).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await reviewOrder(page);
        await expect(page.getByText('Unsent · 1')).toBeVisible();
        await expect(page.getByText('Mild salsa')).toBeVisible();
        expect(actions.map((r) => r.postDataJSON().action)).toEqual([
            'resume-ordering',
            'view',
            'add',
        ]);
        if (failed)
            expect(actions[2].postDataJSON()).toEqual(writes[0].postDataJSON());
    });
}

test('a failed payment attempt keeps its signed review across repeated unchanged reads', async ({
    page,
    context,
}) => {
    await page.clock.install();
    await startOwnerVisit(page, 'Canyon');
    await sendFirstRound(page, 'Canyon');
    const peer = await context.newPage();
    await peer.goto(page.url());
    await button(page, 'Guest requested bill').click();
    const confirm = button(page, 'Confirm bill request');
    await expect(confirm).toBeEnabled();
    const writes = await loseWriteReplies(page, 'before');
    await confirm.press('Enter');
    await confirm.press('Enter');
    const retry = button(page, 'Retry bill request');
    await expect(retry).toBeEnabled();
    for (const count of ['4', '5']) {
        await correctGuests(peer, 'Canyon', '3', count);
        const read = page.waitForResponse('**/orders');
        await page.clock.fastForward(15000);
        expect((await (await read).json()).checkoutReview).toBe(
            writes[0].postDataJSON().review,
        );
        await expect(retry).toBeEnabled();
    }
    await button(peer, 'Open menu · Canyon').click();
    await reviewOrder(peer);
    await requestPayment(peer);
    await button(peer, 'Resume ordering').click();
    await button(peer, 'Quick add Water').click();
    await reviewOrder(peer);
    await page.clock.fastForward(15000);
    await expect(page.getByText('1 × Water')).toBeVisible();
    await expect(page.getByText('MXN 120.00')).toBeVisible();
    await expect(button(page, 'Review changes')).toBeEnabled();
    await expect(retry).toHaveCount(0);
    expect(writes).toHaveLength(3);
});

test('a product rejected during payment is restored for explicit submission on the same visit', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Courtside');
    await sendFirstRound(page, 'Courtside');
    const remote = await context.newPage();
    await remote.goto(page.url());
    await button(remote, 'Open menu · Courtside').click();
    await reviewOrder(remote);
    await button(page, 'Back to menu').click();
    await page.getByLabel('Category').selectOption('Food');
    await page.getByLabel('Search menu').fill('Bur');
    await page.getByRole('button', { name: /Food Burger/ }).click();
    const note = page.getByLabel('Note (optional)');
    await note.fill('Extra cheese');
    await button(page, 'Increase quantity').click();

    // The add itself is the first request to learn about the payment pause.
    await page.route('**/bills', (route) => route.fulfill({ status: 503 }));
    await requestPayment(remote);
    const add = button(page, 'Add to unsent · 240.00');
    const rejected = page.waitForResponse('**/orders');
    await add.click();
    expect((await (await rejected).json()).issue).toBe('bill-changed');
    await expect(page.getByRole('dialog')).toBeHidden();
    await expect(page.getByText('MXN 120.00')).toBeVisible();
    await button(page, 'Resume ordering').click();
    await expect(note).toHaveValue('Extra cheese');
    await expect(page.getByLabel('Quantity', { exact: true })).toHaveValue('2');
    await add.click();
    await expect(page.getByLabel('Category')).toHaveValue('Food');
    await expect(page.getByLabel('Search menu')).toHaveValue('Bur');
    await reviewOrder(page);
    await expect(page.getByText('Unsent · 1')).toBeVisible();
    await expect(page.getByText('Extra cheese')).toBeVisible();
    await expect(page.getByText('MXN 120.00')).toBeVisible();
});

test('a payment pause stops autosave retries and a discarded line cannot become a new item', async ({
    page,
    context,
}) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await startOwnerVisit(page, 'Annex');
    await sendFirstRound(page, 'Annex');
    await button(page, 'Back to menu').click();
    await button(page, 'Quick add Water').click();
    await reviewOrder(page);
    await button(page, 'Edit Water').click();
    await button(page, 'Add note').click();
    const remote = await context.newPage();
    await remote.goto(page.url());
    await button(remote, 'Open menu · Annex').click();
    await reviewOrder(remote);
    await button(remote, 'Guest requested bill').click();
    const discard = button(remote, 'Discard unsent items');
    await expect(discard).toBeEnabled();
    await discard.press('Enter');
    await discard.press('Enter');
    await expect(button(remote, 'Confirm bill request')).toBeEnabled();

    const release = Promise.withResolvers<void>();
    const actions: string[] = [];
    await page.route('**/orders', async (route) => {
        actions.push(route.request().postDataJSON().action);
        if (actions.length > 1) return route.continue();
        await release.promise;
        return route.fulfill({ status: 503 });
    });
    const note = page.getByRole('textbox', { name: /note/i });
    await note.fill('With lime');
    await expect.poll(() => actions).toEqual(['edit']);
    await hold(remote, 'Confirm bill request');
    await expect(button(remote, 'Resume ordering')).toBeEnabled();
    await refreshFloor(page);
    await expect(page.getByRole('dialog')).toBeHidden();
    expect(actions).toEqual(['edit']);
    release.resolve();

    await button(page, 'Resume ordering').click();
    await expect(note).toBeInViewport({ ratio: 1 });
    await expect(note).toHaveValue('With lime');
    await expect(note).not.toBeEditable();
    await expect(page.getByRole('alert')).toContainText('removed or sent');
    await expect(button(page, 'Add to unsent · 10.00')).toHaveCount(0);
    await button(page, 'Close').click();
    await reviewOrder(page);
    await expect(page.getByText('Unsent · 0')).toBeVisible();
    await expect(page.getByText('MXN 120.00')).toBeVisible();
    expect(actions).toEqual(['edit', 'view', 'resume-ordering']);
});

test('a terminal retries only the bill read after a payment pause interrupts an unfinished item', async ({
    page,
    browser,
    baseURL,
}) => {
    const owner = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    await openService(page, owner);
    await startOwnerVisit(owner, 'Reading room');
    await sendFirstRound(owner, 'Reading room');
    await unlock(page, 'Inés Luna', '731905');
    await button(page, 'Open menu · Reading room').click();
    await page.getByRole('button', { name: /Food Burger/ }).click();
    const note = page.getByLabel('Note (optional)');
    await note.fill('No onion');

    const actions: string[] = [];
    await page.route('**/terminal/orders', (route) => {
        const data = route.request().postDataJSON();
        actions.push(data.action);
        if (actions.length === 1) {
            expect(data.automatic_retry).toBe(true);
            return route.fulfill({ status: 503 });
        }
        return route.continue();
    });
    await requestPayment(owner);
    await note.press('End');
    await expect(page.getByRole('alert')).toContainText(
        'Could not load the bill',
    );
    await expect(page.getByRole('dialog')).toBeHidden();
    await button(page, 'Reload bill').click();
    await expect(button(page, 'Resume ordering')).toBeEnabled();
    await expect(page.getByLabel('Search menu')).toBeHidden();
    await button(page, 'Resume ordering').click();
    await expect(note).toHaveValue('No onion');
    expect(actions).toEqual(['view', 'view', 'resume-ordering']);
    await owner.close();
});

function almaRoles() {
    const employee = `(SELECT team_members.id FROM team_members JOIN users ON users.id=team_members.user_id
        WHERE users.email='alma-vidal@example.test' AND team_id=(SELECT id FROM teams WHERE slug='casa-cobre'))`;
    const grant = (name: string) =>
        sql(`INSERT INTO role_assignments (restaurant_id, membership_id, role_snapshot_id)
            SELECT restaurant_id, ${employee}, id FROM role_snapshots
            WHERE restaurant_id=(SELECT id FROM teams WHERE slug='casa-cobre') AND name='${name}'`);
    const revoke = (name: string) =>
        sql(`DELETE FROM role_assignments WHERE membership_id=${employee}
            AND role_snapshot_id IN (SELECT id FROM role_snapshots WHERE name='${name}')`);
    return { employee, grant, revoke };
}

for (const [mode, table] of [
    ['personal', 'Foyer'],
    ['terminal', 'Cabana'],
]) {
    test(`${mode} Service opens the authorized view when ordering access changes on the same visit`, async ({
        page,
        browser,
        baseURL,
    }) => {
        const { grant, revoke } = almaRoles();
        addServiceTable(table);
        grant('Floor reader');
        grant('Bill reader');
        grant('Waiter');
        try {
            await page.clock.install();
            if (mode === 'terminal') {
                const admin = await browser.newPage({
                    baseURL,
                    ignoreHTTPSErrors: true,
                });
                await openService(page, admin);
                await admin.close();
                await unlock(page);
            } else {
                await signIn(page, '/service-login', 'alma-vidal@example.test');
                await page
                    .getByRole('link', { name: 'Centro at Casa Cobre' })
                    .click();
            }
            await openBill(page, table, '2');
            for (const canOrder of [false, true]) {
                const action = canOrder ? 'View bill details' : 'Open menu';
                const open = button(page, `${action} · ${table}`);
                await expect(open).toBeEnabled();
                const change = canOrder ? grant : revoke;
                if (mode === 'personal') {
                    // Let the activity check return the old floor before changing the role.
                    await page.clock.fastForward(1100);
                    const checked = Promise.all([
                        page.waitForResponse('**/bills'),
                        page.waitForResponse('**/service-auth/session'),
                    ]);
                    await page.route(
                        '**/orders',
                        async (route) => {
                            await checked;
                            change('Waiter');
                            await route.continue();
                        },
                        { times: 1 },
                    );
                } else change('Waiter');

                const response = page.waitForResponse('**/orders');
                await open.click();
                const data = await (await response).json();
                expect((data.actor?.orders ?? data).canOrder).toBe(canOrder);
                await expect(
                    canOrder
                        ? page.getByLabel('Search menu')
                        : page.getByText('Confirmed total'),
                ).toBeVisible();
                await expect(
                    page.getByText('Could not load the bill.'),
                ).toHaveCount(0);
                await button(page, 'Tables').click();
                if (!canOrder && mode === 'personal') {
                    await expect(
                        button(page, `View bill details · ${table}`),
                    ).toBeEnabled();
                    // Start the opposite change with the current Service destinations revision.
                    await page.reload();
                }
            }
            await expect(button(page, `Open menu · ${table}`)).toBeEnabled();
        } finally {
            revoke('Waiter');
            revoke('Bill reader');
            revoke('Floor reader');
        }
    });
}

test('a terminal updates bill detail permissions without renewing the idle deadline', async ({
    page,
    browser,
    baseURL,
}) => {
    const admin = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    const { employee, grant, revoke } = almaRoles();
    const shortenDeadline = () =>
        sql(
            `UPDATE terminal_employee_sessions SET idle_expires_at=datetime('now', '+60 seconds') WHERE membership_id=${employee}`,
        );
    addServiceTable('Poolside');
    grant('Waiter');
    try {
        await page.clock.install();
        await openService(page, admin);
        await unlock(page);
        await openBill(page, 'Poolside', '2');
        await button(page, 'Open menu · Poolside').waitFor();
        // The manual opening can be the first response with the new access.
        grant('Bill reader');
        shortenDeadline();
        const opened = page.waitForResponse('**/terminal/orders');
        await button(page, 'Open menu · Poolside').click();
        expect((await (await opened).json()).actor.remaining).toBeGreaterThan(
            60000,
        );
        await expect(page.getByLabel('Search menu')).toBeVisible();
        await reviewOrder(page);
        await expect(page.getByText('Confirmed total')).toBeVisible();
        await button(page, 'Back to menu').click();

        for (const details of [false, true]) {
            shortenDeadline();
            if (details) grant('Bill reader');
            else revoke('Bill reader');
            const updated = page.waitForResponse('**/terminal/orders');
            await page.clock.runFor(15000);
            const { actor } = await (await updated).json();
            expect(actor.remaining).toBeLessThanOrEqual(60000);
            await reviewOrder(page);
            await expect(page.getByText('Confirmed total')).toHaveCount(
                details ? 1 : 0,
            );
            await expect(button(page, 'Back to menu')).toBeEnabled();
            await button(page, 'Back to menu').click();
        }
    } finally {
        revoke('Bill reader');
        revoke('Waiter');
        await admin.close();
    }
});

test('concurrent cancellations keep the active table available and the inactive table hidden', async ({
    page,
    context,
}) => {
    addServiceTable('Porch');
    await startOwnerVisit(page, 'Gallery');
    await openBill(page, 'Porch', '4');
    await button(page, 'Open menu · Porch').waitFor();
    sql("UPDATE dining_tables SET is_active=0 WHERE name='Porch'");
    const first = page.waitForResponse('**/bills');
    await page.reload();
    const initial = await (await first).json();
    const gallery = initial.tables.find(
        (t: { name: string }) => t.name === 'Gallery',
    );
    const remote = await context.newPage();
    await remote.goto(page.url());
    await reviewCancellation(page, 'Gallery');
    const deliver = await holdCancellation(page);
    await cancelBill(remote, 'Porch');

    // SQLite serializes writes. Recreate the GET taken before Gallery committed:
    // it saw only Porch end, while the held POST saw only Gallery end.
    await page.route('**/bills', (route) => route.fulfill({ status: 503 }));
    await page.route(
        '**/bills',
        async (route) => {
            const response = await route.fetch();
            const floor = await response.json();
            const index = floor.tables.findIndex(
                (t: { id: number }) => t.id === gallery.id,
            );
            floor.tables[index] = gallery;
            await route.fulfill({ response, json: floor });
        },
        { times: 1 },
    );
    await refreshFloor(page);
    const porch = page.getByText('Porch', { exact: true });
    await expect(porch).toHaveCount(0);
    deliver();
    await expect(button(page, 'Open bill · Gallery')).toBeEnabled();
    await expect(porch).toHaveCount(0);
});

test('a late success confirms the old bill without closing the next menu', async ({
    page,
}) => {
    await startOwnerVisit(page, 'Pergola');
    await reviewCancellation(page, 'Pergola');
    const bill = await page.getByText(/Bill #\d+ · Inés Luna/).innerText();
    const notice = page.getByText(
        `${bill.split(' · ')[0]} cancelled · Table Pergola`,
    );
    const deliver = await holdCancellation(page);
    await refreshFloor(page);
    await expect(button(page, 'Open bill · Pergola')).toBeEnabled();
    await expect(notice).toHaveCount(0);
    await openBill(page, 'Pergola', '7');
    await button(page, 'Open menu · Pergola').click();
    const search = page.getByLabel('Search menu');
    await search.fill('Burger');
    deliver();
    await expect(notice).toHaveCount(1);
    await expect(search).toHaveValue('Burger');
    await button(page, 'Tables').click();
    await expect(notice).toBeVisible();
    await expect(
        page.getByRole('listitem').filter({ hasText: 'Pergola' }),
    ).toContainText('7 guests');
});

async function delayCancellation(page: Page) {
    const confirm = button(page, 'Confirm cancellation');
    const release = Promise.withResolvers<void>();
    await page.route(
        '**/orders',
        async (route) => {
            await release.promise;
            await route.continue();
        },
        { times: 1 },
    );
    const pending = page.waitForRequest('**/orders');
    await confirm.press('Enter');
    await confirm.press('Enter');
    return { cancellation: await pending, release: release.resolve };
}

test('a late cancellation rejection preserves the next party’s search and unsaved note', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Orchard');
    const remote = await context.newPage();
    await remote.goto(page.url());
    await reviewCancellation(page, 'Orchard');
    const { cancellation, release } = await delayCancellation(page);

    await cancelBill(remote, 'Orchard');
    await openBill(remote, 'Orchard', '7');
    await button(remote, 'Open menu · Orchard').waitFor();
    await refreshFloor(page);
    await expect(
        page.getByRole('listitem').filter({ hasText: 'Orchard' }),
    ).toContainText('7 guests');
    await button(page, 'Open menu · Orchard').click();
    const search = page.getByLabel('Search menu');
    const note = page.getByLabel('Note (optional)');
    await search.fill('Burger');
    await page.getByRole('button', { name: /Food Burger/ }).click();
    await note.fill('No onion');

    const floor = page.waitForResponse('**/bills');
    release();
    expect((await cancellation.response())?.status()).toBe(403);
    expect((await floor).ok()).toBe(true);
    await expect(note).toHaveValue('No onion');
    await button(page, 'Add to unsent · 120.00').click();
    await expect(search).toHaveValue('Burger');
    await reviewOrder(page);
    await expect(page.getByText('No onion', { exact: true })).toBeVisible();
});

for (const [actor, table] of [
    ['same', 'Brook'],
    ['different', 'Spring'],
]) {
    test(`a terminal rechecks access after a late denial and restores the guest edit only for the same session (${actor} employee)`, async ({
        page,
        browser,
        baseURL,
    }) => {
        const owner = await browser.newPage({
            baseURL,
            ignoreHTTPSErrors: true,
        });
        await page.clock.install();
        await openService(page, owner);
        await startOwnerVisit(owner, table);
        await unlock(page, 'Inés Luna', '731905');
        await reviewCancellation(page, table);
        await page.route('**/terminal/**', (route) => route.continue());
        const floor = await holdFloorRead(
            page,
            () => page.clock.runFor(15000),
            '**/terminal/screen',
        );
        const { cancellation, release } = await delayCancellation(page);
        try {
            await cancelBill(owner, table);
            await openBill(owner, table, '7');
            await button(owner, `Open menu · ${table}`).waitFor();
            await floor.read();
            await floor.deliver();
            const menu = button(page, `Open menu · ${table}`);
            await menu.press('Shift+Enter');
            const input = page.getByRole('spinbutton', { name: 'Guest count' });
            await expect(input).toHaveValue('7');
            await input.fill('8');
            const check = await holdFloorRead(
                page,
                async () => release(),
                '**/terminal/screen',
            );
            expect((await cancellation.response())?.status()).toBe(403);
            await expect(input).toBeHidden();
            await expect(page.locator('body')).toHaveJSProperty('inert', true);
            const writes: Request[] = [];
            page.on('request', (request) => {
                if (request.method() === 'POST') writes.push(request);
            });
            await page.keyboard.press('Enter');
            if (actor === 'different') {
                // Change the server session without sending a storage event to this tab.
                const other = await browser.newPage({
                    baseURL,
                    ignoreHTTPSErrors: true,
                    storageState: await page.context().storageState(),
                });
                await other.goto('/terminal/service');
                await button(other, 'Switch employee').click();
                await unlock(other, 'Ana López', '385107');
                await expect(
                    other.getByRole('heading', { name: 'Ana López' }),
                ).toBeVisible();
                await other.close();
            }
            await check.read();
            await check.deliver();
            await expect(page.locator('body')).toHaveJSProperty('inert', false);
            expect(writes).toHaveLength(0);
            if (actor === 'same') {
                await expect(input).toHaveValue('8');
                await button(page, 'Cancel').click();
            } else {
                await expect(
                    page.getByRole('heading', { name: 'Ana López' }),
                ).toBeVisible();
                await expect(page.locator('input#guests')).toHaveCount(0);
            }
            await owner.reload();
            await expect(
                owner
                    .getByRole('listitem')
                    .filter({ has: button(owner, `Open menu · ${table}`) }),
            ).toContainText('7 guests');
        } finally {
            release();
            await owner.close();
        }
    });
}

test('a held Enter cannot open the replacement visit when focus returns to the floor', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Veranda');
    const remote = await context.newPage();
    await remote.goto(page.url());
    const confirm = await reviewCancellation(page, 'Veranda');
    await page.clock.install();
    await confirm.focus();
    await page.keyboard.down('Enter');
    await expect(confirm).toHaveAccessibleDescription('Press again to confirm');
    await cancelBill(remote, 'Veranda');
    await openBill(remote, 'Veranda', '7');
    await button(remote, 'Open menu · Veranda').waitFor();
    // One repeat refreshes the focused confirmation; the next lands on the table.
    await page.clock.fastForward(1100);
    await page.keyboard.down('Enter');
    const menu = button(page, 'Open menu · Veranda');
    await expect(menu).toBeFocused();
    await expect(
        page.getByRole('listitem').filter({ has: menu }),
    ).toContainText('7 guests');
    await page.keyboard.down('Enter');
    await page.keyboard.up('Enter');
    await expect(menu).toBeFocused();
    await expect(page.getByLabel('Search menu')).toHaveCount(0);
    await page.keyboard.press('Enter');
    await expect(page.getByLabel('Search menu')).toBeVisible();
});

for (const [timing, table] of [
    ['before', 'Prairie'],
    ['during', 'Orchid Ridge'],
    ['expired', 'Willow Creek'],
]) {
    test(`a superseded guest save denial rechecks the original terminal employee (${timing})`, async ({
        page,
        browser,
        baseURL,
    }) => {
        const owner = await browser.newPage({
            baseURL,
            ignoreHTTPSErrors: true,
        });
        await openService(page, owner);
        await startOwnerVisit(owner, table);
        await unlock(page, 'Inés Luna', '731905');
        await button(page, `Open menu · ${table}`).press('Shift+Enter');
        const guest = page.getByRole('spinbutton');
        await guest.fill('5');
        await page.route('**/terminal/**', (route) => route.continue());
        const release = Promise.withResolvers<void>();
        await page.route(
            '**/bills',
            async (route) => {
                await release.promise;
                await route.fulfill({ response: await route.fetch() });
            },
            { times: 1 },
        );
        await Promise.all([
            page.waitForRequest('**/bills'),
            button(page, 'Save').click(),
        ]);
        const check = await holdFloorRead(
            page,
            () => refreshFloor(page),
            '**/terminal/screen',
        );
        await check.read();
        if (timing !== 'during') await check.deliver();
        if (timing === 'expired') {
            sql(
                `UPDATE terminal_employee_sessions SET idle_expires_at = datetime('now','-1 second')`,
            );
            const response = page.waitForResponse('**/bills');
            release.resolve();
            const expired = await response;
            expect(expired.status()).toBe(200);
            expect((await expired.json()).actor).toBeNull();
            await expect(
                page.getByRole('button', { name: 'Inés Luna' }),
            ).toBeVisible();
            await expect(page.locator('input#guests')).toHaveCount(0);
            await owner.close();
            return;
        }
        const other = await browser.newPage({
            baseURL,
            ignoreHTTPSErrors: true,
            storageState: await page.context().storageState(),
        });
        await other.goto('/terminal/service');
        await button(other, 'Switch employee').click();
        await unlock(other, 'Ana López', '385107');
        await expect(
            other.getByRole('heading', { name: 'Ana López' }),
        ).toBeVisible();
        const response = page.waitForResponse('**/bills');
        release.resolve();
        expect((await response).status()).toBe(409);
        if (timing === 'during') await check.deliver();
        await expect(guest).toBeHidden();
        await expect(
            page.getByRole('heading', { name: 'Ana López' }),
        ).toBeVisible();
        await expect(page.locator('input#guests')).toHaveCount(0);
        await other.close();
        await owner.close();
    });
}

test('a terminal reconciles a confirmed guest save after a return read saw the old count', async ({
    page,
    browser,
    baseURL,
}) => {
    const owner = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    await openService(page, owner);
    await startOwnerVisit(owner, 'Juniper Bay');
    await unlock(page, 'Inés Luna', '731905');
    const menu = button(page, 'Open menu · Juniper Bay');
    await menu.press('Shift+Enter');
    await page.getByRole('spinbutton').fill('5');
    const release = Promise.withResolvers<void>();
    const writes: Request[] = [];
    await page.route('**/bills', async (route) => {
        writes.push(route.request());
        await release.promise;
        await route.continue();
    });
    await Promise.all([
        page.waitForRequest('**/bills'),
        button(page, 'Save').click(),
    ]);
    await Promise.all([
        page.waitForResponse('**/terminal/screen'),
        refreshFloor(page),
    ]);
    await expect(page.locator('body')).toHaveJSProperty('inert', false);
    release.resolve();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(
        page.getByRole('listitem').filter({ has: menu }),
    ).toContainText('5 guests');
    expect(writes).toHaveLength(1);
    await owner.close();
});

test('a second terminal return supersedes a pending ticket read without manual reload', async ({
    page,
    browser,
    baseURL,
}) => {
    const owner = await browser.newPage({ baseURL, ignoreHTTPSErrors: true });
    await openService(page, owner);
    await startOwnerVisit(owner, 'Maple Bay');
    await unlock(page, 'Inés Luna', '731905');
    await button(page, 'Open menu · Maple Bay').click();
    const search = page.getByLabel('Search menu');
    await search.fill('Water');
    const release = Promise.withResolvers<void>();
    await page.route(
        '**/orders',
        async (route) => {
            await release.promise;
            await route.fulfill({ status: 503 });
        },
        { times: 1 },
    );
    await Promise.all([page.waitForRequest('**/orders'), refreshFloor(page)]);
    await Promise.all([
        page.waitForResponse('**/terminal/screen'),
        refreshFloor(page),
    ]);
    try {
        await expect(search).toBeVisible();
    } finally {
        release.resolve();
    }
    await expect(search).toHaveValue('Water');
    await expect(button(page, 'Reload bill')).toHaveCount(0);
    await owner.close();
});

async function holdGuestCorrection(page: Page) {
    const saved = Promise.withResolvers<void>();
    const release = Promise.withResolvers<void>();
    await page.route('**/bills', async (route) => {
        if (route.request().method() !== 'POST') return route.continue();
        const response = await route.fetch();
        const data = await response.json();
        expect((data.actor ?? data).updated).toBe(true);
        saved.resolve();
        await release.promise;
        await route.fulfill({ response });
    });
    await button(page, 'Save').click();
    await saved.promise;
    return release.resolve;
}

for (const [first, table] of [
    ['floor', 'Bridge'],
    ['save', 'Dock'],
]) {
    test(`a terminal refreshes the open bill after overlapping guest corrections (${first} first)`, async ({
        page,
        browser,
        baseURL,
    }) => {
        const owner = await browser.newPage({
            baseURL,
            ignoreHTTPSErrors: true,
        });
        await page.clock.install();
        await openService(page, owner);
        await startOwnerVisit(owner, table);
        await unlock(page, 'Inés Luna', '731905');
        await button(page, `Open menu · ${table}`).click();
        await reviewOrder(page);
        await page.getByLabel('Table details').click();
        await button(page, 'Update guest count').click();
        await page.getByRole('spinbutton', { name: 'Guest count' }).fill('5');
        await page.route('**/terminal/**', (route) => route.continue());
        const floor = await holdFloorRead(
            page,
            () => page.clock.runFor(15000),
            '**/terminal/screen',
        );
        const reads: Request[] = [];
        page.on('request', (request) => {
            if (request.url().endsWith('/orders')) reads.push(request);
        });
        const release = await holdGuestCorrection(page);
        try {
            await Promise.all([
                owner.waitForResponse('**/service-auth/session'),
                owner.waitForResponse('**/bills'),
                owner.reload(),
            ]);
            await correctGuests(owner, table, '7');
            if (first === 'save') {
                release();
                await expect(page.getByRole('dialog')).toHaveCount(0);
            }
            await floor.read();
            await floor.deliver();
            await expect(
                page.getByText('Could not load the bill.'),
            ).toHaveCount(0);
        } finally {
            release();
            await owner.close();
        }
        await expect(page.getByRole('dialog')).toHaveCount(0);
        const guests = page
            .getByLabel('Table details')
            .or(page.locator('section[data-workspace] header'));
        await expect(guests.filter({ hasText: '7 guests' })).toBeVisible();
        await expect(button(page, 'Reload bill')).toHaveCount(0);
        expect(reads.length).toBeLessThanOrEqual(1);
        for (const read of reads)
            expect(read.postDataJSON()).toMatchObject({
                action: 'view',
                automatic_retry: true,
            });
    });
}

for (const [phase, table] of [
    ['editing', 'Loggia'],
    ['saving', 'Canopy'],
]) {
    test(`payment closes only the guest form while ${phase} on the same bill`, async ({
        page,
        context,
    }) => {
        await startOwnerVisit(page, table);
        await sendFirstRound(page, table);
        await button(page, 'Back to menu').click();
        await page.getByLabel('Category').selectOption('Food');
        await page.getByLabel('Search menu').fill('Bur');
        await reviewOrder(page);
        await page.getByLabel('Table details').click();
        await button(page, 'Update guest count').click();
        await page.getByRole('spinbutton', { name: 'Guest count' }).fill('5');
        const saving = phase === 'saving';
        const release = saving ? await holdGuestCorrection(page) : undefined;
        try {
            const remote = await context.newPage();
            await remote.goto(page.url());
            await button(remote, `Open menu · ${table}`).click();
            await reviewOrder(remote);
            await requestPayment(remote);
            await refreshFloor(page);
            await expect(page.getByRole('dialog')).toBeHidden();
            await expect(button(page, 'Resume ordering')).toBeEnabled();
        } finally {
            release?.();
        }
        await page.unrouteAll({ behavior: 'wait' });
        await expect(page.getByLabel('Table details')).toContainText(
            saving ? '5 guests' : '2 guests',
        );
        await expect(page.getByText('MXN 120.00')).toBeVisible();
        await button(page, 'Resume ordering').click();
        await expect(page.getByLabel('Category')).toHaveValue('Food');
        await expect(page.getByLabel('Search menu')).toHaveValue('Bur');
    });
}

test('a pending guest correction never follows a table into the next visit', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Gazebo');
    const remote = await context.newPage();
    await remote.goto(page.url());
    const menu = button(page, 'Open menu · Gazebo');
    await menu.click();
    await reviewOrder(page);
    await page.getByLabel('Table details').click();
    await button(page, 'Update guest count').click();
    const input = page.getByRole('spinbutton', { name: 'Guest count' });
    await input.fill('5');
    const unexpected: string[] = [];
    page.on('request', (request) => {
        if (request.isNavigationRequest() || request.url().endsWith('/orders'))
            unexpected.push(request.url());
    });
    const release = await holdGuestCorrection(page);
    const drawer = page.getByRole('dialog');
    try {
        await refreshFloor(page);
        await expect(drawer).toContainText('5 guests');
        await expect(input).toHaveValue('5');
        await expect(button(page, 'Saving…')).toBeDisabled();

        await cancelBill(remote, 'Gazebo');
        await openBill(remote, 'Gazebo', '7');
        await button(remote, 'Open menu · Gazebo').waitFor();
        await refreshFloor(page);
        await expect(drawer).toHaveCount(0);
        await expect(page.getByText(/This table changed/)).toBeVisible();
        await expect(menu).toBeEnabled();
        await menu.press('Shift+Enter');
        await expect(input).toHaveValue('7');
        await input.fill('8');
    } finally {
        release();
    }
    await page.unrouteAll({ behavior: 'wait' });
    await expect(input).toHaveValue('8');
    await button(page, 'Cancel').click();
    await expect(menu).toBeEnabled();
    await expect(
        page.getByRole('listitem').filter({ has: menu }),
    ).toContainText('7 guests');
    expect(unexpected).toEqual([]);
});

test('releasing Space after a visit changes keeps the new menu closed in both layouts', async ({
    page,
    context,
}) => {
    await startOwnerVisit(page, 'Arcade');
    const menu = button(page, 'Open menu · Arcade');
    const row = page.getByRole('listitem').filter({ has: menu });
    const remote = await context.newPage();
    await remote.goto(page.url());
    await page.clock.install();
    for (const [layout, previous, guests] of [
        ['Floor', '2', '7'],
        ['List', '7', '4'],
    ]) {
        await button(page, layout).click();
        await menu.focus();
        await cancelBill(remote, 'Arcade');
        await openBill(remote, 'Arcade', guests);
        await button(remote, 'Open menu · Arcade').waitFor();

        // The keydown activity check refreshes the still-focused button.
        await page.clock.fastForward(1100);
        await expect(row).toContainText(`${previous} guests`);
        await page.keyboard.down('Space');
        await expect(row).toContainText(`${guests} guests`);
        if (layout === 'List') await page.keyboard.down('Space');
        await page.keyboard.up('Space');
        await expect(menu).toBeFocused();
        await expect(page.getByLabel('Search menu')).toHaveCount(0);
        await page.keyboard.press('Space');
        await expect(page.getByLabel('Search menu')).toBeVisible();
        await button(page, 'Tables').click();
    }
});

test('a late cancellation and a held touch cannot replace or open the next visit', async ({
    page: reader,
    browser,
    baseURL,
}) => {
    addServiceTable('Alcove');
    const context = await browser.newContext({
        baseURL,
        ignoreHTTPSErrors: true,
        viewport: { width: 360, height: 460 },
        hasTouch: true,
    });
    const local = await context.newPage();
    await local.clock.install();
    await signIn(local, '/service-login', 'terminal@example.test');
    await local.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    const remote = await context.newPage();
    async function seat(guests: string) {
        await remote.goto(local.url());
        await openBill(remote, 'Alcove', guests);
        await button(remote, 'Open menu · Alcove').waitFor();
    }
    const menu = button(local, 'Open menu · Alcove');
    const row = local.getByRole('listitem').filter({ has: menu });
    await seat('2');
    await signIn(reader, '/service-login', 'ana-lopez@example.test');
    await reader.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    const readOnly = reader.getByRole('listitem').filter({ hasText: 'Alcove' });
    await expect(readOnly).toContainText('2 guests');
    await local.reload();
    await button(local, 'List').click();
    const confirm = await reviewCancellation(local, 'Alcove');

    // The GET already contains the new visit but arrives after the cancellation.
    const deliverCancel = await holdCancellation(local);
    // Start both occupied reads before the last empty reads, but execute them later.
    const firstEmpty = await holdFloorRead(local);
    await firstEmpty.read();
    const occupied = await holdFloorRead(local);
    const empty = await holdFloorRead(local);
    const readerOccupied = await holdFloorRead(reader);
    const readerEmpty = await holdFloorRead(reader);
    await Promise.all([empty.read(), readerEmpty.read()]);
    await seat('7');
    await Promise.all([occupied.read(), readerOccupied.read()]);
    // Only the delayed reads can tell us who is seated. Subsequent refreshes fail.
    for (const tab of [local, reader])
        await tab.route('**/bills', (route) => route.fulfill({ status: 503 }));
    const unavailable = local.waitForResponse('**/bills');
    deliverCancel();
    await expect(local.getByText(/cancelled · Table Alcove/)).toBeVisible();
    expect((await unavailable).status()).toBe(503);
    await Promise.all([occupied.deliver(), readerOccupied.deliver()]);
    await expect(row).toContainText('7 guests');
    await menu.click();
    const search = local.getByLabel('Search menu');
    await search.fill('Burger');

    // Stale responses cannot close the menu or show a free table to floor readers.
    await firstEmpty.deliver();
    await Promise.all([empty.deliver(), readerEmpty.deliver()]);
    await local.unrouteAll({ behavior: 'wait' });
    await expect(search).toHaveValue('Burger');
    await expect(readOnly).toContainText('7 guests');
    await expect(readOnly.getByRole('button')).toHaveCount(0);
    await button(local, 'Tables').click();
    await reviewCancellation(local, 'Alcove');
    const other = await reviewCancellation(remote, 'Alcove');
    // Keep the held touch above the sticky navigation that returns with the floor.
    await confirm.evaluate((el) => el.scrollIntoView({ block: 'center' }));
    const box = (await confirm.boundingBox())!;
    const point = { x: box.x + box.width / 2, y: box.y + box.height / 2 };
    const touch = await context.newCDPSession(local);
    await touch.send('Input.dispatchTouchEvent', {
        type: 'touchStart',
        touchPoints: [point],
    });
    await expect(confirm).toHaveAccessibleDescription('Release to confirm');
    await other.click({ delay: 1350 });
    await button(remote, 'Open bill · Alcove').waitFor();
    await seat('4');
    await refreshFloor(local);
    await expect(row).toContainText('4 guests');
    expect(
        await menu.evaluate((button, { x, y }) => {
            const bounds = button.getBoundingClientRect();
            window.scrollBy(0, bounds.y + bounds.height / 2 - y);
            return document.elementFromPoint(x, y) === button;
        }, point),
    ).toBe(true);
    await touch.send('Input.dispatchTouchEvent', {
        type: 'touchEnd',
        touchPoints: [],
    });
    await touch.detach();
    await expect(menu).toBeVisible();

    // A fresh activation still works, including the very first tap in the menu.
    await local.clock.pauseAt((await local.evaluate(() => Date.now())) + 1000);
    await menu.press('Enter');
    const quick = button(local, 'Quick add Burger');
    await quick.waitFor();
    expect(await quick.isEnabled()).toBe(true);
    await quick.tap();
    await expect(button(local, 'Review order · 120.00')).toBeVisible();
    await context.close();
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
    await button(page, 'Remove 2 × Burger').click({ delay: 1300 });
    await expect(button(page, 'Retry removal')).toBeVisible();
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
    name = `${employee} ${'stations' in grants ? 'tickets' : 'tables'}`,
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
