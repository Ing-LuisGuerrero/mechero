import { expect, test } from '@playwright/test';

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
    await expect(
        page.getByText('Profile complete. The branch still needs activation.'),
    ).toBeVisible();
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
