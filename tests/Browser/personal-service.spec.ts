import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';

async function signIn(page: Page, email: string) {
    await page.getByLabel('Email address').fill(email);
    await page.locator('#password').fill('password');
    await page.locator('button[type=submit]').click();
}

test('Service requires a branch choice and signs out its tabs without ending Dashboard or account access', async ({
    page,
    context,
}) => {
    await page.goto('/login');
    await signIn(page, 'service@example.test');
    await page.getByRole('link', { name: /Service.*Casa Verde/ }).click();
    await expect(page).toHaveURL(/\/service-login$/);
    await signIn(page, 'service@example.test');
    await expect(
        page.getByRole('heading', { name: 'Choose a branch' }),
    ).toBeVisible();
    await page.getByRole('link', { name: 'Mirador at Casa Verde' }).click();
    await expect(page.getByRole('heading', { name: 'Mirador' })).toBeVisible();
    const dashboard = await context.newPage();
    await dashboard.goto('/dashboard-login');
    await signIn(dashboard, 'directory@example.test');
    await expect(dashboard.getByText('Casa Norte')).toBeVisible();
    const other = await context.newPage();
    await other.goto('/service');
    await other.getByRole('link', { name: 'Centro at Casa Verde' }).click();
    await expect(other.getByRole('heading', { name: 'Centro' })).toBeVisible();
    await other.getByText('Switch branch').click();
    await other.getByText('Sign out of Service').click();
    await expect(other).toHaveURL(/\/service-login$/);
    await expect(page).toHaveURL(/\/service-login$/);
    await dashboard.reload();
    await expect(dashboard.getByText('Casa Norte')).toBeVisible();
    await page.goto('/settings/teams');
    await expect(
        page.getByRole('link', { name: /Service.*Casa Verde/ }),
    ).toBeVisible();
});

test('Service offers account navigation and sign-out when no branches are available', async ({
    page,
}) => {
    await page.goto('/service');
    await signIn(page, 'idle@example.test');
    await expect(page.getByText(/No branches are available/)).toBeVisible();
    await expect(page.getByText('Account and teams')).toHaveAttribute(
        'href',
        '/settings/teams',
    );
    await page.getByText('Sign out of Service').click();
    await expect(page).toHaveURL(/\/service-login$/);
});

test('resuming Service after a branch closes returns to the remaining choices without selecting one', async ({
    page,
}) => {
    await page.goto('/service');
    await signIn(page, 'service@example.test');
    await page.getByRole('link', { name: 'Mirador at Casa Verde' }).click();
    await expect(page.getByRole('heading', { name: 'Mirador' })).toBeVisible();
    const setActive = (active: boolean) =>
        execFileSync('php', [
            '-r',
            `
        $db = new PDO('sqlite:'.getenv('MECHERO_BROWSER_DATABASE'));
        $db->exec("UPDATE branches SET is_active = ${Number(active)} WHERE slug = 'mirador' AND restaurant_id = (SELECT id FROM teams WHERE slug = 'casa-verde')");
    `,
        ]);
    setActive(false);
    try {
        await page.evaluate(() =>
            document.dispatchEvent(new Event('visibilitychange')),
        );
        await expect(page).toHaveURL(/\/service$/);
        await expect(
            page.getByRole('link', { name: 'Centro at Casa Verde' }),
        ).toBeVisible();
        await expect(page.getByText(/Mirador/)).toHaveCount(0);
    } finally {
        setActive(true);
    }
});
