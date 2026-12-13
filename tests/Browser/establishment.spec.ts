import { expect, test } from '@playwright/test';

test('an owner applies capacity during setup, then reviews the queued value separately from a newer draft', async ({
    page,
    context,
}) => {
    await page.setViewportSize({ width: 320, height: 680 });
    await page.goto('/casa-palma/establishment');
    await page.getByLabel('Email address').fill('capacity@example.test');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    const tables = page.getByRole('button', { name: 'Tables for centro' });
    const dialog = page.getByRole('dialog');
    const click = (name: string) =>
        dialog.getByRole('button', { name, exact: true }).click();
    const field = dialog.getByLabel('Capacity (people)');
    const row = dialog.getByRole('listitem');
    await tables.click();
    await expect(field).toHaveValue('');
    await dialog.getByLabel('Table name or number').fill('Terrace 2');
    await field.fill('100');
    await click('Save draft');
    await expect(dialog.getByRole('alert')).toHaveText(
        'Enter a whole number from 1 to 99, or leave it blank.',
    );
    await expect(field).toHaveValue('100');
    await field.fill('1');
    await click('Save draft');
    await expect(row).toContainText('Capacity: 1 person');
    await click('Edit draft');
    await field.fill('2');
    await click('Save draft');
    await click('Review');
    await expect(dialog).toContainText('Capacity: 2 people');
    await click('Apply now');
    await click('Edit capacity');
    await field.fill('4');
    await click('Save draft');
    await click('Review capacity');
    await expect(dialog).toContainText('2 people → 4 people');
    await click('Apply capacity now');
    await expect(row).toContainText('Capacity: 4 people');
    await click('Done');
    await page.getByRole('button', { name: 'Review activation' }).click();
    await click('Activate branch');
    await expect(page.getByText('Active', { exact: true })).toBeVisible();
    await tables.click();
    await click('Edit capacity');
    await expect(dialog).toContainText('Next resource cutoff only');
    await field.fill('6');
    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(
        '**/tables/*/capacity',
        async (route) => {
            await gate;
            await route.continue();
        },
        { times: 1 },
    );
    await click('Save draft');
    try {
        await expect(field).not.toBeEditable();
        await expect(
            dialog.getByRole('button', { name: 'Cancel' }),
        ).toBeDisabled();
    } finally {
        release();
    }
    await click('Review capacity');
    await expect(dialog).toContainText('4 people → 6 people');
    await expect(dialog).not.toContainText('Apply capacity now');
    await click('Queue capacity');
    await expect(row).toContainText('Queued capacity → 6 people');
    const stale = await context.newPage();
    await stale.goto(page.url());
    await stale.getByRole('button', { name: 'Tables for centro' }).click();
    await stale.getByRole('button', { name: 'Review cutoff (1)' }).click();
    await click('Remove queued capacity');
    await click('Remove queued capacity');
    await expect(row).toContainText('Draft capacity → 6 people');
    await click('Review capacity');
    await click('Queue capacity');
    await expect(row).toContainText('Queued capacity → 6 people');
    await stale
        .getByRole('button', { name: 'Apply next-period changes' })
        .click();
    await expect(stale.getByRole('alert')).toContainText('Nothing was applied');
    await stale.close();
    await click('Edit capacity');
    await field.fill('8');
    await click('Save draft');
    await expect(row).toContainText('Draft capacity → 8 people');
    await expect(row).toContainText('Capacity: 4 people');
    await click('Review capacity');
    await expect(dialog).toContainText('Replace queued capacity');
    await click('Cancel');
    expect(
        await dialog.evaluate((el) => el.scrollWidth <= el.clientWidth),
    ).toBe(true);
    await click('Review cutoff (1)');
    await expect(dialog).toContainText('Capacity: 4 people → 6 people');
    await expect(dialog).not.toContainText('8 people');
    await click('Apply next-period changes');
    await expect(row).toContainText('Capacity: 6 people');
    await expect(row).toContainText('Draft capacity → 8 people');
    await click('Edit capacity');
    await field.clear();
    await click('Save draft');
    await click('Review capacity');
    await expect(dialog).toContainText('6 people → Not set');
    await click('Queue capacity');
    await click('Review cutoff (1)');
    await expect(dialog).toContainText('Capacity: 6 people → Not set');
    await click('Apply next-period changes');
    await expect(row).toContainText('Capacity: Not set');
    await expect(row).toContainText('Active · Applied');
});

