import { expect, test } from '@playwright/test';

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
});
