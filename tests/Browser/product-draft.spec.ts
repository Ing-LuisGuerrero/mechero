import { expect, test } from '@playwright/test';

test('editing waits for Save and a stale publish requires reviewing the latest draft', async ({
    page,
    context,
}) => {
    await page.goto('/login?dashboard=1');
    await page.getByLabel('Email address').fill('test@example.com');
    await page.locator('#password').fill('password');
    await page.locator('button[type=submit]').click();
    await page.getByRole('link', { name: 'Test restaurant' }).click();
    await page.getByRole('link', { name: 'Products', exact: true }).click();
    await page.getByRole('link', { name: 'New product' }).click();
    const name = page.getByLabel('Product name');
    const price = page.getByLabel('Restaurant price (MXN)');
    const category = page.getByLabel('Category', { exact: true });
    const save = page.getByRole('button', { name: 'Save', exact: true });
    await name.fill('Taco al pastor');
    await page.getByRole('button', { name: 'New category' }).click();
    await page.getByLabel('New category name').fill('Tacos');
    await page.getByRole('button', { name: 'Add category' }).click();
    await expect(category.locator('option:checked')).toHaveText('Tacos');
    await price.fill('40');
    await expect(page.getByLabel('Requires preparation')).toBeChecked();
    await page.getByLabel('Requires preparation').uncheck();
    await save.click();
    await expect(
        page.getByRole('heading', { name: 'Edit product' }),
    ).toBeVisible();

    const olderTab = await context.newPage();
    await olderTab.goto(page.url());
    await expect(olderTab.getByLabel('Requires preparation')).not.toBeChecked();
    await expect(olderTab.getByLabel('Restaurant price (MXN)')).toHaveValue(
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
        await expect(page.getByLabel('Requires preparation')).toBeDisabled();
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
    await expect(olderTab.getByLabel('Restaurant price (MXN)')).toHaveValue(
        '45.00',
    );
    await publish.click();
    await expect(
        olderTab.getByRole('button', { name: 'Unpublish', exact: true }),
    ).toBeEnabled();
});

test('catalog filters and the brief keep saves, publication and unsaved inputs separate', async ({
    page,
    context,
}) => {
    test.setTimeout(90_000);
    await page.goto('/login?dashboard=1');
    await page.getByLabel('Email address').fill('test@example.com');
    await page.locator('#password').fill('password');
    await page.locator('button[type=submit]').click();
    await page.getByRole('link', { name: 'Test restaurant' }).click();
    await page.getByRole('link', { name: 'Products', exact: true }).click();
    await expect(page).toHaveURL(/\/products$/);
    const catalogURL = page.url();
    let editorURL = '';
    for (const [name, category, price, description] of [
        ['Brief taco', 'Brief food', '40', 'Pork and pineapple'],
        ['Brief platter', 'Brief food', '9', 'Grilled vegetables'],
        ['Brief soda', 'Brief drinks', '18', 'Citrus and lime'],
    ]) {
        await page.getByRole('link', { name: 'New product' }).click();
        await page.getByLabel('Product name').fill(name);
        await page
            .getByRole('button', { name: 'New category', exact: true })
            .click();
        await page.getByLabel('New category name').fill(category);
        await page
            .getByRole('button', { name: 'Add category', exact: true })
            .click();
        await expect(
            page
                .getByLabel('Category', { exact: true })
                .locator('option:checked'),
        ).toHaveText(category);
        await page.getByLabel('Restaurant price (MXN)').fill(price);
        await page.getByLabel('Description (optional)').fill(description);
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(
            page.getByRole('heading', { name: 'Edit product' }),
        ).toBeVisible();
        if (name === 'Brief taco') {
            editorURL = page.url();
            await page
                .getByRole('button', { name: 'Publish', exact: true })
                .click();
            await expect(
                page.getByRole('button', { name: 'Unpublish', exact: true }),
            ).toBeEnabled();
        }
        await page
            .getByRole('link', { name: 'Products', exact: true })
            .last()
            .click();
    }

    await page
        .getByRole('searchbox', { name: 'Search products' })
        .fill('Citrus');
    await expect(
        page.getByRole('button', { name: 'Brief soda', exact: true }),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Brief taco', exact: true }),
    ).toHaveCount(0);
    await page
        .getByRole('button', { name: 'Clear filters', exact: true })
        .click();
    await page.getByRole('button', { name: 'Category', exact: true }).click();
    await page
        .getByRole('menuitemcheckbox', { name: 'Brief food', exact: true })
        .click();
    await page
        .getByRole('menuitemcheckbox', { name: 'Brief drinks', exact: true })
        .click();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button', { name: /^Brief / })).toHaveCount(3);
    await page
        .getByRole('button', {
            name: 'Remove category: Brief drinks',
            exact: true,
        })
        .click();
    await expect(
        page.getByRole('button', { name: 'Brief soda', exact: true }),
    ).toHaveCount(0);
    await page
        .getByRole('button', { name: 'Publication status', exact: true })
        .click();
    await page
        .getByRole('menuitemcheckbox', { name: 'Published', exact: true })
        .click();
    await page.keyboard.press('Escape');
    await expect(
        page.getByRole('button', { name: 'Brief platter', exact: true }),
    ).toHaveCount(0);
    await page
        .getByRole('button', { name: 'Clear filters', exact: true })
        .click();
    await page
        .getByRole('button', { name: 'Saved price', exact: true })
        .click();
    const foodRows = page
        .locator('tbody')
        .filter({ hasText: 'Brief food' })
        .getByRole('button');
    await expect(foodRows).toHaveText(['Brief platter', 'Brief taco']);
    await page
        .getByRole('button', { name: 'Saved price', exact: true })
        .click();
    await expect(foodRows).toHaveText(['Brief taco', 'Brief platter']);
    await page
        .getByRole('searchbox', { name: 'Search products' })
        .fill('Brief food does not exist');
    await expect(
        page.getByRole('heading', { name: 'No matching products' }),
    ).toBeVisible();
    await page
        .getByRole('button', { name: 'Clear filters', exact: true })
        .first()
        .click();

    await page.getByRole('button', { name: 'Brief taco', exact: true }).click();
    const sheet = page.getByRole('dialog', { name: 'Brief taco', exact: true });
    const price = sheet.getByLabel('Saved price (MXN)');
    for (const viewport of [
        { width: 1280, height: 600 },
        { width: 320, height: 568 },
        { width: 844, height: 390 },
    ]) {
        await page.setViewportSize(viewport);
        const title = sheet.getByRole('heading', { name: 'Brief taco' });
        await title.scrollIntoViewIfNeeded();
        const close = sheet.getByRole('button', { name: 'Close', exact: true });
        await expect(close).toHaveCount(1);
        await expect(close).toBeInViewport();
        const footer = sheet.locator('footer');
        const initialFooter = (await footer.boundingBox())!;
        expect(initialFooter.height).toBeLessThan(90);
        await sheet.getByLabel('Product name').focus();
        await page.keyboard.press('Tab');
        await page.keyboard.press('Tab');
        await page.keyboard.press('Tab');
        await expect(sheet.getByLabel('Requires preparation')).toBeFocused();
        await page.keyboard.press('Tab');
        await expect(sheet.getByLabel('Description (optional)')).toBeFocused();
        await sheet
            .getByText('Saving won’t change the public menu.')
            .scrollIntoViewIfNeeded();
        await expect(title).not.toBeInViewport();
        await expect(close).not.toBeInViewport();
        await expect(
            sheet.getByRole('button', { name: 'Cancel', exact: true }),
        ).toBeInViewport();
        await expect(
            sheet.getByRole('button', { name: 'Save', exact: true }),
        ).toBeInViewport();
        expect((await footer.boundingBox())!.y).toBe(initialFooter.y);
    }
    await page.setViewportSize({ width: 1280, height: 900 });
    await price.fill('44.50');
    await page.goBack();
    await expect(
        page.getByRole('heading', { name: 'Edit product' }),
    ).toBeVisible();
    await page.goForward();
    await expect(sheet).toBeVisible();
    await expect(price).toHaveValue('44.50');
    await sheet.getByRole('button', { name: 'Published · read only' }).click();
    await expect(sheet.getByText('MXN 40.00', { exact: true })).toBeVisible();
    await expect(
        sheet.getByRole('button', { name: 'Publish', exact: true }),
    ).toBeDisabled();
    await sheet
        .getByRole('button', { name: 'Quick edit', exact: true })
        .click();
    await expect(price).toHaveValue('44.50');
    await page.keyboard.press('Escape');
    await expect(
        page.getByRole('heading', { name: 'Discard unsaved edits?' }),
    ).toBeVisible();
    await page
        .getByRole('button', { name: 'Keep editing', exact: true })
        .click();
    await expect(price).toHaveValue('44.50');
    await sheet.getByRole('button', { name: 'Close', exact: true }).click();
    await expect(
        page.getByRole('heading', { name: 'Discard unsaved edits?' }),
    ).toBeVisible();
    await page
        .getByRole('button', { name: 'Keep editing', exact: true })
        .click();
    await expect(price).toHaveValue('44.50');

    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(
        editorURL,
        async (route) => {
            await gate;
            await route.continue();
        },
        { times: 1 },
    );
    await sheet.getByRole('button', { name: 'Save', exact: true }).click();
    try {
        await expect(price).not.toBeEditable();
        await expect(sheet.getByLabel('Product name')).not.toBeEditable();
        await expect(
            sheet.getByLabel('Category', { exact: true }),
        ).toBeDisabled();
    } finally {
        release();
    }
    await expect(
        sheet.getByText('Saved in the catalog. Public menus are unchanged.'),
    ).toBeVisible();
    await expect(
        sheet.getByRole('button', { name: 'Save', exact: true }),
    ).toBeDisabled();
    await sheet.getByRole('button', { name: 'Published · read only' }).click();
    await expect(sheet.getByText('MXN 40.00', { exact: true })).toBeVisible();
    await sheet
        .getByRole('button', { name: 'Quick edit', exact: true })
        .click();
    await price.fill('47.25');
    await sheet.getByRole('button', { name: 'Choose save action' }).click();
    await expect(
        page.getByRole('menuitemradio', { name: /^Save Keep/ }),
    ).toBeChecked();
    await page.getByRole('menuitemradio', { name: /^Save & publish/ }).click();
    await expect(page.getByRole('dialog')).toHaveCount(1);
    await expect(
        sheet.getByText('Unpublished changes', { exact: true }),
    ).toBeVisible();
    await page.setViewportSize({ width: 320, height: 740 });
    let releasePublication!: () => void;
    const publicationGate = new Promise<void>((resolve) => {
        releasePublication = resolve;
    });
    await page.route(
        editorURL,
        async (route) => {
            await publicationGate;
            await route.continue();
        },
        { times: 1 },
    );
    await sheet
        .getByRole('button', { name: 'Save & publish', exact: true })
        .click();
    try {
        await expect(
            sheet.getByRole('button', { name: 'Save & publish', exact: true }),
        ).toBeDisabled();
        await expect(
            sheet.getByRole('button', { name: 'Cancel', exact: true }),
        ).toBeVisible();
        const controls = await sheet
            .locator('footer button')
            .evaluateAll((buttons) =>
                buttons.map((button) => {
                    const box = button.getBoundingClientRect();
                    return { left: box.left, right: box.right };
                }),
            );
        for (const control of controls) {
            expect(control.left).toBeGreaterThanOrEqual(0);
            expect(control.right).toBeLessThanOrEqual(320);
        }
    } finally {
        releasePublication();
    }
    await expect(
        sheet.getByText(
            'Published. Active branch menus now show this version.',
        ),
    ).toBeVisible();
    await expect(
        sheet.getByRole('button', { name: 'Save', exact: true }),
    ).toBeDisabled();
    await expect(
        sheet.getByRole('button', { name: 'Quick edit', exact: true }),
    ).toBeFocused();
    await expect(price).toHaveValue('47.25');
    await page.setViewportSize({ width: 1280, height: 900 });
    await expect(page.getByRole('dialog')).toHaveCount(1);
    await sheet.getByRole('button', { name: 'Published · read only' }).click();
    await expect(sheet.getByText('MXN 47.25', { exact: true })).toBeVisible();
    await sheet
        .getByRole('button', { name: 'Quick edit', exact: true })
        .click();

    await price.fill('50');
    await sheet.getByRole('button', { name: 'Choose save action' }).click();
    await page.getByRole('menuitemradio', { name: /^Save & publish/ }).click();
    const other = await context.newPage();
    await other.goto(editorURL);
    await other.getByLabel('Restaurant price (MXN)').fill('65');
    await other.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(other.getByLabel('Restaurant price (MXN)')).toHaveValue(
        '65.00',
    );
    await sheet
        .getByRole('button', { name: 'Save & publish', exact: true })
        .click();
    await expect(sheet.getByRole('alert')).toContainText('The draft changed');
    await expect(price).toHaveValue('50');
    await page.goBack();
    await expect(
        page.getByRole('heading', { name: 'Edit product' }),
    ).toBeVisible();
    await page.goForward();
    await expect(sheet).toBeVisible();
    await expect(price).toHaveValue('50');
    await expect(sheet.getByRole('alert')).toContainText('The draft changed');
    await expect(
        sheet.getByRole('button', { name: 'Save', exact: true }),
    ).toBeDisabled();
    await sheet
        .getByRole('button', { name: 'Discard edits & load latest' })
        .click();
    await expect(price).toHaveValue('65.00');
    await sheet.getByRole('button', { name: 'Published · read only' }).click();
    await expect(sheet.getByText('MXN 47.25', { exact: true })).toBeVisible();
    await sheet.getByRole('button', { name: 'Publish', exact: true }).click();
    await expect(sheet.getByText('MXN 65.00', { exact: true })).toBeVisible();
    await expect(page.getByRole('dialog')).toHaveCount(1);
    await sheet
        .getByRole('button', { name: 'Quick edit', exact: true })
        .click();
    await price.fill('70');
    await sheet.getByRole('button', { name: 'Full product editor' }).click();
    await page
        .getByRole('button', { name: 'Save & open', exact: true })
        .click();
    await expect(page).toHaveURL(editorURL);
    await expect(page.getByLabel('Restaurant price (MXN)')).toHaveValue(
        '70.00',
    );
    await page.goto(catalogURL);
    await page.getByRole('button', { name: 'Brief taco', exact: true }).click();
    await price.fill('80');
    await sheet.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(sheet).toHaveCount(0);
    await page.getByRole('button', { name: 'Brief taco', exact: true }).click();
    await expect(price).toHaveValue('70.00');
    await sheet.getByRole('button', { name: 'Cancel', exact: true }).click();
    await page.setViewportSize({ width: 390, height: 844 });
    const tableBox = (await page.getByRole('table').boundingBox())!;
    const priceBox = (await page
        .getByRole('columnheader', { name: 'Saved price' })
        .boundingBox())!;
    expect(priceBox.x + priceBox.width).toBeGreaterThan(
        tableBox.x + tableBox.width - 3,
    );
    await page
        .getByRole('searchbox', { name: 'Search products' })
        .fill(
            'Taco al pastor con piña asada cebolla cilantro y salsa de la casa para compartir con toda la familia',
        );
    const badgeBox = (await page
        .getByRole('button', { name: /^Remove search:/ })
        .boundingBox())!;
    expect(badgeBox.x + badgeBox.width).toBeLessThanOrEqual(390);
    await page.getByRole('button', { name: /^Remove search:/ }).click();
    await page.getByRole('button', { name: 'Category', exact: true }).click();
    await page
        .getByRole('menuitemcheckbox', { name: 'Brief food', exact: true })
        .click();
    await page.keyboard.press('Escape');
    await page.getByRole('button', { name: 'Brief taco', exact: true }).click();
    const sheetBox = (await sheet.boundingBox())!;
    expect(sheetBox.width).toBe(390);
    await sheet
        .getByLabel('Category', { exact: true })
        .selectOption({ label: 'Brief drinks' });
    await sheet.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(sheet.getByText(/Public menus are unchanged\./)).toBeVisible();
    await sheet.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(
        page.getByRole('searchbox', { name: 'Search products' }),
    ).toBeFocused();
    await expect(
        page.getByRole('button', { name: 'Brief taco', exact: true }),
    ).toHaveCount(0);
    await other.close();
});
