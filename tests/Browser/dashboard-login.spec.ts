import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';

async function password(page: Page, email: string) {
    await page.goto('/login?dashboard=1');
    await submitPassword(page, email);
}

async function submitPassword(page: Page, email: string, value = 'password') {
    await page.getByLabel('Email address').fill(email);
    await page.locator('#password').fill(value);
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
}

async function openEmployee(page: Page, name: string) {
    await page.getByRole('button', { name: `${name}, employee #` }).click();
    const profile = page.getByRole('complementary', {
        name: 'Employee profile',
    });
    await expect(profile.getByRole('heading', { name })).toBeVisible();
    return profile;
}

async function openEmploymentActions(page: Page, name: string) {
    const profile = await openEmployee(page, name);
    await profile.getByRole('button', { name: `Actions for ${name}` }).click();
}

function trackAssignmentWrites(page: Page) {
    const writes: string[] = [];
    page.on('request', (request) => {
        if (
            ['PUT', 'DELETE'].includes(request.method()) &&
            /\/employees\/\d+\/roles\/\d+$/.test(
                new URL(request.url()).pathname,
            )
        )
            writes.push(request.method());
    });
    return writes;
}

test('Settings and Dashboard share one sign-in page and Service stays separate', async ({
    page,
}) => {
    await page.goto('/');
    await page.getByRole('link', { name: 'Sign in', exact: true }).click();
    for (const path of ['/login', '/login?dashboard=1']) {
        await expect(page).toHaveURL(path);
        await expect(
            page.getByRole('heading', { name: 'Sign in', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Sign in with a passkey' }),
        ).toBeVisible();
        await expect(page.getByText('Forgot password?')).toHaveAttribute(
            'href',
            '/forgot-password',
        );
        await expect(
            page.getByRole('link', { name: 'Sign up' }),
        ).toHaveAttribute('href', '/register');
        await expect(page.getByLabel('Remember me')).toHaveCount(0);
        if (path === '/login') await page.goto('/dashboard');
    }
    await submitPassword(page, 'test@example.com');
    await expect(page).toHaveURL('/dashboard');
    expect(
        (await page.context().cookies()).some((cookie) =>
            cookie.name.startsWith('remember_web_'),
        ),
    ).toBe(false);
    await page.goto('/login');
    await expect(page).toHaveURL('/settings/teams');
    await page.goto('/service');
    await expect(
        page.getByRole('heading', { name: 'Sign in to Service' }),
    ).toBeVisible();
    await expect(page.getByLabel('Remember me')).toHaveCount(0);
});

test('an employee directory link survives sign-in when another tab requests a different restaurant', async ({
    page,
    context,
}) => {
    await page.goto('/casa-norte/employees');
    const other = await context.newPage();
    await other.goto('/casa-verde/roles');
    const login = page.waitForRequest(
        (request) =>
            request.method() === 'POST' &&
            new URL(request.url()).pathname === '/login',
    );
    await submitPassword(page, 'directory@example.test');
    expect(
        Object.fromEntries(new URL((await login).url()).searchParams),
    ).toEqual({
        dashboard: '1',
        restaurant: 'casa-norte',
        section: 'employees',
    });
    await expect(page).toHaveURL(/\/casa-norte\/employees$/);
    await expect(page.getByText('Elena Díaz', { exact: true })).toBeVisible();
    await other.goto(
        '/login?dashboard=1&restaurant=casa-norte&section=employees',
    );
    await expect(other).toHaveURL('/casa-norte/employees');
    await other.goto('/casa-verde/roles');
    await expect(
        other.getByRole('heading', { name: 'Access unavailable' }),
    ).toBeVisible();
    await other.getByRole('link', { name: 'Choose a restaurant' }).click();
    await expect(other.getByRole('link', { name: 'Casa Norte' })).toBeVisible();
});

test('profiles follow the filtered name order and close when the selected employee stops matching', async ({
    page,
}) => {
    await page.goto('/casa-norte/employees');
    await submitPassword(page, 'directory@example.test');
    const search = page.getByRole('searchbox');
    await search.fill('floor team');
    await page.getByRole('button', { name: 'Sort by name, A to Z' }).click();
    await page.getByRole('button', { name: 'Sort by name, Z to A' }).click();
    const rows = page
        .getByRole('region', { name: 'Employee directory' })
        .getByRole('listitem');
    await expect(rows).toHaveCount(2);
    await expect(rows.first()).toContainText('Marco Ruiz');
    const profile = await openEmployee(page, 'Marco Ruiz');
    await expect(
        profile.getByText('All current and future branches'),
    ).toBeVisible();
    await expect(
        profile.getByRole('button', { name: 'Previous employee' }),
    ).toBeDisabled();
    const next = profile.getByRole('button', { name: 'Next employee' });
    await next.click();
    await expect(next).toBeDisabled();
    await expect(
        profile.getByRole('heading', { name: 'Elena Díaz' }),
    ).toBeVisible();
    await expect(profile.locator('details').getByText('Centro')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(rows.last().getByRole('button')).toBeFocused();
    await openEmployee(page, 'Elena Díaz');
    await search.fill('lucia perez');
    await expect(profile).toHaveCount(0);
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText('Lucía Pérez');
    await search.clear();
    await page.getByRole('combobox', { name: 'Assigned role' }).click();
    const options = page.getByRole('option', { name: /^Floor team #\d+$/ });
    await expect(options).toHaveCount(2);
    await options.first().click();
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText('Elena Díaz');
    await page.getByRole('button', { name: /^Inactive/ }).click();
    await expect(page.getByText(/No matching employees/)).toBeVisible();
    await page.getByRole('button', { name: 'Clear filters' }).click();
    await expect(search).toBeFocused();
    await expect(rows).toHaveCount(6);
    await expect(profile).toHaveCount(0);
});

test('the profile overlays a narrow directory without resizing it and returns focus to the last employee viewed', async ({
    page,
}) => {
    await page.setViewportSize({ width: 1100, height: 800 });
    await page.goto('/casa-norte/employees');
    await submitPassword(page, 'directory@example.test');
    const directory = page.locator('section[aria-label="Employee directory"]');
    await expect(directory).toBeVisible();
    const bounds = await directory.boundingBox();
    await openEmployee(page, 'Elena Díaz');
    const sheet = page.getByRole('dialog', { name: 'Employee profile' });
    await expect(sheet).toBeInViewport({ ratio: 1 });
    expect(await directory.boundingBox()).toEqual(bounds);
    await expect(page.getByRole('searchbox')).toHaveCount(0);
    await sheet.getByRole('button', { name: 'Next employee' }).click();
    const actions = sheet.getByRole('button', { name: /Actions for Marco/ });
    await actions.click();
    await expect(page.getByRole('menu')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(actions).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(sheet).toHaveCount(0);
    const marco = page.getByRole('button', { name: /Marco Ruiz, employee/ });
    await expect(marco).toBeFocused();
    await marco.click();
    await expect(sheet).toBeInViewport({ ratio: 1 });
    await page.mouse.click(bounds!.x + 12, bounds!.y + 12);
    await expect(marco).toBeFocused();
});

test('the profile stays on the same employee as the sidebar and window change the available space', async ({
    page,
}) => {
    await page.setViewportSize({ width: 1100, height: 800 });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.goto('/casa-norte/employees');
    await submitPassword(page, 'directory@example.test');
    const toggle = page.getByRole('button', { name: 'Toggle sidebar' });
    await toggle.click();
    const directory = page.getByRole('region', { name: 'Employee directory' });
    const scope = directory.getByText('Scope', { exact: true });
    await expect(scope).toBeVisible();
    const profile = await openEmployee(page, 'Elena Díaz');
    await expect(scope).toBeHidden();
    await expect(directory.getByText('Roles', { exact: true })).toBeVisible();
    const table = (await directory.boundingBox())!;
    expect(table.x + table.width).toBeLessThanOrEqual(
        (await profile.boundingBox())!.x,
    );
    await openEmployee(page, 'Lucía Pérez');
    await toggle.click();
    const sheet = page.getByRole('dialog', { name: 'Employee profile' });
    await expect(
        sheet.getByRole('heading', { name: 'Lucía Pérez' }),
    ).toBeVisible();
    await page.setViewportSize({ width: 1680, height: 800 });
    await expect(sheet).toHaveCount(0);
    await expect(scope).toBeVisible();
    await expect(
        profile.getByRole('heading', { name: 'Lucía Pérez' }),
    ).toBeVisible();
    await expect(profile).toBeFocused();
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(directory).toBeHidden();
    await profile
        .getByRole('button', { name: 'Employees', exact: true })
        .click();
    await expect(
        directory.getByRole('button', { name: /Lucía Pérez, employee/ }),
    ).toBeFocused();
});

test.describe('on a narrow touch screen', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test('at 320px the actions menu sits beside the employee name and both role controls fit on one line', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 320, height: 568 });
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await page.goto('/casa-norte/employees');
        await submitPassword(page, 'directory@example.test');
        await expect(
            page.getByRole('searchbox', { name: 'Search employees' }),
        ).toHaveAttribute('placeholder', 'Search');
        await page.getByRole('button', { name: /Lucía Pérez, employee/ }).tap();
        const name = page.getByRole('heading', { name: 'Lucía Pérez' });
        const actions = page.getByRole('button', { name: /Actions for Lucía/ });
        const roles = page.getByRole('link', { name: /Manage roles/ });
        const delegation = page.getByRole('link', { name: /Delegation list/ });
        await expect(actions).toBeInViewport({ ratio: 1 });
        const heading = (await name.boundingBox())!;
        const menu = (await actions.boundingBox())!;
        expect(menu.x).toBeGreaterThanOrEqual(heading.x + heading.width);
        expect(menu.y).toBeLessThan(heading.y + heading.height);
        expect((await roles.boundingBox())!.y).toBe(
            (await delegation.boundingBox())!.y,
        );
        await actions.tap();
        await expect(
            page.getByRole('menuitem', { name: 'Terminate employment' }),
        ).toBeInViewport({ ratio: 1 });
        await page.keyboard.press('Escape');
        const signOut = page.getByRole('button', {
            name: 'Log out',
        });
        await expect(signOut).toHaveText('Log out');
        await signOut.tap();
        await expect(page).toHaveURL('/');
    });

    test('returning from a full-width employee profile keeps the search and employment status', async ({
        page,
    }) => {
        await page.goto('/casa-norte/employees');
        await submitPassword(page, 'directory@example.test');
        const search = page.getByRole('searchbox');
        await search.fill('diaz');
        const active = page.getByRole('button', { name: /^Active/ });
        await active.tap();
        const row = page.getByRole('button', { name: /Elena Díaz, employee/ });
        await row.tap();
        await expect(search).toBeHidden();
        await expect(
            page.getByRole('heading', { name: 'Elena Díaz' }),
        ).toBeVisible();
        await page
            .getByRole('button', { name: 'Employees', exact: true })
            .tap();
        await expect(row).toBeFocused();
        await expect(search).toHaveValue('diaz');
        await expect(active).toHaveAttribute('aria-pressed', 'true');
    });
});

test('reloading Dashboard hides a revoked directory and refreshes the restaurant list without signing out', async ({
    page,
    context,
    browser,
}) => {
    await password(page, 'resume@example.test');
    await page.getByRole('link', { name: 'Casa Sol' }).click();
    await page.getByRole('link', { name: 'Employees', exact: true }).click();
    await expect(page.getByText('Leo Reyes', { exact: true })).toBeVisible();
    const profile = await openEmployee(page, 'Leo Reyes');
    await expect(profile.getByText('Restaurant owner')).toBeVisible();
    await expect(profile.getByRole('link')).toHaveCount(0);
    await openEmployee(page, 'Julia Mora');
    await expect(
        profile.getByRole('button', { name: /Actions for/ }),
    ).toHaveCount(0);
    await expect(
        profile.getByRole('link', { name: /Delegation list/ }),
    ).toHaveCount(0);
    const picker = await context.newPage();
    await picker.goto('/dashboard');
    await expect(picker.getByText('Casa Sol')).toBeVisible();

    const owner = await browser.newPage();
    try {
        await password(owner, 'employer@example.test');
        await owner.getByRole('link', { name: 'Casa Sol' }).click();
        await owner
            .getByRole('link', { name: 'Employees', exact: true })
            .click();
        await openEmploymentActions(owner, 'Julia Mora');
        await owner.getByRole('menuitem', { name: 'Deactivate' }).click();
        await owner
            .getByRole('button', { name: 'Deactivate employee' })
            .click();
        await expect(await openEmployee(owner, 'Julia Mora')).toContainText(
            'No current access',
        );
    } finally {
        await owner.close();
    }

    await page.reload();
    await picker.reload();
    await expect(
        page.getByRole('heading', { name: 'Access unavailable' }),
    ).toBeVisible();
    await expect(page.getByText('Leo Reyes')).toHaveCount(0);
    await expect(picker.getByText('Casa Sol')).toHaveCount(0);
    await picker.getByRole('link', { name: 'Casa Azul' }).click();
    await expect(picker.getByText('Choose another restaurant')).toBeVisible();
});

test('an owner can review, cancel and revoke one shared terminal', async ({
    page,
}) => {
    await password(page, 'directory@example.test');
    await page.getByRole('link', { name: 'Casa Norte' }).click();
    await page.getByRole('link', { name: 'Terminals', exact: true }).click();
    await page.getByRole('button', { name: 'Centro' }).click();
    const device = page
        .getByRole('article')
        .filter({ hasText: 'Front counter' });
    await device.getByText('Revoke access').click();
    await page.getByRole('button', { name: 'Cancel' }).click();
    await device.getByText('Revoke access').click();
    await page.getByRole('button', { name: 'Confirm revocation' }).click();
    await expect(device.getByText('revoked', { exact: true })).toBeVisible();
    await page.reload();
    await page.getByRole('button', { name: 'Centro' }).click();
    await expect(device.getByRole('button')).toHaveCount(0);
    await expect(
        page.getByRole('button', { name: 'Revoke access' }),
    ).toHaveCount(1);
});

test('an owner sees which pending invitation needs a different role after a branch closes', async ({
    page,
}) => {
    await password(page, 'directory@example.test');
    await page.getByRole('link', { name: 'Café Sur' }).click();
    await page.getByRole('link', { name: 'Invitations', exact: true }).click();
    const offer = page
        .getByRole('article')
        .filter({ hasText: 'terrace@example.test' });
    await expect(offer).toContainText('closed');
    await expect(offer.getByText('Resend')).toHaveCount(0);
    await expect(offer.getByText('Cancel invitation')).toBeEnabled();
    const deadline = await offer.locator('time').getAttribute('datetime');
    expect(deadline).toBeTruthy();
    await offer.getByText('Change role').click();
    await offer.getByRole('combobox').click();
    await page.getByRole('option', { name: /Floor team/ }).click();
    await offer.getByText('Save role').click();
    await expect(offer.getByText('Resend')).toBeEnabled();
    await expect(offer).not.toContainText('closed');
    await expect(offer.locator('time')).toHaveAttribute('datetime', deadline!);
});

test('an owner can change and resend a pending invitation without extending its deadline', async ({
    page,
    context,
}) => {
    // Exercise the UUID fallback used by browsers on local HTTP.
    await page.addInitScript(() => {
        Reflect.deleteProperty(Crypto.prototype, 'randomUUID');
    });
    await password(page, 'directory@example.test');
    await page.getByRole('link', { name: 'Casa Norte' }).click();
    await page.getByRole('link', { name: 'Employees', exact: true }).click();
    await page.getByRole('link', { name: 'Invite employee' }).click();
    await page.getByLabel('Email address').fill('new@example.test');
    await page.getByRole('combobox', { name: 'Initial role' }).click();
    const floorRoles = page.getByRole('option', { name: /^Floor team #\d+$/ });
    await expect(floorRoles).toHaveCount(2);
    const [initial, replacement] = await floorRoles.allInnerTexts();
    expect(initial).not.toBe(replacement);
    await floorRoles.first().click();
    await expect(page.getByText('Centro')).toBeVisible();
    await page.getByRole('button', { name: 'Create invitation' }).click();
    await expect(page.getByText('Invitation created.')).toBeVisible();
    const offer = page
        .getByRole('article')
        .filter({ hasText: 'new@example.test' });
    const deadline = await offer.locator('time').getAttribute('datetime');
    expect(deadline).toBeTruthy();
    const stale = await context.newPage();
    await stale.goto(page.url());
    await expect(stale.getByRole('article')).toContainText(initial);
    await offer.getByText('Change role').click();
    await offer.getByRole('combobox').click();
    await page.getByRole('option', { name: replacement, exact: true }).click();
    await expect(
        offer.getByText('Includes current and future branches.'),
    ).toBeVisible();
    await offer.getByText('Save role').click();
    await expect(
        page.getByText('Role changed. The deadline is unchanged.'),
    ).toBeVisible();
    await stale.getByText('Cancel invitation').click();
    await expect(stale.getByRole('alert')).toContainText(
        'The offered role changed',
    );
    await stale.close();
    await offer.getByText('Resend').click();
    await expect(
        page.getByText('Resend requested. The deadline is unchanged.'),
    ).toBeVisible();
    await expect(offer.locator('time')).toHaveAttribute('datetime', deadline!);
    await offer.getByText('Cancel invitation').click();
    await expect(offer.getByText('cancelled')).toBeVisible();
    await page.reload();
    await expect(offer).toContainText(replacement);
    await expect(offer.getByRole('button')).toHaveCount(0);
});

test('cancelling a custom role or switching to a fixed template clears the reviewed grants', async ({
    page,
}) => {
    await password(page, 'floor-owner@example.test');
    await page.getByRole('link', { name: 'Casa Lirio' }).click();
    await page.getByRole('link', { name: 'Roles', exact: true }).click();
    const button = (name: string) =>
        page.getByRole('button', { name, exact: true });
    const floor = page.getByRole('checkbox', { name: 'View floor' });
    const form = page.locator('section').filter({ has: button('Cancel') });
    for (const action of ['Cancel', 'Edit choices']) {
        await button('New role').click();
        await page.getByLabel('Custom Service role').check();
        await expect(floor).not.toBeChecked();
        await expect(page.getByLabel('Role name')).toHaveValue('');
        await floor.check();
        await page
            .getByLabel('All branches. Includes current and future branches.')
            .check();
        await page.getByLabel('Role name').fill('Discarded reader');
        await button('Review role').click();
        await expect(
            form.getByRole('heading', { name: 'Discarded reader' }),
        ).toBeVisible();
        await button(action).click();
        if (action === 'Cancel') {
            await page.reload();
            await expect(
                page.getByText('Discarded reader', { exact: false }),
            ).toHaveCount(0);
        }
    }
    await expect(floor).toBeChecked();
    await page.getByLabel('Service access', { exact: true }).check();
    await expect(button('Review role')).toBeDisabled();
    await expect(page.getByLabel('Role name')).toHaveValue('');
    await page.getByLabel('Selected branches').check();
    await page.getByLabel('North').check();
    await button('Review role').click();
    await expect(
        form.getByRole('heading', { name: 'Service access / North' }),
    ).toBeVisible();
    await expect(form.locator('dt')).toHaveText(['Access Service']);
    await expect(form.locator('dd')).toHaveText(['North']);
    await button('Cancel').click();
});

test('arrow keys move focus within the permission row without selecting a branch until Enter', async ({
    page,
}) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await page.goto('/casa-flora/employees');
    await submitPassword(page, 'matrix-owner@example.test');
    const profile = await openEmployee(page, 'Leo Soto');
    await profile.getByText('View permissions').click();
    const floor = (branch: string) =>
        page.getByRole('button', { name: `${branch}, View floor: No access` });
    await floor('North').click();
    await page.keyboard.press('ArrowLeft');
    await expect(floor('North')).toBeFocused();
    await page.keyboard.press('ArrowRight');
    await expect(floor('West')).toBeFocused();
    await page.keyboard.press('ArrowRight');
    await expect(floor('Centro')).toBeFocused();
    await expect(floor('Centro')).toBeInViewport({ ratio: 1 });
    await expect(floor('North')).toHaveAttribute('aria-pressed', 'true');
    await page.keyboard.press('Enter');
    await expect(
        page.getByRole('heading', { name: 'Centro · View floor' }),
    ).toBeVisible();
    await page.keyboard.press('ArrowLeft');
    await page.keyboard.press('ArrowLeft');
    await expect(floor('North')).toBeFocused();
    await expect(page.getByText('1–2 of 6 branches')).toBeVisible();
});

test('review shortcuts reveal the target cell above and below a short viewport', async ({
    page,
}) => {
    await page.goto('/casa-flora/employees');
    await submitPassword(page, 'matrix-owner@example.test');
    const profile = await openEmployee(page, 'Leo Soto');
    await profile.getByRole('link', { name: /Manage roles/ }).click();
    await page.setViewportSize({ width: 375, height: 320 });
    await page
        .getByRole('button', { name: 'Review assignment' })
        .first()
        .click();
    const dialog = page.getByRole('dialog');
    const north = dialog.getByRole('button', {
        name: 'North, View floor: Gains access',
    });
    await expect(dialog.getByRole('alert')).toContainText(
        'without Service entry',
    );
    await expect(north).not.toBeInViewport();
    await dialog.getByRole('button', { name: 'See North' }).click();
    await expect(north).toBeInViewport({ ratio: 1 });
    await expect(north).toBeFocused();
    await dialog.getByRole('button', { name: 'Next branch' }).click();
    await expect(dialog.getByText('2–3 of 6 branches')).toBeVisible();
    await dialog.getByText('Role details').click();
    await dialog.getByRole('listitem').scrollIntoViewIfNeeded();
    await expect(north).not.toBeInViewport();
    await dialog.getByRole('button', { name: 'Show cell' }).click();
    await expect(north).toBeInViewport({ ratio: 1 });
    await expect(north).toBeFocused();
    await expect(dialog.getByText('1–2 of 6 branches')).toBeVisible();
});

test('long employee and role names leave the warning, matrix and review actions reachable', async ({
    page,
}) => {
    await page.goto('/casa-flora/employees');
    await submitPassword(page, 'matrix-owner@example.test');
    const profile = await openEmployee(page, 'Alexandra '.repeat(25) + 'Reyes');
    await profile.getByRole('link', { name: /Manage roles/ }).click();
    await page.setViewportSize({ width: 375, height: 320 });
    await page
        .getByRole('article')
        .filter({ hasText: 'Supervisor' })
        .getByRole('button', { name: 'Review assignment' })
        .click();
    const dialog = page.getByRole('dialog');
    const confirm = dialog.getByRole('button', { name: 'Assign role' });
    const cancel = dialog.getByRole('button', { name: 'Cancel', exact: true });
    await expect(
        dialog.getByRole('heading', { name: /Assign Floor/ }),
    ).toBeInViewport({ ratio: 1 });
    await expect(confirm).toBeInViewport({ ratio: 1 });
    await expect(cancel).toBeInViewport({ ratio: 1 });
    const warning = dialog.getByRole('alert');
    await expect(warning).toContainText('without Service entry at North');
    await warning.scrollIntoViewIfNeeded();
    await expect(warning).toBeInViewport({ ratio: 1 });
    await warning.click({ trial: true });
    await expect(confirm).toBeInViewport({ ratio: 1 });
    const cell = dialog.getByRole('button', {
        name: 'North, View floor: Gains access',
    });
    await cell.click();
    await expect(cell).toBeInViewport({ ratio: 1 });
    await expect(confirm).toBeInViewport({ ratio: 1 });
    await expect(cancel).toBeInViewport({ ratio: 1 });
    await cancel.click();
    await expect(dialog).toHaveCount(0);
});

test('cancelling an optional Service access preview leaves the employee without an assignment', async ({
    page,
}) => {
    await page.goto('/casa-flora/employees');
    await submitPassword(page, 'matrix-owner@example.test');
    const profile = await openEmployee(page, 'Leo Soto');
    await profile.getByRole('link', { name: /Manage roles/ }).click();
    const entry = page.getByRole('article').filter({ hasText: /Entry #\d+/ });
    await expect(
        entry.getByRole('button', { name: 'Assign role' }),
    ).toBeEnabled();
    const assignmentRequests = trackAssignmentWrites(page);
    await entry.getByRole('button', { name: 'Preview Service access' }).click();
    const matrix = page.getByRole('dialog');
    await matrix
        .getByRole('button', { name: 'South, Access Service: Gains access' })
        .click();
    await matrix.getByText('Role details').click();
    await expect(
        matrix.getByRole('strong').filter({ hasText: /^No access$/ }),
    ).toBeVisible();
    await expect(matrix.getByRole('listitem')).toHaveText([
        /Entry #\d+\s*All branches\. Includes current and future branches\.\s*Role added/,
    ]);
    await matrix.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(matrix).toHaveCount(0);
    await page.reload();
    await expect(page.getByText('No assigned roles.')).toBeVisible();
    expect(assignmentRequests).toEqual([]);
    await expect(
        entry.getByRole('button', { name: 'Assign role' }),
    ).toBeEnabled();
});

test('removing an ordinary entry role preserves the protected owner grant in the preview and after confirmation', async ({
    page,
}) => {
    await page.goto('/casa-flora/employees');
    await submitPassword(page, 'matrix-owner@example.test');
    const profile = await openEmployee(page, 'Flora Reyes');
    const protectedActions = [
        'Record bill request',
        'Resume ordering',
        'Cancel own empty bills',
        'Cancel any empty bill',
    ];
    for (const action of protectedActions) {
        await expect(
            profile.getByText(action, { exact: true }).locator('..'),
        ).toContainText('6 of 6 branches');
    }
    await profile.getByRole('link', { name: /Manage roles/ }).click();
    const entry = page.getByRole('article').filter({ hasText: /Entry #\d+/ });
    await entry.getByRole('button', { name: 'Assign role' }).click();
    await expect(page.getByText('Role assigned.')).toBeVisible();
    await entry.getByRole('button', { name: 'Preview Service access' }).click();
    const matrix = page.getByRole('dialog');
    await matrix
        .getByRole('button', {
            name: 'North, Access Service: Keeps access',
        })
        .click();
    await matrix.getByText('Role details').click();
    const protectedGrant =
        /Protected owner grant\s*All current and future branches/;
    await expect(matrix.getByRole('listitem')).toHaveText([
        protectedGrant,
        /Entry #\d+.*Role removed/,
    ]);
    await expect(matrix.getByRole('listitem').first()).toContainText(
        'Still grants access',
    );
    await expect(matrix.getByRole('alert')).toHaveCount(0);
    await matrix.getByRole('button', { name: 'Remove role' }).click();
    await expect(page.getByText('Role removed.')).toBeVisible();
    await page.goto('/casa-flora/employees');
    await openEmployee(page, 'Flora Reyes');
    await profile.getByText('View permissions').click();
    await matrix
        .getByRole('button', { name: 'North, Access Service: Has access' })
        .click();
    await matrix.getByText('Role details').click();
    await expect(matrix.getByRole('listitem')).toHaveText([protectedGrant]);
    for (const action of protectedActions) {
        await matrix
            .getByRole('button', { name: `North, ${action}: Has access` })
            .click();
        await expect(
            matrix.getByText(
                /Protected owner grant · All current and future branches/,
            ),
        ).toBeVisible();
    }
    await expect(matrix.getByText(/assigned to other waiters/)).toBeVisible();
});

test('removing own history preserves access only where another role covers every table', async ({
    page,
}) => {
    await page.goto('/casa-flora/employees');
    await submitPassword(page, 'matrix-owner@example.test');
    const profile = await openEmployee(page, 'Ana Cruz');
    await profile.getByText('View permissions').click();
    const dialog = page.getByRole('dialog');
    const lead = dialog.locator('p').filter({ hasText: 'North lead' });
    await dialog
        .getByRole('button', {
            name: 'North, View own table history: Has access',
        })
        .click();
    await dialog.getByText('Role details').click();
    await expect(lead).toBeVisible();
    await dialog.getByText(/Why other roles/).click();
    await expect(lead).toContainText(
        'Covers assigned tables here through “View any table history”.',
    );
    await dialog
        .getByRole('button', {
            name: 'South, View own table history: Has access',
        })
        .click();
    await dialog.getByText('Role details').click();
    await dialog.getByText(/Why other roles/).click();
    await expect(lead).toContainText(
        'Does not grant permission to view history for their assigned tables.',
    );

    await dialog.getByRole('link', { name: 'Manage roles' }).click();
    await page
        .getByRole('article')
        .filter({ hasText: 'Assigned history' })
        .getByText('Review removal')
        .click();
    await expect(dialog).toContainText(
        'Ana Cruz keeps access to history for their assigned tables at North.',
    );
    await expect(dialog).toContainText(
        'Ana Cruz loses access to history for their assigned tables at South.',
    );
    await dialog
        .getByRole('button', {
            name: 'North, View own table history: Keeps access',
        })
        .click();
    await expect(dialog).toContainText(
        /Access continues through North lead #\d+/,
    );
    await dialog.getByText('Role details').click();
    await expect(dialog.getByRole('listitem')).toHaveText([
        /Assigned history #\d+\s*North, South\s*Role removed/,
        /North lead #\d+\s*View any table history · North\s*Still grants access/,
    ]);
});

test('changing the only any-table grant also changes access to assigned-table history', async ({
    page,
}) => {
    await page.goto('/casa-flora/employees');
    await submitPassword(page, 'matrix-owner@example.test');
    const profile = await openEmployee(page, 'Eva Mora');
    await profile.getByRole('link', { name: /Manage roles/ }).click();
    const dialog = page.getByRole('dialog');
    const entry = page.getByRole('article').filter({ hasText: /Entry #\d+/ });
    const reader = page
        .getByRole('article')
        .filter({ hasText: /Reader #\d+/ })
        .first();
    const lead = page.getByRole('article').filter({ hasText: 'North lead' });
    await entry.getByText('Assign role').click();
    await expect(page.getByText('Role assigned.')).toBeVisible();
    await reader.getByText('Review assignment').click();
    await dialog.getByText('Assign role').click();
    await expect(reader.getByText('Review removal')).toBeVisible();

    await lead.getByText('Review assignment').click();
    await expect(dialog).toContainText(
        'Eva Mora gains access to history for their assigned tables at North.',
    );
    await dialog
        .getByRole('button', {
            name: 'North, View own table history: Gains access',
        })
        .click();
    await dialog.getByText('Role details').click();
    await expect(dialog.getByRole('strong')).toHaveText([
        'No access',
        'Via “View any table history”',
    ]);
    await expect(dialog.getByRole('listitem')).toHaveText([
        /North lead #\d+\s*View any table history · North\s*Role added/,
    ]);
    await dialog.getByText('Assign role').click();
    await lead.getByText('Review removal').click();
    await expect(dialog).toContainText(
        'Eva Mora loses access to history for their assigned tables at North.',
    );
    await dialog
        .getByRole('button', {
            name: 'North, View own table history: Loses access',
        })
        .click();
    await dialog.getByText('Role details').click();
    await expect(dialog.getByRole('strong')).toHaveText([
        'Via “View any table history”',
        'No access',
    ]);
    await expect(dialog.getByRole('listitem')).toHaveText([
        /North lead #\d+\s*View any table history · North\s*Role removed/,
    ]);
});

test('losing the last floor grant blocks both history scopes until floor access returns', async ({
    page,
}) => {
    await page.goto('/casa-flora/employees');
    await submitPassword(page, 'matrix-owner@example.test');
    const profile = await openEmployee(page, 'Nora Ruiz');
    await profile.getByRole('link', { name: /Manage roles/ }).click();
    const dialog = page.getByRole('dialog');
    await page
        .getByRole('article')
        .filter({ hasText: 'Table server' })
        .getByText('Review removal')
        .click();
    await expect(dialog).toContainText(
        'Nora Ruiz loses access to history for their assigned tables at North.',
    );
    await expect(dialog).toContainText(
        'Nora Ruiz loses access to history for any table at North.',
    );
    await dialog
        .getByRole('button', {
            name: 'North, View own table history: Loses access',
        })
        .click();
    await dialog.getByText('Role details').click();
    await expect(dialog.getByRole('strong')).toHaveText([
        'Has access',
        'Needs floor access',
    ]);
    await expect(dialog.getByRole('listitem')).toHaveText([
        /Table server #\d+\s*North\s*Role removed/,
        /History lead #\d+\s*View any table history · North\s*Grant retained/,
    ]);
    await dialog.getByText('Remove role').click();
    await expect(page.getByText('Role removed.')).toBeVisible();
    await page
        .getByRole('article')
        .filter({ hasText: /Reader #\d+/ })
        .first()
        .getByText('Review assignment')
        .click();
    await expect(dialog).toContainText(
        'Nora Ruiz gains access to history for their assigned tables at North.',
    );
    await dialog
        .getByRole('button', {
            name: 'North, View any table history: Gains access',
        })
        .click();
    await dialog.getByText('Role details').click();
    await expect(dialog.getByRole('strong')).toHaveText([
        'Needs floor access',
        'Has access',
    ]);
});

test('an owner can trace overlapping floor grants before cancelling and confirming a removal', async ({
    page,
}) => {
    await page.goto('/casa-flora/employees');
    await submitPassword(page, 'matrix-owner@example.test');
    const matrix = page
        .getByRole('dialog')
        .getByRole('region', { name: 'Service access' });
    const cell = (name: string) =>
        matrix.getByRole('button', { name, exact: true });
    const profile = await openEmployee(page, 'Ana Cruz');
    await expect(
        profile
            .getByRole('region', { name: 'Service access' })
            .getByText('View floor', { exact: true })
            .locator('..')
            .getByText('2 of 6 branches'),
    ).toBeVisible();
    await profile.getByText('View permissions').click();
    await expect(cell('Patio, Access Service: Has access')).toBeVisible();
    await expect(cell('Patio, View floor: No access')).toBeVisible();
    await cell('North, Record bill request: No access').click();
    await expect(matrix.getByText(/Roles cannot grant access/)).toBeVisible();
    await expect(cell('North, Resume ordering: No access')).toBeVisible();
    await expect(
        cell('North, Cancel own empty bills: No access'),
    ).toBeVisible();
    await cell('North, Cancel any empty bill: No access').click();
    await expect(
        matrix.getByText(/Only the active owner can cancel/),
    ).toBeVisible();
    await cell('North, View floor: Has access').click();
    await matrix.getByText('Role details').click();
    const readers = matrix.getByRole('listitem');
    await expect(readers).toHaveText([
        /Reader #\d+\s*North, South$/,
        /Reader #\d+\s*North$/,
    ]);
    const [both, north] = await readers.allTextContents();

    await page
        .getByRole('dialog')
        .getByRole('link', { name: 'Manage roles' })
        .click();
    const role = page.getByRole('article').filter({
        has: page.getByRole('heading', {
            name: both.match(/Reader #\d+/)![0],
            exact: true,
        }),
    });
    const assignmentRequests = trackAssignmentWrites(page);
    await role.getByText('Review removal').click();
    await expect(
        matrix.getByText('Ana Cruz loses floor access at South.'),
    ).toBeVisible();
    await expect(
        matrix.getByText('Ana Cruz keeps floor access at North.'),
    ).toBeVisible();
    await expect(cell('South, Access Service: Has access')).toBeVisible();
    await cell('North, View floor: Keeps access').click();
    await matrix.getByText('Role details').click();
    await expect(readers).toHaveText([
        both + 'Role removed',
        north + 'Still grants access',
    ]);
    await cell('South, View floor: Loses access').click();
    await expect(matrix.getByText(/is the only role/)).toBeVisible();
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(matrix).toHaveCount(0);

    await page.setViewportSize({ width: 375, height: 812 });
    await page.reload();
    expect(assignmentRequests).toEqual([]);
    await role.getByText('Review removal').click();
    await matrix.getByRole('button', { name: 'Next branch' }).click();
    await expect(matrix.getByText('2–3 of 6 branches')).toBeVisible();
    await matrix.getByText('Show cell').click();
    await expect(matrix.getByText('1–2 of 6 branches')).toBeVisible();
    await matrix.getByText('See South').click();
    await expect(cell('South, View floor: Loses access')).toBeInViewport();
    await matrix.getByLabel(/Affected only/).check();
    await expect(matrix.getByRole('columnheader')).toHaveText([
        'Permission',
        'North',
        'South',
    ]);
    await expect(cell('South, View floor: Loses access')).toHaveAttribute(
        'aria-pressed',
        'true',
    );
    expect(assignmentRequests).toEqual([]);
    await page.getByRole('button', { name: 'Remove role' }).click();
    await expect(page.getByText('Role removed.')).toBeVisible();
    expect(assignmentRequests).toEqual(['DELETE']);
    await page.reload();
    await role.getByText('Review assignment').click();
    await expect(cell('South, View floor: Gains access')).toBeVisible();
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();

    await page.goto('/casa-flora/employees');
    await openEmployee(page, 'Ana Cruz');
    await profile.getByText('View permissions').click();
    await cell('North, View floor: Has access').click();
    await matrix.getByText('Role details').click();
    await expect(readers).toHaveText([north]);
    await expect(cell('South, View floor: No access')).toBeVisible();
    await expect(cell('South, Access Service: Has access')).toBeVisible();
    await page.getByRole('button', { name: 'Back to profile' }).click();
    await expect(profile.getByText('View permissions')).toBeFocused();
    expect(assignmentRequests).toEqual(['DELETE']);
});

test('an assignment preview credits the role that makes guest edits direct', async ({
    page,
}) => {
    await page.goto('/casa-nogal/employees');
    await submitPassword(page, 'approval-owner@example.test');
    await openEmployee(page, 'Leo Campos');
    await page
        .getByRole('link', { name: /Manage roles for Leo Campos/ })
        .click();
    const direct = page
        .getByRole('article')
        .filter({ hasText: 'Direct edits' });
    await direct.getByText('Review assignment').click();
    const cell = page.getByRole('button', {
        name: 'Centro, Update guest count: Requires approval → Allowed',
    });
    await expect(cell).toContainText(/Via Direct edits #\d+/);
    await cell.click();
    await page.getByText('Role details', { exact: true }).click();
    const dialog = page.getByRole('dialog');
    await expect(
        dialog.getByRole('listitem').filter({ hasText: 'Waiter' }),
    ).toContainText('Requires approval');
    await expect(
        dialog.getByRole('listitem').filter({ hasText: 'Direct edits' }),
    ).toContainText('Allowed');
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(direct.getByText('Review assignment')).toBeVisible();
});

test('the combined role review distinguishes direct guest edits from branches requiring approval', async ({
    page,
}) => {
    await page.goto('/casa-nogal/employees');
    await submitPassword(page, 'approval-owner@example.test');
    await openEmployee(page, 'Nora Ríos');
    await page.getByRole('link', { name: /Reactivation for Nora/ }).click();
    await page.getByRole('checkbox', { name: /Waiter/ }).check();
    await page.getByRole('checkbox', { name: /Direct edits/ }).check();
    await page.getByRole('button', { name: 'Review roles' }).click();
    const combined = page.locator('h3:has-text("Combined permissions") + dl');
    await expect(
        combined.getByText('Update guest count · Allowed').locator('..'),
    ).toContainText('Centro');
    await expect(
        combined
            .getByText('Update guest count · Requires approval')
            .locator('..'),
    ).toContainText('All other current and future branches.');
});

test('a custom floor role warns only about missing entry in the proposed assignments', async ({
    page,
}) => {
    await password(page, 'floor-owner@example.test');
    await page.getByRole('link', { name: 'Casa Lirio' }).click();
    await page.getByRole('link', { name: 'Roles', exact: true }).click();
    const button = (name: string) =>
        page.getByRole('button', { name, exact: true });
    await button('New role').click();
    await page.getByLabel('Custom Service role').check();
    await expect(button('Review role')).toBeDisabled();
    await button('Use Mesero defaults').click();
    await expect(page.getByLabel('Role name')).toHaveValue('Mesero');
    await expect(page.getByRole('checkbox', { checked: true })).toHaveCount(6);
    await expect(page.getByLabel('View own table history')).toBeChecked();
    await expect(page.getByLabel('View any table history')).not.toBeChecked();
    await expect(page.getByLabel('Allowed', { exact: true })).toBeChecked();
    await expect(
        page.getByLabel('Approve others: guest count'),
    ).not.toBeChecked();
    await expect(
        page.getByRole('checkbox', {
            name: /Record bill request|Resume ordering|Cancel .*empty bill/,
        }),
    ).toHaveCount(0);
    await page.getByLabel('Denied', { exact: true }).check();
    await page.getByLabel('Take orders').uncheck();
    await page.getByLabel('View bill details').uncheck();
    await page.getByLabel('Open bill').uncheck();
    for (const name of [
        'Access Service',
        'View floor',
        'View own table history',
        'View any table history',
    ]) {
        await page.getByRole('checkbox', { name }).check();
        const group = page.getByRole('group', { name, exact: true });
        await group.getByLabel('Selected branches').check();
        await group
            .getByLabel(name === 'View any table history' ? 'South' : 'North')
            .check();
        if (name === 'View floor') await group.getByLabel('South').check();
    }
    await page.getByLabel('Role name').fill('Floor reader');
    await button('Review role').click();
    await expect(page.getByText('North, South', { exact: true })).toBeVisible();
    await expect(
        page.getByText('View own table history', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('View any table history', { exact: true }),
    ).toBeVisible();
    await button('Create role').click();
    await expect(page.getByRole('status')).toContainText('Role created');
    await page.getByRole('link', { name: 'Employees', exact: true }).click();
    await openEmployee(page, 'Ana Cruz');
    await page.getByRole('link', { name: /Manage roles for Ana Cruz/ }).click();
    const reader = page
        .getByRole('article')
        .filter({ hasText: 'Floor reader' });
    const entry = page.getByRole('article').filter({ hasText: 'South entry' });
    const warning = page.getByText(/without Service entry at South\./);
    await reader.getByText('Review assignment').click();
    await expect(warning).toBeVisible();
    await expect(
        button('South, View any table history: Grant only'),
    ).toContainText('Needs Service entry');
    await button('Cancel').click();
    await expect(warning).toHaveCount(0);
    await page.reload();
    await expect(page.getByText('No assigned roles.')).toBeVisible();
    await reader.getByText('Review assignment').click();
    await expect(warning).toBeVisible();
    await button('Assign role').click();
    await expect(page.getByText('Role assigned.')).toBeVisible();
    await page.reload();
    await expect(reader.getByText('North', { exact: true })).toHaveCount(2);
    await expect(reader.getByText('North, South')).toBeVisible();
    await expect(reader.getByText('South', { exact: true })).toBeVisible();
    await entry.getByText('Review assignment').click();
    await expect(warning).toHaveCount(0);
    await expect(
        button('South, View own table history: Gains access'),
    ).toBeVisible();
    await button('Assign role').click();
    await expect(entry.getByText('Review removal')).toBeVisible();
    await entry.getByText('Review removal').click();
    await expect(warning).toBeVisible();
    await expect(
        button('South, View any table history: Loses access'),
    ).toContainText('Needs Service entry');
    await button('Cancel').click();
    await expect(warning).toHaveCount(0);
    await page.reload();
    await entry.getByText('Review removal').click();
    await button('Remove role').click();
    await expect(page.getByText('Role removed.')).toBeVisible();
    await expect(reader.getByText('Review removal')).toBeVisible();
    await expect(entry.getByText('Review assignment')).toBeVisible();
    await page.goto('/casa-lirio/employees');
    const profile = await openEmployee(page, 'Ana Cruz');
    await expect(
        profile.getByText('View floor without Service entry at South.'),
    ).toBeVisible();
    await profile.getByText('View permissions').click();
    await expect(
        page
            .getByRole('dialog')
            .getByText('View floor without Service entry at South.'),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'South, Access Service: No access' }),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'South, View floor: Has access' }),
    ).toBeVisible();
    await expect(
        button('North, View own table history: Has access'),
    ).toBeVisible();
    await expect(
        button('North, View any table history: No access'),
    ).toBeVisible();
    await expect(
        button('South, View any table history: Grant only'),
    ).toContainText('Needs Service entry');
    await button('South, View own table history: No direct grant').click();
    await expect(
        page.getByText('“View any table history” includes assigned tables.'),
    ).toBeVisible();
    await expect(
        page.getByText('Viewing history also requires Service entry.'),
    ).toBeVisible();
});

test('an owner can assign and remove a second role and see when access overlaps', async ({
    page,
}) => {
    await password(page, 'directory@example.test');
    await page.getByRole('link', { name: 'Casa Norte' }).click();
    await page.getByRole('link', { name: 'Employees', exact: true }).click();
    await openEmployee(page, 'Ana Cruz');
    await expect(
        page.getByRole('link', { name: /Manage roles for Ana Cruz/ }),
    ).toHaveCount(0);
    await openEmployee(page, 'Elena Díaz');
    await page
        .getByRole('link', { name: /Manage roles for Elena Díaz/ })
        .click();
    const all = page
        .getByRole('article')
        .filter({ hasText: 'Floor team' })
        .filter({ hasText: 'Includes current and future branches.' });
    const note = page.getByText(
        'This employee will still have access through another role.',
    );
    await all.getByRole('button', { name: 'Assign role' }).click();
    await expect(page.getByText('Role assigned.')).toBeVisible();
    await expect(note).toHaveCount(2);
    await all.getByRole('button', { name: 'Remove role' }).click();
    await expect(page.getByText('Role removed.')).toBeVisible();
    await page.reload();
    await expect(
        page
            .getByRole('article')
            .filter({ hasText: 'Centro' })
            .getByRole('button', { name: 'Remove role' }),
    ).toBeVisible();
    await expect(note).toHaveCount(0);
});

test('an owner can delegate a specific role, reject a stale edit and clear the list', async ({
    page,
    context,
}) => {
    await password(page, 'directory@example.test');
    await page.getByRole('link', { name: 'Casa Norte' }).click();
    await page.getByRole('link', { name: 'Employees', exact: true }).click();
    await openEmployee(page, 'Lucía Pérez');
    await page.getByRole('link', { name: 'Delegation list' }).click();
    await expect(
        page.getByRole('heading', { name: 'Lucía Pérez', level: 1 }),
    ).toBeVisible();
    const stale = await context.newPage();
    await stale.goto(page.url());
    await expect(stale.getByText('No roles selected')).toBeVisible();
    const floor = page.getByRole('checkbox', { name: /Floor team/ });
    await expect(floor).toHaveCount(2);
    await expect(
        page.getByRole('checkbox', { name: /People lead/ }),
    ).toHaveCount(0);
    await floor.first().check();
    const save = page.getByRole('button', { name: 'Save changes' });
    await save.click();
    await expect(page.getByText('Delegation list saved.')).toBeVisible();
    await stale
        .getByRole('checkbox', { name: /Floor team/ })
        .last()
        .check();
    await stale.getByRole('button', { name: 'Save changes' }).click();
    await expect(stale.getByRole('alert')).toContainText(
        'The delegation list changed',
    );
    await expect(
        stale.getByRole('checkbox', { name: /Floor team/ }).first(),
    ).toBeChecked();
    await stale.close();
    await page.getByRole('button', { name: 'Clear selection' }).click();
    await page.getByRole('button', { name: 'Discard changes' }).click();
    await expect(floor.first()).toBeChecked();
    await page.getByRole('button', { name: 'Clear selection' }).click();
    await save.click();
    await expect(page.getByText('Delegation list saved.')).toBeVisible();
    await page.reload();
    await expect(page.getByText('No roles selected')).toBeVisible();
});

test('retrying a lost assignment response cannot undo a removal from a second tab', async ({
    page,
    context,
}) => {
    await page.goto('/cafe-sur/employees');
    await submitPassword(page, 'directory@example.test');
    await openEmployee(page, 'Eva Luna');
    await page.getByRole('link', { name: /Manage roles for Eva Luna/ }).click();
    const floor = (tab: Page) =>
        tab.getByRole('article').filter({ hasText: 'Floor team' });
    const assign = floor(page).getByRole('button', { name: 'Assign role' });
    await expect(assign).toBeVisible();
    await page.route(
        '**/roles/*',
        async (route) => {
            const response = await route.fetch({ maxRedirects: 0 });
            expect(response.status()).toBe(303);
            await route.abort('connectionreset');
        },
        { times: 1 },
    );
    const lost = page.waitForEvent(
        'requestfailed',
        (req) => req.method() === 'PUT',
    );
    await assign.click();
    await lost;
    const other = await context.newPage();
    await other.goto(page.url());
    await floor(other).getByRole('button', { name: 'Remove role' }).click();
    await expect(other.getByText('Role removed.')).toBeVisible();
    await assign.click();
    await expect(page.getByRole('alert')).toContainText(
        'Roles or branches changed',
    );
    await other.reload();
    await expect(
        floor(other).getByRole('button', { name: 'Assign role' }),
    ).toBeVisible();
});

test('removal does not promise Service access when roles overlap only at a closed branch', async ({
    page,
}) => {
    await password(page, 'directory@example.test');
    await page.getByRole('link', { name: 'Café Sur' }).click();
    await page.getByRole('link', { name: 'Employees', exact: true }).click();
    const profile = await openEmployee(page, 'Eva Luna');
    await expect(profile.getByText('1 of 3 branches')).toBeVisible();
    await profile.getByText('View permissions').click();
    const dialog = page.getByRole('dialog');
    const matrix = dialog.getByRole('table', { name: 'Service grants' });
    await expect(matrix).toContainText('Garden');
    await expect(matrix).not.toContainText('Terrace');
    await dialog.getByRole('link', { name: 'Manage roles' }).click();
    await expect(
        page.getByRole('article').getByText('Terrace (closed), Garden'),
    ).toBeVisible();
    await expect(page.getByRole('button', { name: 'Remove role' })).toHaveCount(
        2,
    );
    await expect(
        page.getByText(/still have access through another role/),
    ).toHaveCount(0);
    await page
        .getByRole('article')
        .filter({ hasText: 'Outdoor team' })
        .getByRole('button', { name: 'Preview Service access' })
        .click();
    await expect(dialog).toContainText(
        'Eva Luna loses Service entry at Garden.',
    );
    await expect(dialog).not.toContainText('keeps Service entry');
    await expect(matrix).not.toContainText('Terrace');
    await expect(dialog.getByText('Affected only (1)')).toBeVisible();
    await dialog.getByText('Role details').click();
    await expect(
        dialog.getByRole('listitem').getByText('Terrace (closed), Garden'),
    ).toBeVisible();
});

test('the directory and catalog identify the closed branch without hiding the rest of a role', async ({
    page,
}) => {
    await password(page, 'directory@example.test');
    await page.getByRole('link', { name: 'Café Sur' }).click();
    for (const name of ['Employees', 'Roles']) {
        await page.getByRole('link', { name, exact: true }).click();
        await expect(
            page.getByRole('heading', { name, level: 1 }),
        ).toBeVisible();
        if (name === 'Employees') await openEmployee(page, 'Eva Luna');
        const role = page
            .locator('details')
            .filter({ hasText: 'Outdoor team' });
        await role.locator('summary').click();
        await expect(
            role.getByText('Terrace (closed), Garden', {
                exact: true,
            }),
        ).toBeVisible();
    }
});

test('an owner can distinguish historical assignments and inspect same-name roles with different branch coverage', async ({
    page,
}) => {
    await password(page, 'directory@example.test');
    await page.getByRole('link', { name: 'Casa Norte' }).click();
    await page.getByRole('link', { name: 'Employees', exact: true }).click();
    const historical = await openEmployee(page, 'Ana Cruz');
    await expect(historical).toContainText('No current access');
    await expect(
        historical.getByRole('region', { name: 'Service access' }),
    ).toHaveCount(0);
    await expect(
        historical.getByText('Restaurant', { exact: true }),
    ).toBeVisible();
    await expect(
        historical.getByText('All current and future branches'),
    ).toBeVisible();
    await expect(historical.getByText('Access Dashboard')).toBeVisible();
    await expect(historical.getByText('Authorize terminals')).toBeVisible();
    await page.getByRole('link', { name: 'Roles', exact: true }).click();
    const roles = page.locator('details').filter({ hasText: 'Floor team' });
    await expect(roles).toHaveCount(2);
    await roles.first().locator('summary').click();
    await expect(roles.first().getByText('Centro')).toBeVisible();
    await roles.last().locator('summary').click();
    await expect(
        roles.last().getByText('Includes current and future branches.'),
    ).toBeVisible();
});

test('an owner can cancel or confirm deactivation and retain historical roles', async ({
    page,
}) => {
    await password(page, 'directory@example.test');
    await page.getByRole('link', { name: 'Casa Norte' }).click();
    await page.getByRole('link', { name: 'Employees', exact: true }).click();
    const owner = await openEmployee(page, 'Rosa López');
    await expect(
        owner.getByRole('button', { name: /Actions for/ }),
    ).toHaveCount(0);
    const deactivate = page.getByRole('menuitem', { name: 'Deactivate' });
    await openEmploymentActions(page, 'Ana Cruz');
    await expect(
        page.getByRole('menuitem', { name: 'Terminate employment' }),
    ).toBeVisible();
    await expect(deactivate).toHaveCount(0);
    await page.keyboard.press('Escape');
    await openEmploymentActions(page, 'Marco Ruiz');
    await deactivate.click();
    await expect(page.getByText('Active → Inactive')).toBeVisible();
    await page.getByRole('link', { name: 'Cancel' }).click();
    await openEmploymentActions(page, 'Marco Ruiz');
    await deactivate.click();
    await page
        .getByLabel('Private owner note (optional)')
        .fill('Private scheduling note');
    await page.getByRole('button', { name: 'Deactivate employee' }).click();
    const employee = await openEmployee(page, 'Marco Ruiz');
    await expect(employee).toContainText('No current access');
    await expect(employee).toContainText('Floor team');
    await expect(
        employee.getByRole('region', { name: 'Service access' }),
    ).toHaveCount(0);
    await expect(
        employee.getByRole('link', { name: /Reactivation/ }),
    ).toBeVisible();
    await expect(page.getByText('Private scheduling note')).toHaveCount(0);
    await employee.getByRole('button', { name: /View owner note/ }).click();
    await expect(employee.getByText('Private scheduling note')).toBeVisible();
    await employee.getByRole('button', { name: /Hide owner note/ }).click();
    await expect(page.getByText('Private scheduling note')).toHaveCount(0);
    await employee.getByRole('button', { name: /View owner note/ }).click();
    await expect(employee.getByText('Private scheduling note')).toBeVisible();
    await openEmployee(page, 'Ana Cruz');
    await expect(page.getByText('Private scheduling note')).toHaveCount(0);
    await expect(
        page.getByRole('button', { name: /View owner note/ }),
    ).toBeVisible();
});

test('an owner must confirm termination with fresh credentials even after Dashboard MFA', async ({
    page,
}) => {
    await password(page, 'termination@example.test');
    await page.getByRole('button', { name: 'Use a recovery code' }).click();
    await page.getByLabel('Recovery code').fill('browser-recovery-code');
    await page
        .getByRole('button', { name: 'Verify code', exact: true })
        .click();
    await page.getByRole('link', { name: 'Café Luna' }).click();
    await page.getByRole('link', { name: 'Employees', exact: true }).click();
    await openEmploymentActions(page, 'Sofia Díaz');
    await page.getByRole('menuitem', { name: 'Terminate employment' }).click();
    await expect(page.getByText('Active → Terminated')).toBeVisible();
    const submit = page.getByRole('button', {
        name: 'Terminate employment',
        exact: true,
    });
    await page.getByLabel('Your account password').fill('password');
    await page.getByRole('button', { name: 'Use a recovery code' }).click();
    await page.getByLabel('Recovery code').fill('browser-recovery-code');
    await submit.click();
    await expect(page.getByRole('alert')).toContainText('Could not verify');
    await expect(page.getByLabel('Your account password')).toHaveValue('');
    await page
        .getByRole('button', { name: 'Use an authenticator code' })
        .click();
    await page.getByLabel('Your account password').fill('password');
    await page.getByLabel('Authenticator code').fill(authenticatorCode());
    await submit.click();
    await expect(
        page.getByRole('listitem').filter({ hasText: 'Sofia Díaz' }),
    ).toContainText('terminated');
    const terminated = await openEmployee(page, 'Sofia Díaz');
    await expect(
        terminated.getByRole('region', { name: 'Service access' }),
    ).toHaveCount(0);
    await expect(
        terminated.getByRole('button', { name: /Actions for/ }),
    ).toHaveCount(0);
    await expect(terminated.getByRole('link')).toHaveCount(0);
});

test('an owner reviews an edited role and retries a lost confirmation without creating another copy', async ({
    page,
}) => {
    await password(page, 'directory@example.test');
    await page.getByRole('link', { name: 'Casa Norte' }).click();
    await page.getByRole('link', { name: 'Roles', exact: true }).click();
    const button = (name: string) =>
        page.getByRole('button', { name, exact: true });
    await button('New role').click();
    await page.getByLabel('Service access', { exact: true }).check();
    await expect(button('Review role')).toBeDisabled();
    await page.getByLabel('Selected branches').check();
    await expect(button('Review role')).toBeDisabled();
    await page.getByLabel('Centro').check();
    await button('Review role').click();
    await expect(
        page.getByText('Service access / Centro', { exact: true }),
    ).toBeVisible();
    await button('Edit choices').click();
    await expect(page.getByLabel('Role name')).toHaveValue(
        'Service access / Centro',
    );
    await page
        .getByLabel('All branches. Includes current and future branches.')
        .check();
    await button('Review role').click();
    await expect(
        page.getByRole('heading', { name: 'Service access / All branches' }),
    ).toBeVisible();
    await button('Edit choices').click();
    await page.getByLabel('Role name').fill('Weekend team');
    await button('Review role').click();
    await expect(
        page.getByRole('heading', { name: 'Weekend team' }),
    ).toBeVisible();
    await page.route(
        '**/roles',
        async (route) => {
            const response = await route.fetch();
            expect(response.ok()).toBeTruthy();
            await route.abort();
        },
        { times: 1 },
    );
    await button('Create separate role').click();
    await expect(button('Retry creation')).toBeVisible();
    await page.reload();
    await button('Retry creation').click();
    await expect(
        page.getByRole('heading', { name: /Weekend team #\d+/ }),
    ).toBeVisible();
    await expect(
        page.locator('summary').filter({ hasText: 'Weekend team' }),
    ).toHaveCount(1);
});

test('completing Dashboard recovery also signs in to account settings', async ({
    page,
    context,
}) => {
    await password(page, 'cancel@example.test');
    await expect(page).toHaveURL('/two-factor-challenge');
    expect(
        (await context.cookies()).some(({ name }) =>
            name.startsWith('__Host-mechero_dashboard'),
        ),
    ).toBe(false);
    await expect(page.getByLabel('Authenticator code')).toBeVisible();
    await page
        .getByRole('button', { name: 'Use a recovery code', exact: true })
        .click();
    await page.getByLabel('Recovery code').fill('wrong-code');
    await page
        .getByRole('button', { name: 'Verify code', exact: true })
        .click();
    await expect(page.getByRole('alert')).toContainText(/recovery code/i);
    await expect(page.getByLabel('Recovery code')).toHaveValue('');
    await page.getByLabel('Recovery code').fill('browser-recovery-code');
    await page
        .getByRole('button', { name: 'Verify code', exact: true })
        .click();
    await expect(
        page.getByRole('heading', { name: 'Choose a restaurant' }),
    ).toBeVisible();
    await expect(page.getByText(/No restaurants are available/)).toBeVisible();
    expect(
        (await context.cookies()).some(({ name }) =>
            name.startsWith('__Host-mechero_dashboard'),
        ),
    ).toBe(false);
    await page.goto('/settings/profile');
    await expect(page).toHaveURL(/\/settings\/profile$/);
});

function authenticatorCode() {
    return execFileSync(
        'php',
        [
            '-r',
            'require "vendor/autoload.php"; echo (new PragmaRX\\Google2FA\\Google2FA)->getCurrentOtp("JBSWY3DPEHPK3PXP");',
        ],
        { encoding: 'utf8' },
    );
}

test('a superseded Dashboard challenge returns to the original directory after fresh sign-in', async ({
    page,
    context,
}) => {
    await page.goto('/casa-nube/employees');
    await submitPassword(page, 'ordering@example.test');
    await expect(page.getByLabel('Authenticator code')).toBeVisible();

    const settings = await context.newPage();
    await settings.goto('/login');
    await submitPassword(settings, 'ordering@example.test');
    await expect(settings.getByLabel('Authenticator code')).toBeVisible();
    const attempt = settings.locator('input[name="attempt"]');
    const current = await attempt.inputValue();

    const verify = async () => {
        await page.getByRole('button', { name: 'Use a recovery code' }).click();
        await page.getByLabel('Recovery code').fill('browser-recovery-code');
        await page.getByRole('button', { name: 'Verify code' }).click();
    };
    await verify();
    await expect(page).toHaveURL(
        '/login?dashboard=1&restaurant=casa-nube&section=employees',
    );
    await settings.reload();
    await expect(attempt).toHaveValue(current);
    await submitPassword(page, 'ordering@example.test');
    await verify();
    await expect(page).toHaveURL('/casa-nube/employees');
    await expect(page.getByRole('searchbox')).toBeVisible();
});

test('the browser completes configured TOTP after fresh password proof', async ({
    page,
}) => {
    await password(page, 'totp@example.test');
    await expect(page.getByLabel('Authenticator code')).toBeVisible();
    await page.getByLabel('Authenticator code').fill(authenticatorCode());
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
    await page.goto('/login');
    await page
        .getByRole('button', { name: 'Sign in with a passkey', exact: true })
        .click();
    await expect(page).toHaveURL(/\/two-factor-challenge$/);
    const settings = await context.request.get('/settings/teams', {
        maxRedirects: 0,
    });
    expect(settings.status()).toBe(302);
    await page.getByLabel('Authenticator code').fill(authenticatorCode());
    await page
        .getByRole('button', { name: 'Verify code', exact: true })
        .click();
    await expect(page).toHaveURL(/\/settings\/teams$/);
    await page.goto('/dashboard');
    await expect(
        page.getByRole('heading', { name: 'Choose a restaurant' }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Log out' }).click();
    await expect(page).toHaveURL('/');
    await page.goto('/dashboard#pair=012345ABCDEF');
    let sentPairing = false;
    page.on('request', (request) => {
        if (
            request.url().includes('012345ABCDEF') ||
            request.postData()?.includes('012345ABCDEF')
        )
            sentPairing = true;
    });
    const assertion = page.waitForRequest('**/passkeys/login?dashboard=1');
    await page
        .getByRole('button', { name: 'Sign in with a passkey', exact: true })
        .click();
    await assertion;
    await expect(page).toHaveURL('/two-factor-challenge');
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
    const pairing = page.getByText(
        'Select the restaurant for this shared terminal.',
    );
    await expect(pairing).toBeVisible();
    expect(sentPairing).toBe(false);
    await page.goto('/dashboard');
    await expect(
        page.getByRole('heading', { name: 'Choose a restaurant' }),
    ).toBeVisible();
    await expect(pairing).toHaveCount(0);
});

test('blocked account deletion leaves unsaved edits in another tab intact', async ({
    page,
    context,
}) => {
    await page.goto('/settings/profile');
    await submitPassword(page, 'blocked-deletion@example.test');
    await page.getByRole('button', { name: 'Delete account' }).click();

    const profile = await context.newPage();
    await profile.goto('/settings/profile');
    await profile.locator('#email').fill('changed-email@example.test');
    await profile.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(profile.getByText('Resend verification email')).toBeVisible();
    await profile.locator('#name').fill('Unsaved name');

    const dialog = page.getByRole('dialog');
    await dialog.locator('#password').fill('password');
    await dialog.getByRole('button', { name: 'Delete account' }).click();
    await expect(
        page.getByRole('heading', { name: 'Verify your email' }),
    ).toBeVisible();
    await expect(profile.locator('#name')).toBeEditable();
    await expect(profile.locator('#name')).toHaveValue('Unsaved name');
});

test('deleting an account reviews both employments and signs out other browsers', async ({
    page,
    browser,
}) => {
    const other = await browser.newPage({
        baseURL: 'https://localhost:8123',
        ignoreHTTPSErrors: true,
    });
    for (const tab of [page, other]) {
        await tab.goto('/settings/profile');
        await tab.getByLabel('Email address').fill('deleting@example.test');
        await tab.locator('#password').fill('password');
        await tab.locator('button[type=submit]').click();
        await expect(tab).toHaveURL(/\/settings\/profile$/);
    }
    const dashboard = await page.context().newPage();
    await dashboard.goto('/dashboard');
    await expect(
        dashboard.getByRole('heading', { name: 'Choose a restaurant' }),
    ).toBeVisible();
    const open = page.getByRole('button', { name: 'Delete account' });
    await open.click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByRole('listitem')).toHaveText([
        'Casa Solactive',
        'Casa Rojainactive',
    ]);
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await open.click();
    const submit = dialog.getByRole('button', { name: 'Delete account' });
    await dialog.locator('#password').fill('incorrect');
    await submit.click();
    await expect(dialog.getByRole('alert')).toContainText('Could not verify');
    await expect(dialog.locator('#password')).toHaveValue('');
    await expect(dashboard).toHaveURL('/dashboard');
    await dialog.locator('#password').fill('password');
    await submit.click();
    await expect(page).toHaveURL('https://localhost:8123/');
    await expect(dashboard).toHaveURL('/login?dashboard=1');
    await other.reload();
    await expect(other).toHaveURL(/\/login$/);
    await other.close();
});

test('an inactive employee can leave from account settings while keeping another restaurant', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('Email address').fill('leaving@example.test');
    await page.locator('#password').fill('password');
    await page.locator('button[type=submit]').click();
    const leave = page.getByRole('link', {
        name: 'Leave restaurant: Café Sur',
    });
    await leave.click();
    await expect(page.getByText('Inactive → Terminated')).toBeVisible();
    await expect(page.getByText(/Alma Reyes · Employee #/)).toBeVisible();
    await expect(page.locator('textarea')).toHaveCount(0);
    await page.getByRole('link', { name: 'Cancel' }).click();
    await leave.click();
    const submit = page.getByRole('button', { name: 'Leave restaurant' });
    const password = page.getByLabel('Your account password');
    await password.fill('wrong');
    await submit.click();
    await expect(page.getByRole('alert')).toContainText('Could not verify');
    await expect(password).toHaveValue('');
    await password.fill('password');
    await submit.click();
    await expect(
        page.getByRole('link', { name: 'Leave restaurant: Casa Norte' }),
    ).toBeVisible();
    await expect(leave).toHaveCount(0);
    await expect(page.getByText('You left Café Sur.')).toBeVisible();
});

test('restored Dashboard access offers fresh sign-in from Teams and the chooser', async ({
    page,
}) => {
    await password(page, 'directory@example.test');
    await page.getByRole('link', { name: 'Casa Norte' }).click();
    await page.getByRole('link', { name: 'Employees', exact: true }).click();
    await openEmployee(page, 'Ana Cruz');
    await page.getByRole('link', { name: /Reactivation for Ana Cruz/ }).click();
    await page.getByRole('checkbox', { name: /People lead/ }).check();
    await page.getByRole('button', { name: 'Review roles' }).click();
    await page.getByRole('button', { name: 'Send request' }).click();
    await expect(page.getByText(/^Expires /)).toBeVisible();
    await page.goto('/dashboard');
    await page.getByRole('button', { name: 'Log out' }).click();
    await expect(page).toHaveURL('/');
    await password(page, 'ana@example.test');
    await page.getByRole('link', { name: 'Account and teams' }).click();
    await page
        .getByRole('link', { name: 'Review reactivation at Casa Norte' })
        .click();
    await page.getByRole('button', { name: 'Accept reactivation' }).click();
    await expect(page.getByText('Reactivation accepted')).toBeVisible();
    await page.getByText('Back to teams').click();
    const restart = page.getByRole('button', {
        name: 'Log out and sign in again',
    });
    await expect(restart).toBeVisible();
    await expect(
        page.getByRole('link', { name: /Dashboard.*Casa Norte/ }),
    ).toHaveCount(0);
    await page.goto('/dashboard');
    await expect(page.getByText('Casa Norte')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Casa Norte' })).toHaveCount(0);
    await restart.click();
    await expect(page).toHaveURL(/\/login\?/);
    await submitPassword(page, 'ana@example.test');
    await expect(page).toHaveURL('/casa-norte/dashboard');
});

test('an inactive employee can accept replacement roles after a branch closes without extending the deadline', async ({
    page,
}) => {
    await password(page, 'directory@example.test');
    await page.getByRole('link', { name: 'Café Sur' }).click();
    await page.getByRole('link', { name: 'Employees', exact: true }).click();
    await openEmployee(page, 'Inés Mora');
    await page
        .getByRole('link', { name: /Reactivation for Inés Mora/ })
        .click();
    const review = page.getByRole('button', { name: 'Review roles' });
    await expect(review).toBeDisabled();
    const patio = page.getByRole('checkbox', { name: /Patio team/ });
    await patio.check();
    await review.click();
    await page.getByRole('button', { name: 'Send request' }).click();
    const expiry = page.getByText(/^Expires /);
    await expect(expiry).toBeVisible();
    const deadline = await expiry.innerText();
    const resend = page.getByRole('button', { name: 'Resend request' });
    await expect(resend).toBeEnabled();
    execFileSync('php', [
        '-r',
        `
        $db = new PDO('sqlite:'.getenv('MECHERO_BROWSER_DATABASE'));
        $db->exec("UPDATE branches SET closed_at = CURRENT_TIMESTAMP WHERE slug = 'cafe-patio'");
    `,
    ]);
    await page.reload();
    await expect(page.getByRole('alert')).toContainText('closed');
    await expect(patio).toBeDisabled();
    await expect(resend).toBeDisabled();
    await expect(
        page.getByRole('button', { name: 'Cancel request' }),
    ).toBeEnabled();
    await page.getByRole('checkbox', { name: /Floor team/ }).check();
    await review.click();
    await expect(
        page.getByText(/Includes current and future branches/),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Replace roles' }).click();
    await expect(resend).toBeEnabled();
    await expect(expiry).toHaveText(deadline);
    await page.goto('/dashboard');
    await page.getByRole('button', { name: 'Log out' }).click();
    await expect(page).toHaveURL('/');
    await page.goto('/service');
    await submitPassword(page, 'returning@example.test');
    await expect(page.getByText(/No branches are available/)).toBeVisible();
    await password(page, 'returning@example.test');
    await page.getByRole('link', { name: 'Account and teams' }).click();
    await page
        .getByRole('link', { name: 'Review reactivation at Café Sur' })
        .click();
    await expect(page.getByText(/Requested by Rosa López/)).toBeVisible();
    await expect(
        page.getByText('Dashboard: No access · Service: Included'),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Accept reactivation' }).click();
    await expect(page.getByText('Reactivation accepted')).toBeVisible();
    await page.getByText('Back to teams').click();
    await page.getByRole('link', { name: /Service.*Café Sur/ }).click();
    await expect(page).toHaveURL(/\/service-login\?restaurant=cafe-sur$/);
    await submitPassword(page, 'returning@example.test');
    await expect(
        page.getByRole('link', { name: 'Garden at Café Sur' }),
    ).toBeVisible();
});

test('a recipient reviews the full offer before explicitly accepting in account settings', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('Email address').fill('recipient@example.test');
    await page.locator('#password').fill('password');
    await page.locator('button[type=submit]').click();
    await page
        .getByRole('link', { name: 'Review invitation from Café Sur' })
        .click();
    await expect(page.getByText('Invited by Rosa López')).toBeVisible();
    await expect(
        page.getByText(/Includes current and future branches/),
    ).toBeVisible();
    await expect(
        page.getByText('Dashboard: No access · Service: Included'),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Accept invitation' }).click();
    await expect(page.getByText('Invitation accepted')).toBeVisible();
    await page.getByText('Back to teams').click();
    await expect(
        page.locator('[data-test="team-row"]').filter({ hasText: 'Café Sur' }),
    ).toBeVisible();
    await expect(page.getByText('Review invitation')).toHaveCount(0);
});

test('a successful password change signs out Settings, Dashboard and personal Service tabs until fresh sign-in', async ({
    page,
    context,
}) => {
    const email = 'password-change@example.test';
    await page.setViewportSize({ width: 360, height: 640 });
    await page.goto('/login');
    await submitPassword(page, email);
    await expect(page).toHaveURL('/settings/teams');
    await page.goto('/settings/security');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Confirm password' }).click();
    await expect(page).toHaveURL('/settings/security');

    const dashboard = await context.newPage();
    await dashboard.goto('/dashboard');
    const restaurant = dashboard.getByRole('link', { name: 'Casa Rosa' });
    await expect(restaurant).toBeVisible();
    const service = await context.newPage();
    await service.goto('/service-login');
    await submitPassword(service, email);
    const serviceSignOut = service.getByRole('button', {
        name: 'Sign out of Service',
    });
    await expect(serviceSignOut).toBeVisible();

    const changePassword = async (current: string) => {
        await page.locator('#current_password').fill(current);
        await page.locator('#password').fill('new-password');
        await page.locator('#password_confirmation').fill('new-password');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
    };
    await changePassword('incorrect');
    await expect(
        page.getByText('The current password is incorrect.'),
    ).toBeVisible();
    await dashboard.reload();
    await expect(restaurant).toBeVisible();
    await service.reload();
    await expect(serviceSignOut).toBeVisible();

    await changePassword('password');
    await expect(page).toHaveURL('/login');
    await expect(
        page.getByRole('status').filter({ hasText: 'Password updated' }),
    ).toBeInViewport({ ratio: 1 });
    await expect(dashboard).toHaveURL('/login?dashboard=1');
    await expect(service).toHaveURL('/service-login');
    await page.goBack();
    await expect(page).toHaveURL('/login');
    await expect(page.locator('#current_password')).toHaveCount(0);

    await submitPassword(dashboard, email, 'new-password');
    await expect(restaurant).toBeVisible();
    await page.goto('/settings/profile');
    await expect(page.locator('#email')).toHaveValue(email);
    await service.goto('/service');
    await expect(service).toHaveURL('/service-login');
});

test('Dashboard logout ends the Fortify session across Dashboard and Settings tabs', async ({
    page,
    context,
}) => {
    await page.goto('/login');
    const login = page.waitForRequest('**/login');
    await submitPassword(page, 'test@example.com');
    expect((await login).method()).toBe('POST');
    await expect(page).toHaveURL(/\/settings\/teams$/);
    await page.goto('/dashboard');
    await page.getByRole('link', { name: 'Test restaurant' }).click();
    await expect(page.getByRole('button', { name: 'Log out' })).toBeVisible();
    const other = await context.newPage();
    await other.addInitScript(() => {
        Reflect.deleteProperty(Object.getPrototypeOf(navigator), 'locks');
    });
    await other.goto('/dashboard');
    await expect(other.getByRole('button', { name: 'Log out' })).toBeVisible();
    const settings = await context.newPage();
    await settings.goto('/settings/profile');
    await expect(settings.locator('#email')).toHaveValue('test@example.com');
    const logout = other.waitForRequest('**/logout');
    await other.getByRole('button', { name: 'Log out' }).click();
    expect((await logout).method()).toBe('POST');
    await expect(settings).toHaveURL(/\/login$/);
    await expect(other).toHaveURL('/');
    await expect(page).toHaveURL(/\/login\?dashboard=1$/);
    expect(
        (await context.cookies()).some(
            (cookie) => cookie.name === '__Host-mechero_dashboard',
        ),
    ).toBe(false);
    await page.goto('/settings/teams');
    await expect(page).toHaveURL(/\/login$/);
    await page.goto('/dashboard');
    await expect(page).toHaveURL(/\/login\?dashboard=1$/);
});

test('verification logout clears an open Settings profile', async ({
    page,
    context,
}) => {
    await password(page, 'unverified@example.test');
    await expect(
        page.getByRole('heading', { name: 'Verify your email' }),
    ).toBeVisible();
    const profile = await context.newPage();
    await profile.goto('/settings/profile');
    await expect(profile.locator('#email')).toHaveValue(
        'unverified@example.test',
    );
    await page.getByText('Sign out', { exact: true }).click();
    await expect(page).toHaveURL('/');
    await expect(profile).toHaveURL('/login');
});

test('cross-tab logout skips the unsaved edits prompt in an existing product flyout', async ({
    page,
    context,
}) => {
    await password(page, 'assignments@example.test');
    await page.getByRole('link', { name: 'Casa Cedro' }).click();
    await page.getByRole('link', { name: 'Products', exact: true }).click();
    await page
        .getByRole('button', { name: 'Chilaquiles', exact: true })
        .click();
    const editor = page.getByRole('dialog');
    await editor.getByLabel('Product name').fill('Discard these edits');
    await expect(editor.getByText(/Unsaved edits/)).toBeVisible();
    const prompts: string[] = [];
    page.on('dialog', async (dialog) => {
        prompts.push(dialog.type());
        await dialog.dismiss();
    });
    const other = await context.newPage();
    await other.goto('/dashboard');
    await other.getByRole('button', { name: 'Log out' }).click();
    await expect(other).toHaveURL('/');
    await expect(page).toHaveURL('/login?dashboard=1');
    expect(prompts).toEqual([]);
});

test('signing out in another tab discards an open product form before a new sign-in', async ({
    page,
    context,
}) => {
    await password(page, 'test@example.com');
    await page.getByRole('link', { name: 'Test restaurant' }).click();
    await page.getByRole('link', { name: 'Products', exact: true }).click();
    await page.getByRole('link', { name: 'New product' }).click();
    await page.getByLabel('Product name').fill('Stale tab draft');
    const submissions: string[] = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && request.url().endsWith('/products'))
            submissions.push(request.url());
    });
    const newer = await context.newPage();
    await newer.goto('/dashboard');
    await newer.getByRole('button', { name: 'Log out' }).click();
    await expect(newer).toHaveURL('/');
    await expect(page).toHaveURL(/\/login\?dashboard=1$/);
    await expect(page.getByLabel('Product name')).toHaveCount(0);
    await password(newer, 'test@example.com');
    await expect(
        newer.getByRole('link', { name: 'Test restaurant' }),
    ).toBeVisible();
    expect(submissions).toEqual([]);
});

test('Dashboard from account settings uses the completed account sign-in', async ({
    page,
    context,
}) => {
    await page.goto('/settings/profile');
    await page.getByLabel('Email address').fill('test@example.com');
    await page.locator('#password').fill('password');
    await page.locator('button[type=submit]').click();
    await expect(page).toHaveURL(/\/settings\/profile$/);
    const dashboard = page.getByRole('link', {
        name: 'Dashboard',
        exact: true,
    });
    await dashboard.click();
    await expect(page).toHaveURL(/\/dashboard$/);
    await expect(
        page.getByRole('heading', { name: 'Choose a restaurant' }),
    ).toBeVisible();
    const settings = await context.newPage();
    await settings.goto('/settings/profile');
    await settings.locator('[data-test="sidebar-menu-button"]').click();
    const logout = settings.waitForRequest('**/logout');
    await settings.locator('[data-test="logout-button"]').click();
    expect((await logout).method()).toBe('POST');
    await expect(settings).toHaveURL('/');
    await expect(page).toHaveURL(/\/login\?dashboard=1$/);
    await page.goto('/dashboard');
    await expect(page).toHaveURL(/\/login\?dashboard=1$/);
});

test('HTTP sign-in offers the same Dashboard destination over HTTPS before collecting credentials', async ({
    page,
    baseURL,
}) => {
    // Serve the built page on a non-loopback origin so Chromium enforces secure-context rules.
    const origin = 'http://mechero.test';
    await page.route(`${origin}/**`, async (route) => {
        const response = await route.fetch({
            url: route.request().url().replace(origin, baseURL!),
        });
        if (route.request().isNavigationRequest()) {
            await route.fulfill({
                response,
                body: (await response.text()).replaceAll(baseURL!, origin),
            });
        } else {
            await route.fulfill({ response });
        }
    });
    await page.goto(
        `${origin}/login?dashboard=1&restaurant=casa-norte&section=employees`,
    );
    await expect(
        page.getByRole('link', { name: 'Continue with HTTPS' }),
    ).toHaveAttribute('href', 'https://mechero.test/casa-norte/employees');
    await expect(page.locator('#password')).toHaveCount(0);
    await page.unrouteAll({ behavior: 'wait' });
});

test('Fortify works without Web Locks and a new sign-in clears abandoned pairing', async ({
    page,
}) => {
    await page.addInitScript(() => {
        Reflect.deleteProperty(Object.getPrototypeOf(navigator), 'locks');
    });
    await page.goto('/dashboard#pair=012345ABCDEF');
    await expect(page.getByLabel('Email address')).toBeVisible();
    await page.goto('/login?dashboard=1#pair=invalid');
    await expect(
        page.getByRole('button', { name: 'Sign in with a passkey' }),
    ).toBeEnabled();
    await submitPassword(page, 'test@example.com');
    await expect(page).toHaveURL('/dashboard');
    await expect(
        page.getByRole('link', { name: 'Test restaurant' }),
    ).toHaveAttribute('href', /\/dashboard$/);
    await page.goto('/service-login');
    await expect(page.getByRole('alert')).toContainText('Web Locks');
    await expect(
        page.getByRole('button', { name: 'Sign in', exact: true }),
    ).toBeDisabled();
});