test('a mixed branch stays pending until the owner applies a table and confirms the current modes', async ({
    page,
    context,
}) => {
    await page.setViewportSize({ width: 360, height: 780 });
    await page.goto('/casa-nopal/establishment');
    await page.getByLabel('Email address').fill('launch@example.test');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    const dialog = page.getByRole('dialog');
    const modes = page.getByRole('button', {
        name: 'Service modes for centro',
    });
    const review = page.getByRole('button', { name: 'Review activation' });
    const save = dialog.getByRole('button', { name: 'Save', exact: true });
    await modes.click();
    await expect(dialog.getByRole('checkbox', { checked: true })).toHaveCount(
        0,
    );
    await dialog.getByLabel('Table service').check();
    await dialog.getByLabel('Takeaway').check();
    await save.click();
    await expect(
        page.getByText(/Apply at least one active table/),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Tables for centro' }).click();
    const name = dialog.getByLabel('Table name or number');
    await name.fill('Terrace 2');
    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(
        '**/centro/tables/draft',
        async (route) => {
            await gate;
            await route.continue();
        },
        { times: 1 },
    );
    await dialog.getByRole('button', { name: 'Save draft' }).click();
    try {
        await expect(name).not.toBeEditable();
        await expect(
            dialog.getByRole('button', { name: 'Done' }),
        ).toBeDisabled();
    } finally {
        release();
    }
    await expect(dialog.getByText('Draft · Not applied')).toBeVisible();
    await expect(name).toHaveValue('');
    await dialog.getByRole('button', { name: 'Review' }).click();
    await expect(dialog).toContainText('Terrace 2');
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await dialog.getByRole('button', { name: 'Done' }).click();
    await expect(review).toHaveCount(0);
    await page.getByRole('button', { name: 'Tables for centro' }).click();
    await dialog.getByRole('button', { name: 'Review' }).click();
    await dialog.getByRole('button', { name: 'Apply now' }).click();
    await expect(dialog).toContainText(/Active · Applied .*America\/Monterrey/);
    await dialog.getByRole('button', { name: 'Done' }).click();
    await expect(review).toBeVisible();
    const stale = await context.newPage();
    await stale.goto(page.url());
    await stale.getByRole('button', { name: 'Review activation' }).click();
    await expect(stale.getByRole('dialog')).toContainText(
        'Table service + Takeaway',
    );
    await modes.click();
    await dialog.getByLabel('Takeaway').uncheck();
    await save.click();
    await expect(dialog).toHaveCount(0);
    await stale.getByRole('button', { name: 'Activate branch' }).click();
    await expect(stale.getByRole('alert')).toContainText(
        'Branch readiness changed',
    );
    await stale.goto('/casa-nopal/menu/centro');
    await expect(stale.getByText(/not available yet/)).toBeVisible();
    await review.click();
    await expect(dialog).not.toContainText('Takeaway');
    await dialog.getByRole('button', { name: 'Activate branch' }).click();
    await expect(page.getByText('Active', { exact: true })).toBeVisible();
    await expect(modes).toHaveCount(0);
    await stale.reload();
    await expect(stale.getByText('Water')).toBeVisible();
    await expect(stale.getByText('MXN 0.00')).toBeVisible();

    await page.goto('/casa-nopal/products');
    await page.getByRole('button', { name: 'Water', exact: true }).click();
    await dialog.getByRole('button', { name: 'Full product editor' }).click();
    const unpublish = page.getByRole('button', {
        name: 'Unpublish',
        exact: true,
    });
    const publish = page.getByRole('button', { name: 'Publish', exact: true });
    await unpublish.click();
    await expect(publish).toBeEnabled();
    await stale.reload();
    await expect(
        stale.getByText('No products are available right now.'),
    ).toBeVisible();
    await stale.goto('/casa-nopal/establishment');
    const warning = stale
        .getByRole('status')
        .filter({ hasText: 'Needs attention' });
    await expect(warning).toContainText('The public menu is empty');
    await expect(warning).toContainText('This branch stays active');
    await expect(
        warning.getByRole('link', { name: 'Products' }),
    ).toHaveAttribute('href', '/casa-nopal/products');
    await publish.click();
    await expect(unpublish).toBeEnabled();
    await stale.reload();
    await expect(stale.getByText('Active', { exact: true })).toBeVisible();
    await expect(warning).toHaveCount(0);
    await stale.close();
});

test('an owner must review the whole queue again when another tab changes the next table cutoff', async ({
    page,
    context,
}) => {
    await page.setViewportSize({ width: 360, height: 740 });
    await page.goto('/casa-olivo/establishment');
    await page.getByLabel('Email address').fill('tables@example.test');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    const tables = page.getByRole('button', { name: 'Tables for centro' });
    const dialog = page.getByRole('dialog');
    const click = (name: string) =>
        dialog.getByRole('button', { name, exact: true }).click();
    await tables.click();
    await click('Change status');
    await expect(dialog).toContainText('Next resource cutoff only');
    await expect(dialog).toContainText('Active → Inactive');
    await click('Save draft');
    await expect(dialog).toContainText('Draft → Inactive');
    await click('Review status');
    await expect(dialog).toContainText('Next resource cutoff only');
    await click('Queue change');
    await expect(dialog).toContainText('No cutoff has been confirmed yet');
    await expect(dialog).toContainText('Active · Applied');
    await click('Remove queued status');
    await click('Remove from queue');
    await expect(dialog).toContainText('Draft → Inactive');
    await click('Review status');
    await click('Queue change');
    await click('Review cutoff (1)');
    await expect(dialog).toContainText('no active tables');
    await click('Cancel');
    await expect(dialog).toContainText('Active · Applied');

    const stale = await context.newPage();
    await stale.goto(page.url());
    await stale.getByRole('button', { name: 'Tables for centro' }).click();
    await stale.getByRole('button', { name: 'Review cutoff (1)' }).click();
    await click('Add table');
    await expect(dialog).toContainText('Next resource cutoff only');
    await dialog.getByLabel('Table name or number').fill('Window 4');
    await click('Save draft');
    await click('Review');
    await expect(dialog.getByRole('button', { name: 'Apply now' })).toHaveCount(
        0,
    );
    await click('Queue change');
    await click('Review cutoff (2)');
    await expect(dialog).toContainText('Active → Inactive');
    await expect(dialog).toContainText('Not applied → Active');
    await expect(dialog).not.toContainText('no active tables');
    await stale
        .getByRole('button', { name: 'Apply next-period changes' })
        .click();
    await expect(stale.getByRole('alert')).toContainText('Nothing was applied');
    await expect(stale.getByText('1 active table · 2 queued')).toBeVisible();
    await stale.close();
    await click('Apply next-period changes');
    const row = dialog.getByRole('listitem');
    await expect(row.filter({ hasText: 'Terrace 2' })).toContainText(
        /Inactive · Applied .*America\/Monterrey/,
    );
    await expect(row.filter({ hasText: 'Window 4' })).toContainText(
        /Active · Applied .*America\/Monterrey/,
    );
    await expect(dialog).not.toContainText('Review cutoff');
    await click('Done');
    await expect(
        page.getByText('1 active table', { exact: true }),
    ).toBeVisible();
});

test('an owner can rename a table immediately or at the next cutoff without applying a newer draft', async ({
    page,
    context,
}) => {
    await page.setViewportSize({ width: 320, height: 680 });
    await page.goto('/casa-laurel/establishment');
    await page.getByLabel('Email address').fill('names@example.test');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    const dialog = page.getByRole('dialog');
    const row = dialog.getByRole('listitem').first();
    const click = (name: string) =>
        dialog.getByRole('button', { name, exact: true }).click();
    const name = dialog.getByLabel('New name or number');
    const tables = page.getByRole('button', { name: 'Tables for centro' });
    await tables.click();
    const period = dialog.getByText(
        /Current period started.*America\/Monterrey/,
    );
    const startedAt = await period.innerText();
    await row.getByRole('button', { name: 'Rename' }).click();
    await expect(dialog).toContainText('apply the name now or queue it');
    await name.fill(' Window 4 ');
    await click('Save draft');
    await expect(dialog).toContainText('Another table at this branch');
    await name.fill('Patio 2');
    await click('Save draft');
    await expect(row).toContainText('Terrace 2');
    await expect(row).toContainText('Draft name → Patio 2');
    const stale = await context.newPage();
    await stale.goto(page.url());
    await stale.getByRole('button', { name: 'Tables for centro' }).click();
    await stale.getByRole('button', { name: 'Review name' }).click();
    await click('Edit name');
    await name.fill('Patio 3');
    await click('Save draft');
    await expect(row).toContainText('Draft name → Patio 3');
    await stale.getByRole('button', { name: 'Apply name now' }).click();
    await expect(stale.getByRole('alert')).toContainText('The table changed');
    await stale.close();
    await click('Review name');
    await expect(dialog).toContainText('Terrace 2');
    await expect(dialog).toContainText('Patio 3');
    const later = dialog.getByRole('radio', { name: 'At the next cutoff' });
    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(
        '**/tables/*/name/confirm',
        async (route) => {
            await gate;
            await route.continue();
        },
        { times: 1 },
    );
    await click('Apply name now');
    try {
        await expect(later).toBeDisabled();
        await expect(
            dialog.getByRole('button', { name: 'Cancel' }),
        ).toBeDisabled();
        await expect(
            dialog.getByRole('button', { name: 'Apply name now' }),
        ).toHaveText('Applying');
    } finally {
        release();
    }
    await expect(row).toContainText(/Renamed .*America\/Monterrey/);
    await expect(row).toContainText('Active · Applied');
    await expect(row).not.toContainText('Terrace 2');
    expect(await period.innerText()).toBe(startedAt);
    await row.getByRole('button', { name: 'Rename' }).click();
    await name.fill('Garden');
    await click('Save draft');
    await click('Review name');
    await later.check();
    await click('Queue name');
    await expect(row).toContainText('Queued name → Garden');
    await row.getByRole('button', { name: 'Change status' }).click();
    await click('Save draft');
    await click('Review status');
    await click('Queue change');
    await expect(row).toContainText('Queued → Inactive');
    await row.getByRole('button', { name: 'Rename' }).click();
    await name.fill('Courtyard');
    await click('Save draft');
    await click('Review name');
    await expect(dialog).toContainText('will still replace');
    await later.check();
    await expect(
        dialog.getByRole('button', { name: 'Replace queued name' }),
    ).toBeVisible();
    await click('Cancel');
    await click('Remove queued name');
    await expect(dialog).toContainText('Your newer draft will stay in place');
    await click('Cancel');
    expect(
        await dialog.evaluate((el) => el.scrollWidth <= el.clientWidth),
    ).toBe(true);
    await click('Done');
    await page.getByRole('button', { name: 'Work areas for centro' }).click();
    await click('Review cutoff (1)');
    await expect(dialog).toContainText('Patio 3 → Garden');
    await expect(dialog).toContainText('Active → Inactive');
    await expect(dialog).not.toContainText('Courtyard');
    await click('Apply next-period changes');
    await expect(dialog.getByRole('status')).toContainText(
        'All queued changes applied',
    );
    await click('Done');
    await tables.click();
    await expect(row).toContainText('Garden');
    await expect(row).toContainText('Inactive · Applied');
    await expect(row).toContainText('Draft name → Courtyard');
    await expect(row).not.toContainText('Queued');
    await row.getByRole('button', { name: 'Change status' }).click();
    await click('Save draft');
    await expect(row).toContainText('Draft → Active');
    await click('Discard status draft');
    await click('Discard status draft');
    await expect(row).not.toContainText('Draft → Active');
    await expect(row).toContainText('Draft name → Courtyard');
});

test('an owner moves a table into a queued physical zone and must empty it before deletion', async ({
    page,
    context,
}) => {
    await page.setViewportSize({ width: 320, height: 680 });
    await page.goto('/casa-roble/establishment');
    await page.getByLabel('Email address').fill('zones@example.test');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    const dialog = page.getByRole('dialog');
    const click = (name: string) =>
        dialog.getByRole('button', { name, exact: true }).click();
    const name = dialog.getByLabel('Zone name');
    const zones = page.getByRole('button', {
        name: 'Physical zones for centro',
    });
    await zones.click();
    await expect(dialog).toContainText('No physical zones yet');
    await click('Add zone');
    await name.fill('Garden');
    await click('Save draft');
    await expect(dialog).toContainText('Draft → Garden');
    const stale = await context.newPage();
    await stale.goto(page.url());
    await stale
        .getByRole('button', { name: 'Physical zones for centro' })
        .click();
    await stale.getByRole('button', { name: 'Review', exact: true }).click();
    await click('Edit draft');
    await name.fill('Courtyard');
    await click('Save draft');
    await expect(dialog).toContainText('Draft → Courtyard');
    await stale.getByRole('button', { name: 'Apply now' }).click();
    await expect(stale.getByRole('alert')).toContainText(
        'The establishment changed',
    );
    await stale.close();
    await click('Review');
    await dialog.getByRole('radio', { name: 'At the next cutoff' }).check();
    await click('Queue change');
    await expect(dialog).toContainText('Queued → Courtyard');
    await click('Tables');
    await click('Assign zone');
    const destination = dialog.getByRole('radio', { name: /Courtyard/ });
    await destination.check();
    await expect(dialog).toContainText('Next resource cutoff only');
    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(
        '**/tables/*/zone/draft',
        async (route) => {
            await gate;
            await route.continue();
        },
        { times: 1 },
    );
    await click('Save draft');
    try {
        await expect(destination).toBeDisabled();
        await expect(
            dialog.getByRole('button', { name: 'Cancel' }),
        ).toBeDisabled();
    } finally {
        release();
    }
    await click('Review move');
    await expect(dialog).toContainText('Next resource cutoff only');
    await expect(dialog.getByRole('button', { name: 'Apply now' })).toHaveCount(
        0,
    );
    await click('Queue change');
    await expect(dialog).toContainText('1 table · 1 zone');
    await click('Zones');
    await click('Remove from queue');
    await expect(dialog).toContainText('will block the cutoff');
    await click('Remove from queue');
    await click('Review cutoff (1)');
    await expect(dialog.getByRole('alert')).toContainText('Cannot apply');
    await expect(
        dialog.getByRole('button', { name: 'Apply next-period changes' }),
    ).toBeDisabled();
    await click('Cancel');
    await click('Review');
    await dialog.getByRole('radio', { name: 'At the next cutoff' }).check();
    await click('Queue change');
    await click('Review cutoff (2)');
    await expect(dialog).toContainText('No zone → Courtyard');
    await expect(dialog).toContainText(
        'Physical zone · Not applied → Courtyard',
    );
    expect(
        await dialog.evaluate((el) => el.scrollWidth <= el.clientWidth),
    ).toBe(true);
    await click('Apply next-period changes');
    await expect(dialog.getByRole('status')).toContainText(
        'All queued changes applied',
    );
    await expect(dialog.getByRole('listitem')).toContainText('Terrace 2');
    await click('Delete');
    await expect(dialog).toContainText('Move all tables out');
    await expect(
        dialog.getByRole('button', { name: 'Save draft' }),
    ).toHaveCount(0);
    await click('Cancel');
    await click('Tables');
    await expect(dialog).toContainText(/Moved .*America\/Monterrey/);
    await click('Move table');
    await dialog.getByRole('radio', { name: 'No zone' }).check();
    await click('Save draft');
    await click('Review move');
    await click('Apply now');
    await expect(dialog).toContainText('No zone · Active');
    await click('Zones');
    await click('Delete');
    await click('Save draft');
    await click('Review');
    await click('Delete zone now');
    await expect(dialog).toContainText('No physical zones yet');
    await expect(dialog.getByRole('status')).toContainText(
        /Zone deleted at .*America\/Monterrey/,
    );
    await click('Done');
    await expect(
        page.getByText('1 active table', { exact: true }),
    ).toBeVisible();
});

test('the owner reviews tables and work areas together and can keep a separate draft for the next cutoff', async ({
    page,
    context,
}) => {
    await page.setViewportSize({ width: 360, height: 740 });
    await page.goto('/casa-pino/establishment');
    await page.getByLabel('Email address').fill('areas@example.test');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    const dialog = page.getByRole('dialog');
    const click = (name: string) =>
        dialog.getByRole('button', { name, exact: true }).click();
    const areas = page.getByRole('button', { name: 'Work areas for centro' });
    const name = dialog.getByLabel('Work area name');
    await areas.click();
    await expect(dialog).toContainText('No work areas yet');
    await click('Add work area');
    await name.fill('Kitchen');
    await expect(dialog).toContainText('apply this draft now after review');
    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(
        '**/centro/work-areas/draft',
        async (route) => {
            await gate;
            await route.continue();
        },
        { times: 1 },
    );
    await click('Save draft');
    try {
        await expect(name).not.toBeEditable();
        await expect(dialog.getByLabel('Inactive')).toBeDisabled();
        await expect(
            dialog.getByRole('button', { name: 'Cancel' }),
        ).toBeDisabled();
    } finally {
        release();
    }
    await expect(dialog).toContainText('Draft → Kitchen · Active');
    await expect(dialog.getByRole('status')).toHaveText(
        'Work area draft saved.',
    );
    await expect(dialog.getByRole('button', { name: 'Done' })).toBeInViewport();
    await click('Review');
    await click('Apply now');
    await expect(dialog).toContainText(/Active · Applied .*America\/Monterrey/);
    await click('Done');
    await page.getByRole('button', { name: 'Review activation' }).click();
    await click('Activate branch');
    await expect(page.getByText('Active', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Tables for centro' }).click();
    await click('Add table');
    await dialog.getByLabel('Table name or number').fill('Terrace');
    await click('Save draft');
    await click('Review');
    await click('Queue change');
    await expect(dialog).toContainText('Queued → Active');
    await click('Done');
    const stale = await context.newPage();
    await stale.goto(page.url());
    await stale.getByRole('button', { name: 'Tables for centro' }).click();
    await stale.getByRole('button', { name: 'Review cutoff (1)' }).click();
    await areas.click();
    await click('Edit');
    await expect(dialog).toContainText('Next resource cutoff only');
    await name.fill('Cold kitchen');
    await dialog.getByLabel('Inactive').check();
    await click('Save draft');
    await click('Review');
    await expect(dialog).toContainText('Kitchen · Active');
    await expect(dialog).toContainText('Cold kitchen · Inactive');
    await click('Queue change');
    await expect(dialog).toContainText('Queued → Cold kitchen · Inactive');
    await expect(dialog).toContainText('1 table · 1 work area');
    await stale
        .getByRole('button', { name: 'Apply next-period changes' })
        .click();
    await expect(stale.getByRole('alert')).toContainText('Nothing was applied');
    await stale.close();
    await click('Edit');
    await name.fill('Bakery');
    await click('Save draft');
    await click('Review');
    await expect(dialog).toContainText('Replace the queued change?');
    await click('Cancel');
    await click('Review cutoff (2)');
    await expect(dialog).toContainText('Terrace');
    await expect(dialog).toContainText(
        'Kitchen · Active → Cold kitchen · Inactive',
    );
    await expect(dialog).not.toContainText('Bakery');
    expect(
        await dialog.evaluate(
            (element) => element.scrollWidth <= element.clientWidth,
        ),
    ).toBe(true);
    await click('Apply next-period changes');
    await expect(dialog).toContainText(
        /Inactive · Applied .*America\/Monterrey/,
    );
    await expect(dialog).toContainText('Draft → Bakery · Inactive');
    await expect(dialog.getByRole('status')).toContainText(
        'All queued changes applied.',
    );
    await click('Done');
    await expect(
        page.getByText('1 active table', { exact: true }),
    ).toBeVisible();
});

test('the owner can assign a product on a narrow screen and must repair a missing work area before applying the cutoff', async ({
    page,
    context,
}) => {
    await page.setViewportSize({ width: 320, height: 680 });
    await page.goto('/casa-cedro/establishment');
    await page.getByLabel('Email address').fill('assignments@example.test');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    const dialog = page.getByRole('dialog');
    const click = (name: string) =>
        dialog.getByRole('button', { name, exact: true }).click();
    const assignments = page.getByRole('button', {
        name: 'Product assignments for centro',
    });
    const stations = page.getByRole('button', {
        name: 'Work areas for centro',
    });
    const search = dialog.getByRole('searchbox');
    await assignments.click();
    await search.fill('pizza');
    await expect(dialog).toContainText('No matching products');
    await search.fill('horchata');
    await click('Assign');
    await expect(dialog).toContainText('apply this draft now after review');
    const bar = dialog.getByRole('radio', { name: /Bar #/ });
    await bar.check();
    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(
        '**/centro/area-assignments/draft',
        async (route) => {
            await gate;
            await route.continue();
        },
        { times: 1 },
    );
    await click('Save draft');
    try {
        await expect(bar).toBeDisabled();
        await expect(
            dialog.getByRole('button', { name: 'Cancel' }),
        ).toBeDisabled();
        await expect(
            dialog.getByRole('button', { name: 'Save draft' }),
        ).toHaveText('Saving');
    } finally {
        release();
    }
    await expect(dialog).toContainText('Draft → Bar');
    await expect(dialog).toContainText('Unassigned');
    await click('Review');
    await click('Apply now');
    await expect(dialog).toContainText(/Applied .*America\/Monterrey/);
    await click('Done');
    await page.getByRole('button', { name: 'Review activation' }).click();
    await click('Activate branch');
    await expect(page.getByText('Active', { exact: true })).toBeVisible();
    await stations.click();
    await click('Add work area');
    await dialog.getByLabel('Work area name').fill('Juice bar');
    await click('Save draft');
    await click('Review');
    await click('Queue change');
    await expect(dialog).toContainText('Queued → Juice bar');
    await click('Done');
    await assignments.click();
    await search.fill('Horchata');
    await click('Edit');
    await expect(dialog).toContainText('Next resource cutoff only');
    await dialog.getByRole('radio', { name: /Juice bar/ }).check();
    await expect(dialog).toContainText('must take effect together');
    await click('Save draft');
    await click('Review');
    await click('Queue change');
    await expect(dialog).toContainText('Queued → Juice bar');
    await expect(dialog).toContainText('1 work area · 1 product assignment');
    const stale = await context.newPage();
    await stale.goto(page.url());
    await stale.getByRole('button', { name: 'Tables for centro' }).click();
    await stale.getByRole('button', { name: 'Review cutoff (2)' }).click();
    await expect(stale.getByRole('dialog')).toContainText(
        /Bar #\d+ → Juice bar/,
    );
    await click('Done');
    await stations.click();
    await click('Remove from queue');
    await expect(dialog).toContainText('will block the cutoff');
    await click('Remove from queue');
    await click('Review cutoff (1)');
    await expect(dialog.getByRole('alert')).toContainText('Cannot apply');
    await expect(
        dialog.getByRole('button', { name: 'Apply next-period changes' }),
    ).toBeDisabled();
    await stale
        .getByRole('button', { name: 'Apply next-period changes' })
        .click();
    await expect(stale.getByRole('alert')).toContainText('Nothing was applied');
    await stale.close();
    await click('Cancel');
    await click('Review');
    await click('Queue change');
    await click('Review cutoff (2)');
    await expect(dialog).toContainText('Horchata');
    expect(
        await dialog.evaluate((el) => el.scrollWidth <= el.clientWidth),
    ).toBe(true);
    await click('Apply next-period changes');
    await expect(dialog.getByRole('status')).toContainText(
        'All queued changes applied',
    );
    await click('Done');
    await assignments.click();
    await search.fill('Horchata');
    await expect(dialog).toContainText('Juice bar');
    await expect(dialog).not.toContainText('Queued →');
    await click('Edit');
    await dialog.getByRole('radio', { name: 'Unassigned' }).check();
    await click('Save draft');
    await expect(dialog).toContainText('Draft → Unassigned');
    await click('Review');
    await click('Queue change');
    await click('Review cutoff (1)');
    await expect(dialog).toContainText(/Juice bar #\d+ → Unassigned/);
    await click('Apply next-period changes');
    await expect(dialog.getByRole('status')).toContainText(
        'All queued changes applied',
    );
    await expect(dialog.getByRole('listitem')).toContainText('Unassigned');
});

test('an owner must re-enter a price when another tab changes the currency', async ({
    page,
    context,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/casa-lima/establishment');
    await page.getByLabel('Email address').fill('profile@example.test');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    const region = page.getByRole('button', { name: /Regional settings/ });
    await expect(region).toBeVisible();
    const editor = await context.newPage();
    await editor.goto('/casa-lima/products/new');
    await expect(editor.getByLabel('Restaurant price')).toBeDisabled();
    await region.click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Country').selectOption('MX');
    await expect(dialog.getByLabel('Default language')).toHaveValue('es');
    await expect(dialog.getByLabel('Currency')).toHaveValue('');
    await dialog.getByLabel('Currency').selectOption('MXN');
    await dialog.getByLabel('Clock').selectOption('24');
    await dialog.getByRole('button', { name: 'Save' }).click();
    await expect(region).toContainText('Mexico · MXN');
    await editor.reload();
    await editor.getByLabel('Product name').fill('Soda');
    await editor.getByLabel('Restaurant price (MXN)').fill('25');
    await region.click();
    await dialog.getByLabel('Currency').selectOption('KWD');
    await dialog.getByRole('button', { name: 'Save' }).click();
    await expect(region).toContainText('Mexico · KWD');
    await editor.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(editor.getByText(/restaurant now uses KWD/)).toBeVisible();
    const price = editor.getByLabel('Restaurant price (KWD)');
    await expect(price).toHaveValue('');
    await price.fill('1.125');
    await editor.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(
        editor.getByRole('heading', { name: 'Edit product' }),
    ).toBeVisible();
    await expect(price).toHaveValue('1.125');
    await page.reload();
    await region.click();
    await expect(dialog.getByLabel('Currency')).toBeDisabled();
    await expect(dialog.getByLabel('Clock')).toHaveValue('24');
});

test('an owner can complete a branch profile in stages without opening the branch', async ({
    page,
    context,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/casa-miel/establishment');
    await page.getByLabel('Email address').fill('hours@example.test');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    const dialog = page.getByRole('dialog');
    const save = dialog.getByRole('button', { name: 'Save', exact: true });
    await page.getByRole('button', { name: /Regional settings/ }).click();
    await dialog.getByLabel('Country').selectOption('MX');
    await dialog.getByLabel('Currency').selectOption('MXN');
    await save.click();
    await expect(dialog).toHaveCount(0);
    await page.getByRole('button', { name: /Contact and fiscal/ }).click();
    await expect(dialog.getByLabel('Restaurant email')).toHaveValue('');
    await dialog.getByLabel('Restaurant email').fill('casa@example.test');
    await dialog.getByLabel('Tax ID').fill('FISCAL-012');
    await save.click();
    await expect(page.getByText('casa@example.test')).toBeVisible();
    const stale = await context.newPage();
    await stale.goto(page.url());
    await stale
        .getByRole('button', { name: 'Weekly hours for centro' })
        .click();
    await stale.getByLabel('Monday').selectOption('closed');
    const details = page.getByRole('button', {
        name: 'Branch details for centro',
    });
    await details.click();
    await expect(dialog.getByLabel('Local time zone')).toHaveValue('');
    await expect(dialog.getByLabel('Branch email')).toHaveValue('');
    await dialog.getByLabel('City or locality').fill('Monterrey');
    await dialog
        .getByLabel('Street address or directions')
        .fill('Mercado del Norte, stall 12');
    await save.click();
    await expect(
        page.getByText('Missing: time zone, weekly hours'),
    ).toBeVisible();
    await stale.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(stale.getByRole('alert')).toContainText(
        'The establishment changed',
    );
    await expect(stale.getByRole('dialog')).toHaveCount(0);
    await stale.close();
    await details.click();
    await dialog
        .getByLabel('Local time zone')
        .selectOption('America/Monterrey');
    await save.click();
    await expect(page.getByText('Missing: weekly hours')).toBeVisible();
    const hours = page.getByRole('button', { name: 'Weekly hours for centro' });
    await hours.click();
    await dialog.getByLabel('Sunday').selectOption('closed');
    await dialog.getByLabel('Monday').selectOption('periods');
    await dialog.getByLabel('Monday start 1').fill('09:00');
    await dialog.getByLabel('Monday end 1').fill('14:00');
    await dialog.getByRole('button', { name: 'Add period for Monday' }).click();
    await dialog.getByLabel('Monday start 2').fill('18:00');
    await dialog.getByLabel('Monday end 2').fill('23:00');
    await dialog.getByRole('button', { name: /Copy Monday/ }).click();
    await dialog
        .getByRole('combobox', { name: 'Saturday' })
        .selectOption('all_day');
    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(
        '**/branches/centro/hours',
        async (route) => {
            await gate;
            await route.continue();
        },
        { times: 1 },
    );
    await save.click();
    try {
        await expect(dialog.getByLabel('Monday start 1')).not.toBeEditable();
        await expect(
            dialog.getByRole('combobox', { name: 'Monday' }),
        ).toBeDisabled();
        await expect(
            dialog.getByRole('button', { name: 'Add period for Monday' }),
        ).toBeDisabled();
    } finally {
        release();
    }
    await expect(page.getByText('Profile complete')).toBeVisible();
    await expect(
        page.getByText('Select at least one service mode.'),
    ).toBeVisible();
    await expect(page.getByText(/Publish a priced item/)).toBeVisible();
    await expect(page.getByText('Setup pending')).toBeVisible();
    await page.reload();
    await hours.click();
    await expect(dialog.getByLabel('Friday end 2')).toHaveValue('23:00');
    await expect(dialog.getByLabel('Sunday')).toHaveValue('closed');
    await expect(dialog.getByLabel('Saturday')).toHaveValue('all_day');
    await expect(
        dialog.getByRole('button', { name: 'Cancel' }),
    ).toBeInViewport();
    expect(
        await dialog.evaluate(
            (element) => element.scrollWidth <= element.clientWidth,
        ),
    ).toBe(true);
});

test('the owner withdraws the whole restaurant and reviews staff changes before allowing setup and then Service', async ({
    page,
    context,
}) => {
    test.setTimeout(90_000);
    await page.setViewportSize({ width: 320, height: 680 });
    await page.goto('/casa-azahar/establishment');
    await page.getByLabel('Email address').fill('withdrawal@example.test');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    const dialog = page.getByRole('dialog');
    const password = dialog.getByLabel('Your account password');
    const checkbox = dialog.getByRole('checkbox');
    const confirm = async (action: string) => {
        await password.fill('password');
        await checkbox.check();
        await dialog.getByRole('button', { name: action }).click();
    };
    const withdraw = page.getByRole('button', { name: 'Withdraw restaurant' });
    const reactivate = page.getByRole('button', {
        name: 'Reactivate restaurant',
    });
    await withdraw.click();
    await expect(dialog).toContainText('Casa Azahar /casa-azahar');
    await expect(dialog).toContainText('Active → Suspended');
    await expect(dialog).toContainText('Plaza /plaza');
    await expect(dialog).toContainText('Invitations: 1');
    expect(
        await dialog.evaluate((el) => el.scrollWidth <= el.clientWidth),
    ).toBe(true);
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    const other = await context.newPage();
    await other.goto('/casa-azahar/menu/centro');
    await expect(other.getByText('Water')).toBeVisible();
    await withdraw.click();
    await confirm('Withdraw restaurant');
    await expect(reactivate).toBeVisible();
    await expect(page.getByRole('button', { name: 'Add branch' })).toHaveCount(
        0,
    );
    await other.reload();
    await expect(
        other.getByText('This restaurant is unavailable.'),
    ).toBeVisible();
    await expect(other.getByText('Water')).toHaveCount(0);

    await reactivate.click();
    await expect(dialog).toContainText('Active staff (3)');
    await expect(dialog).toContainText('Elena Ruiz Owner');
    await dialog.locator('summary').first().click();
    await expect(dialog.getByText('Access Service').first()).toBeVisible();
    expect(
        await dialog.evaluate((el) => el.scrollWidth <= el.clientWidth),
    ).toBe(true);
    await other.goto('/casa-azahar/employees');
    await other.getByRole('button', { name: 'Lina Ortiz, employee #' }).click();
    await other
        .getByRole('link', { name: /Manage roles for Lina Ortiz/ })
        .click();
    await other.getByRole('button', { name: 'Remove role' }).click();
    await expect(other.getByText('Role removed.')).toBeVisible();
    await confirm('Reactivate restaurant');
    await expect(page.getByRole('alert')).toContainText(
        'Restaurant details or access changed',
    );
    await reactivate.click();
    await expect(dialog).toContainText('No roles assigned');
    await expect(password).toHaveValue('');
    await expect(checkbox).not.toBeChecked();
    // The tab resumes after the write commits, before Inertia receives the new revision.
    await page.route('**/establishment/reactivate', async (route) => {
        const response = await route.fetch();
        const recheck = page.waitForResponse(
            (result) =>
                result.url().endsWith('/dashboard-auth/session') &&
                result.request().method() === 'GET',
        );
        await page.evaluate(() =>
            document.dispatchEvent(new Event('visibilitychange')),
        );
        expect((await recheck).status()).toBe(412);
        await route.fulfill({ response });
    });
    await confirm('Reactivate restaurant');
    await expect(page.getByText('Service suspended')).toBeVisible();
    await expect(
        page.getByText('Restaurant reactivated for setup.', { exact: false }),
    ).toBeVisible();
    await other.goto('/casa-azahar/menu/centro');
    await expect(
        other.getByText('This branch is temporarily out of service.'),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Review reactivation' }).click();
    await expect(dialog).not.toContainText('Lina Ortiz');
    await expect(dialog).toContainText('Mateo Cruz');
    await checkbox.check();
    await dialog.getByRole('button', { name: 'Reactivate branch' }).click();
    await expect(page.getByText('Service available')).toBeVisible();
    await other.reload();
    await expect(other.getByText('Water')).toBeVisible();
    await other.close();
});

test('the owner confirms closure, reopens for setup and reviews current Service access before restoring the menu', async ({
    page,
    context,
}) => {
    test.setTimeout(90_000);
    await page.setViewportSize({ width: 320, height: 680 });
    await page.goto('/casa-mirto/establishment');
    await page.getByLabel('Email address').fill('closure@example.test');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    const close = (slug: string) =>
        page.getByRole('button', { name: `Close branch /${slug}` });
    const dialog = page.getByRole('dialog');
    const password = dialog.getByLabel('Your account password');
    const checkbox = dialog.getByRole('checkbox');
    const submit = dialog.getByRole('button', {
        name: 'Close branch',
    });
    await close('plaza').click();
    await expect(dialog).toContainText('Plaza /plaza');
    const other = await context.newPage();
    await other.goto(page.url());
    await other
        .getByRole('button', { name: 'Make plaza headquarters' })
        .click();
    await other.getByRole('button', { name: 'Change headquarters' }).click();
    await expect(
        other.getByRole('button', { name: 'Close branch /centro' }),
    ).toBeVisible();
    await password.fill('password');
    await checkbox.check();
    await submit.click();
    await expect(page.getByRole('alert')).toContainText(
        'Review the latest branch details',
    );
    await expect(close('plaza')).toHaveCount(0);
    await close('centro').click();
    await expect(dialog).toContainText('Active → Closed');
    await expect(password).toHaveValue('');
    await password.fill('wrong');
    await checkbox.check();
    await submit.click();
    await expect(dialog.getByRole('alert')).toContainText(
        'Could not verify your account',
    );
    await expect(password).toHaveValue('');
    await expect(checkbox).not.toBeChecked();
    expect(
        await dialog.evaluate((el) => el.scrollWidth <= el.clientWidth),
    ).toBe(true);
    await other.goto('/casa-mirto/menu/centro');
    await expect(other.getByText('Water')).toBeVisible();
    await password.fill('password');
    await checkbox.check();
    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(
        '**/centro/close',
        async (route) => {
            await gate;
            await route.continue();
        },
        { times: 1 },
    );
    await submit.click();
    try {
        await expect(submit).toBeDisabled();
        await expect(submit).toHaveText('Closing');
        await expect(password).not.toBeEditable();
        await expect(checkbox).toBeDisabled();
        await expect(
            dialog.getByRole('button', { name: 'Cancel' }),
        ).toBeDisabled();
        await page.keyboard.press('Escape');
        await expect(dialog).toBeVisible();
    } finally {
        release();
    }
    await expect(dialog).toHaveCount(0);
    await expect(
        page.getByRole('button', { name: 'Edit name for centro' }),
    ).toHaveCount(0);
    await expect(page.getByRole('heading', { name: 'Plaza' })).toBeVisible();
    await other.reload();
    await expect(other.getByText('This branch is closed.')).toBeVisible();
    await expect(other.getByText('Water')).toHaveCount(0);
    const closed = page.getByRole('region', { name: 'Closed branches' });
    const reopen = closed.getByRole('button', {
        name: 'Reopen branch /centro',
    });
    await reopen.click();
    await expect(dialog).toContainText('Closed → Suspended');
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await reopen.click();
    await dialog.getByRole('button', { name: 'Reopen branch' }).click();
    await expect(closed).toHaveCount(0);
    await expect(page.getByText('Service suspended')).toBeVisible();
    await other.reload();
    await expect(
        other.getByText('This branch is temporarily out of service.'),
    ).toBeVisible();
    await expect(other.getByText('Water')).toHaveCount(0);

    const review = page.getByRole('button', { name: 'Review reactivation' });
    const activate = dialog.getByRole('button', { name: 'Reactivate branch' });
    await review.click();
    await expect(dialog.getByRole('listitem')).toHaveCount(3);
    await expect(dialog).toContainText('Lina Ortiz');
    await expect(activate).toBeDisabled();
    await checkbox.check();
    await other.goto('/casa-mirto/employees');
    await other.getByRole('button', { name: 'Lina Ortiz, employee #' }).click();
    await other
        .getByRole('link', { name: /Manage roles for Lina Ortiz/ })
        .click();
    await other.getByRole('button', { name: 'Remove role' }).click();
    await expect(other.getByText('Role removed.')).toBeVisible();
    await activate.click();
    await expect(page.getByRole('alert')).toContainText('Service access');
    await review.click();
    await expect(checkbox).not.toBeChecked();
    await expect(dialog.getByRole('listitem')).toHaveCount(2);
    await expect(dialog).not.toContainText('Lina Ortiz');
    await expect(dialog).toContainText('Rosa Vidal');
    await expect(dialog).toContainText('Mateo Cruz');
    expect(
        await dialog.evaluate((el) => el.scrollWidth <= el.clientWidth),
    ).toBe(true);
    await checkbox.check();
    await activate.click();
    await expect(page.getByText('Service available')).toBeVisible();
    await other.goto('/casa-mirto/menu/centro');
    await expect(other.getByText('Water')).toBeVisible();
    await other.close();
});

test('an owner creates pending branches and an older confirmation cannot replace the new headquarters', async ({
    page,
    context,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/settings/teams');
    await page.getByLabel('Email address').fill('founder@example.test');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    await page.getByRole('button', { name: 'New restaurant' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Restaurant name').fill('La Parrilla');
    await dialog.getByLabel('Restaurant slug').fill('parrilla');
    await dialog.getByLabel('First branch slug').fill('centro');
    await dialog.getByRole('button', { name: 'Create restaurant' }).click();
    await expect(
        page.getByRole('link', { name: /Dashboard.*La Parrilla/ }),
    ).toBeVisible();

    await page.goto('/parrilla/establishment');
    await page.getByLabel('Email address').fill('founder@example.test');
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    const branches = page.getByRole('region', { name: 'Branches' });
    await expect(branches).toContainText('Headquarters');
    await branches.getByRole('button', { name: 'Add branch' }).click();
    const slug = dialog.getByLabel('Permanent branch slug');
    await slug.fill('centro');
    await dialog.getByRole('button', { name: 'Add branch' }).click();
    await expect(dialog).toContainText('already been taken');
    await slug.fill('plaza');
    await dialog.getByRole('checkbox').uncheck();
    await dialog.getByLabel('Branch name').fill('Plaza');

    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(
        '**/establishment/branches',
        async (route) => {
            await gate;
            await route.continue();
        },
        { times: 1 },
    );
    await dialog.getByRole('button', { name: 'Add branch' }).click();
    try {
        await expect(slug).not.toBeEditable();
        await expect(dialog.getByLabel('Branch name')).not.toBeEditable();
        await expect(dialog.getByRole('checkbox')).toBeDisabled();
    } finally {
        release();
    }
    await expect(branches.getByText('Setup pending')).toHaveCount(2);
    await branches.getByRole('button', { name: 'Add branch' }).click();
    await slug.fill('west');
    await dialog.getByRole('button', { name: 'Add branch' }).click();
    await expect(branches.getByText('Setup pending')).toHaveCount(3);
    const stale = await context.newPage();
    await stale.goto(page.url());
    await stale.getByRole('button', { name: 'Make west headquarters' }).click();
    await branches
        .getByRole('button', { name: 'Make plaza headquarters' })
        .click();
    await dialog.getByRole('button', { name: 'Change headquarters' }).click();
    await expect(branches.getByRole('listitem').first()).toContainText('Plaza');
    await stale.getByRole('button', { name: 'Change headquarters' }).click();
    await expect(stale.getByRole('alert')).toContainText(
        'The establishment changed',
    );
    await expect(stale.getByRole('dialog')).toHaveCount(0);
    await expect(stale.locator('main li').first()).toContainText('Plaza');
    await stale.close();

    await page.getByRole('button', { name: 'Rename restaurant' }).click();
    await dialog.getByLabel('Restaurant name').fill('La Casa');
    await dialog.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(
        page.getByText(
            'Updated the name for /centro, /west. Menu links are unchanged.',
        ),
    ).toBeVisible();
    await expect(
        branches.getByRole('heading', { name: 'Plaza' }),
    ).toBeVisible();
    await page.reload();
    await expect(
        branches.getByRole('heading', { name: 'La Casa' }),
    ).toHaveCount(2);
    await expect(page.getByText(/Updated the name/)).toHaveCount(0);
});
