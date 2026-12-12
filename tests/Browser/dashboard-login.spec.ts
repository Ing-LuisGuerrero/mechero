import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';

async function password(page: Page, email: string) {
    await page.goto('/dashboard-login');
    await submitPassword(page, email);
}

async function submitPassword(page: Page, email: string) {
    await page.getByLabel('Email address').fill(email);
    await page.locator('#password').fill('password');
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

test('an employee directory link survives sign-in when another tab requests a different restaurant', async ({
    page,
    context,
}) => {
    await page.goto('/casa-norte/employees');
    const other = await context.newPage();
    await other.goto('/casa-verde/roles');
    await submitPassword(page, 'directory@example.test');
    await expect(page).toHaveURL(/\/casa-norte\/employees$/);
    await expect(page.getByText('Elena Díaz', { exact: true })).toBeVisible();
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
    await expect(profile.getByText('Centro')).toBeVisible();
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
            name: 'Sign out of Dashboard',
        });
        await expect(signOut).toHaveText('Sign out');
        await signOut.tap();
        await expect(page).toHaveURL(/\/dashboard-login$/);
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

test('resuming Dashboard hides a revoked directory and refreshes the restaurant list without signing out', async ({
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

    for (const tab of [page, picker]) {
        await tab.evaluate(() =>
            document.dispatchEvent(new Event('visibilitychange')),
        );
    }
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
    await expect(offer).toContainText('permanently closed');
    await expect(offer.getByText('Resend')).toHaveCount(0);
    await expect(offer.getByText('Cancel invitation')).toBeEnabled();
    const deadline = await offer.locator('time').getAttribute('datetime');
    expect(deadline).toBeTruthy();
    await offer.getByText('Change role').click();
    await offer.getByRole('combobox').click();
    await page.getByRole('option', { name: /Floor team/ }).click();
    await offer.getByText('Save role').click();
    await expect(offer.getByText('Resend')).toBeEnabled();
    await expect(offer).not.toContainText('permanently closed');
    await expect(offer.locator('time')).toHaveAttribute('datetime', deadline!);
});

test('an owner can change and resend a pending invitation without extending its deadline', async ({
    page,
    context,
}) => {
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
    await expect(page.getByRole('alert')).toContainText('Assignments changed');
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
    await openEmployee(page, 'Eva Luna');
    await page.getByRole('link', { name: /Manage roles for Eva Luna/ }).click();
    await expect(
        page
            .getByRole('article')
            .getByText('Terrace (permanently closed), Garden'),
    ).toBeVisible();
    await expect(page.getByRole('button', { name: 'Remove role' })).toHaveCount(
        2,
    );
    await expect(
        page.getByText(/still have access through another role/),
    ).toHaveCount(0);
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
            role.getByText('Terrace (permanently closed), Garden', {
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

test('pending sign-in can be cancelled, restarted and completed with recovery without authenticating the account', async ({
    page,
    context,
}) => {
    await password(page, 'cancel@example.test');
    await expect(page.getByLabel('Authenticator code')).toBeVisible();
    expect(
        (await context.cookies()).find(
            (cookie) => cookie.name === '__Host-mechero_dashboard_pending',
        )?.httpOnly,
    ).toBe(true);
    expect(
        (await context.cookies()).some(
            (cookie) => cookie.name === '__Host-mechero_dashboard',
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
            (cookie) => cookie.name === '__Host-mechero_dashboard_pending',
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
        cookies.find((cookie) => cookie.name === '__Host-mechero_dashboard')
            ?.httpOnly,
    ).toBe(true);
    expect(
        cookies.some(
            (cookie) => cookie.name === '__Host-mechero_dashboard_pending',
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
            (cookie) => cookie.name === '__Host-mechero_dashboard_pending',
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
            (cookie) => cookie.name === '__Host-mechero_dashboard_passkey',
        ),
    ).toBe(false);
    await expect(
        page.getByRole('button', { name: 'Sign in', exact: true }),
    ).toBeEnabled();
});

test('the selector hides at the server deadline and reopening requires fresh sign-in', async ({
    page,
}) => {
    await password(page, 'idle@example.test');
    await expect(
        page.getByRole('button', { name: 'Sign out of Dashboard' }),
    ).toBeVisible();
    // Move only this fixture close to its real database deadline.
    execFileSync('php', [
        '-r',
        `
        $db = new PDO('sqlite:'.getenv('MECHERO_BROWSER_DATABASE'));
        $db->exec("UPDATE dashboard_sessions SET idle_expires_at = strftime('%Y-%m-%d %H:%M:%f', 'now', '+2 seconds') WHERE user_id = (SELECT id FROM users WHERE email = 'idle@example.test')");
    `,
    ]);
    await page.reload();
    await expect(
        page.getByRole('button', { name: 'Sign out of Dashboard' }),
    ).toBeVisible();
    await page.mouse.move(50, 100, { steps: 10 });
    await expect(page).toHaveURL(/\/dashboard-login$/);
    await page.goto('/dashboard');
    await expect(page).toHaveURL(/\/dashboard-login$/);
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
    await dialog.locator('#password').fill('password');
    await submit.click();
    await expect(page).toHaveURL('https://localhost:8123/');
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
        $db->exec("UPDATE branches SET permanently_closed_at = CURRENT_TIMESTAMP WHERE slug = 'cafe-patio'");
    `,
    ]);
    await page.reload();
    await expect(page.getByRole('alert')).toContainText('permanently closed');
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
    await page.goto('/service');
    await submitPassword(page, 'returning@example.test');
    await expect(page.getByText(/No branches are available/)).toBeVisible();
    await page.goto('/login');
    await page.getByLabel('Email address').fill('returning@example.test');
    await page.locator('#password').fill('password');
    await page.locator('button[type=submit]').click();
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

test('visible input renews Dashboard and sign-out closes its tabs without logging out the account', async ({
    page,
    context,
}) => {
    await page.goto('/login');
    await page.getByLabel('Email address').fill('test@example.com');
    await page.locator('#password').fill('password');
    await page.locator('button[type=submit]').click();
    await expect(page).toHaveURL(/\/settings\/teams$/);
    await password(page, 'test@example.com');
    await page.getByRole('link', { name: 'Test restaurant' }).click();
    const other = await context.newPage();
    await other.goto('/dashboard');
    await expect(
        other.getByRole('button', { name: 'Sign out of Dashboard' }),
    ).toBeVisible();
    await expect(other.locator('body')).toHaveJSProperty('inert', false);
    const reports: string[] = [];
    other.on('request', (request) => {
        if (request.url().endsWith('/dashboard-auth/session'))
            reports.push(request.method());
    });
    await other.mouse.move(30, 100, { steps: 8 });
    await other.evaluate(() =>
        document.dispatchEvent(new Event('click', { bubbles: true })),
    );
    expect(reports).not.toContain('POST');
    const report = other.waitForResponse(
        (response) =>
            response.url().endsWith('/dashboard-auth/session') &&
            response.request().method() === 'POST',
    );
    await other.keyboard.press('Tab');
    expect((await report).status()).toBe(200);
    await other.getByRole('button', { name: 'Sign out of Dashboard' }).click();
    await expect(other).toHaveURL(/\/dashboard-login$/);
    await expect(page).toHaveURL(/\/dashboard-login$/);
    expect(
        (await context.cookies()).some(
            (cookie) => cookie.name === '__Host-mechero_dashboard',
        ),
    ).toBe(false);
    await page.goto('/settings/teams');
    await expect(page).toHaveURL(/\/settings\/teams$/);
    await page.goto('/dashboard');
    await expect(page).toHaveURL(/\/dashboard-login$/);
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
    const submissions: string[] = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && request.url().endsWith('/products'))
            submissions.push(request.url());
    });
    const newer = await context.newPage();
    await password(newer, 'test@example.com');
    await expect(
        newer.getByRole('link', { name: 'Test restaurant' }),
    ).toBeVisible();
    await expect(page).toHaveURL(/\/dashboard-login$/);
    await expect(page.getByLabel('Product name')).toHaveCount(0);
    expect(submissions).toEqual([]);
    await newer.reload();
    await expect(
        newer.getByRole('link', { name: 'Test restaurant' }),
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
