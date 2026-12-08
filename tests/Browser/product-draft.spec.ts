import { expect, test } from '@playwright/test';

test('editing waits for Save and a stale publish requires reviewing the latest draft', async ({
    page,
    context,
}) => {
    await page.goto('/login');
    await page.getByLabel('Email address').fill('test@example.com');
    await page.locator('#password').fill('password');
    await page.locator('button[type=submit]').click();
    await page.getByRole('link', { name: 'Products', exact: true }).click();
    await page.getByRole('link', { name: 'New product' }).click();
    const name = page.getByLabel('Product name');
    const price = page.getByLabel('Restaurant price ($)');
    const category = page.getByLabel('Category', { exact: true });
    const save = page.getByRole('button', { name: 'Save', exact: true });
    await name.fill('Taco al pastor');
    await page.getByRole('button', { name: 'New category' }).click();
    await page.getByLabel('New category name').fill('Tacos');
    await page.getByRole('button', { name: 'Add category' }).click();
    await expect(category.locator('option:checked')).toHaveText('Tacos');
    await price.fill('40');
    await save.click();
    await expect(
        page.getByRole('heading', { name: 'Edit product' }),
    ).toBeVisible();

    const olderTab = await context.newPage();
    await olderTab.goto(page.url());
    await expect(olderTab.getByLabel('Restaurant price ($)')).toHaveValue(
        '40.00',
    );

    await price.fill('45');
    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(
        page.url(),
        async (route) => {
            await gate;
            await route.continue();
        },
        { times: 1 },
    );
    await save.click();
    try {
        await expect(save).toBeDisabled();
        await expect(name).not.toBeEditable();
        await expect(price).not.toBeEditable();
        await expect(category).toBeDisabled();
    } finally {
        release();
    }
    await expect(price).toHaveValue('45.00');
    await expect(price).toBeEditable();
    await expect(name).toBeEditable();
    await expect(category).toBeEnabled();

    const publish = olderTab.getByRole('button', {
        name: 'Publish',
        exact: true,
    });
    await publish.click();
    await expect(olderTab.getByRole('alert')).toContainText(
        'Review the latest values',
    );
    await expect(olderTab.getByLabel('Restaurant price ($)')).toHaveValue(
        '45.00',
    );
    await publish.click();
    await expect(
        olderTab.getByRole('button', { name: 'Unpublish', exact: true }),
    ).toBeEnabled();
});
