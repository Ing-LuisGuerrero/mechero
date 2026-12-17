import { expect, test, type BrowserContext, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { visibleSections } from '../../resources/js/lib/service-sections';

test('Service starts with the first authorized working destination in menu order', () => {
    const screen = () => null;
    const all = {
        Caja: screen,
        Preparación: screen,
        Pedidos: screen,
        Mesas: screen,
    };
    expect(
        visibleSections(['Caja', 'Preparación', 'Pedidos', 'Mesas'], all).map(
            (s) => s.name,
        ),
    ).toEqual(['Mesas', 'Pedidos', 'Preparación', 'Caja']);
    expect(
        visibleSections(['Caja', 'Preparación'], all).map((s) => s.name),
    ).toEqual(['Preparación', 'Caja']);
    expect(visibleSections(['Mesas'], { Caja: screen })).toEqual([]);
    expect(visibleSections([], all)).toEqual([]);
});

test('entry alone opens an empty workspace and sign-out protects the previous branch URL', async ({
    page,
}) => {
    await page.goto('/service');
    await signIn(page, 'alma-vidal@example.test');
    await page.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    const empty = page.getByText('Sin funciones asignadas');
    await expect(empty).toBeVisible();
    const url = page.url();
    const signOut = page.getByRole('button', { name: 'Sign out of Service' });
    for (const width of [1280, 360, 320]) {
        await page.setViewportSize({ width, height: 740 });
        await expect(page.getByText('Alma Vidal')).toBeVisible();
        await expect(page.getByText('Casa Cobre')).toBeVisible();
        await expect(page.getByText('Centro')).toBeVisible();
        await expect(page.getByRole('navigation')).toHaveCount(0);
        await expect(
            page.getByRole('link', { name: 'Switch branch' }),
        ).toBeInViewport();
        await expect(signOut).toBeInViewport();
    }
    await signOut.click();
    await expect(page).toHaveURL('/service-login');
    await expect(page.getByLabel('Email address')).toBeVisible();
    await page.goto(url);
    await expect(page).toHaveURL(/\/service-login\?/);
    await expect(empty).toHaveCount(0);
});

async function signIn(page: Page, email: string) {
    await page.getByLabel('Email address').fill(email);
    await page.locator('#password').fill('password');
    await page.locator('button[type=submit]').click();
}

test('the owner sees applied tables by zone in both layouts', async ({
    page,
}) => {
    await page.goto('/service');
    await signIn(page, 'terminal@example.test');
    await page.getByRole('link', { name: 'Centro at Casa Cobre' }).click();
    await expect(page.getByRole('button', { name: 'Mesas' })).toHaveAttribute(
        'aria-pressed',
        'true',
    );
    const tables = page.getByRole('listitem');
    const filters = page.getByRole('group', { name: 'Filter by zone' });
    const selector = page.getByRole('group', { name: 'Table view' });
    for (const width of [1280, 360, 320]) {
        await page.setViewportSize({ width, height: 740 });
        const row = (await filters.boundingBox())!;
        const toggle = (await selector.boundingBox())!;
        expect(row.y + row.height / 2).toBeCloseTo(
            toggle.y + toggle.height / 2,
        );
        await expect(selector).toBeInViewport({ ratio: 1 });
        for (const name of ['Floor', 'List']) {
            await page.getByRole('button', { name, exact: true }).click();
            await expect(page.getByText('3 free / 3 total')).toBeVisible();
            await expect(tables.locator('strong')).toHaveText([
                '2',
                '10',
                'Window',
            ]);
            await expect(tables.nth(0)).toContainText('4 seats');
            await expect(tables.nth(1)).toContainText('6 seats');
            await expect(tables.nth(2)).not.toContainText('seats');
            await expect(
                page.getByText('Available', { exact: true }),
            ).toHaveCount(3);
            await page.getByRole('button', { name: 'Patio' }).click();
            await expect(tables).toHaveCount(2);
            await expect(page.getByText('2 free / 2 total')).toBeVisible();
            await page.getByRole('button', { name: 'No zone' }).click();
            await expect(tables.locator('strong')).toHaveText(['Window']);
            await page.getByRole('button', { name: 'All zones' }).click();
            expect(
                await page.evaluate(() => document.documentElement.scrollWidth),
            ).toBe(width);
        }
    }
    await page.setViewportSize({ width: 320, height: 340 });
    await page.getByRole('button', { name: 'Floor', exact: true }).click();
    await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
    await expect(
        page.getByRole('heading', { name: 'Tables' }),
    ).not.toBeInViewport();
    await expect(filters).toBeInViewport({ ratio: 1 });
    await expect(selector).toBeInViewport({ ratio: 1 });
    await page.getByRole('button', { name: 'Patio' }).click();
    await expect(tables.first()).toBeInViewport({ ratio: 1 });
});

test('an employee can set and replace a restaurant PIN without knowing the old PIN', async ({
    page,
}) => {
    await page.goto('/login');
    await signIn(page, 'service@example.test');
    const manage = page.getByRole('link', { name: 'Manage PIN at Casa Verde' });
    const submit = async (pin: string) => {
        await page.getByLabel('New PIN', { exact: true }).fill(pin);
        await page.getByLabel('Confirm new PIN').fill(pin);
        await page.getByLabel('Your account password').fill('password');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
    };
    await manage.click();
    await expect(
        page.getByRole('heading', { name: 'Set your Service PIN' }),
    ).toBeVisible();
    await submit('047293');
    await manage.click();
    await expect(
        page.getByRole('heading', { name: 'Replace your Service PIN' }),
    ).toBeVisible();
    await submit('047293');
    await expect(page.getByRole('alert')).toContainText(
        'Choose a different Service PIN',
    );
    await expect(page.locator('#service_pin')).toHaveValue('');
    await expect(page.locator('#password')).toHaveValue('');
    await submit('837024');
    await expect(manage).toBeVisible();
    await page.getByRole('link', { name: 'Manage PIN at Casa Roja' }).click();
    await expect(
        page.getByRole('heading', { name: 'Set your Service PIN' }),
    ).toBeVisible();
});

async function expectAreaCookies(context: BrowserContext, ...names: string[]) {
    const cookies = (await context.cookies()).filter(({ name }) =>
        name.startsWith('__Host-mechero_'),
    );
    expect(cookies.map(({ name }) => name).sort()).toEqual(
        names.map((name) => `__Host-mechero_${name}`).sort(),
    );
    for (const { value: _, ...attributes } of cookies) {
        expect(attributes).toMatchObject({
            domain: 'localhost',
            path: '/',
            secure: true,
            httpOnly: true,
            sameSite: 'Lax',
            expires: -1,
        });
    }
}

test('Service MFA can finish independently while Fortify awaits a second factor', async ({
    page,
    context,
}) => {
    const service = await context.newPage();
    await page.goto('/login?dashboard=1');
    await signIn(page, 'both-areas@example.test');
    await expect(page.getByLabel('Authenticator code')).toBeVisible();
    await service.goto('/service-login');
    await signIn(service, 'both-areas@example.test');
    await expect(service.getByLabel('Authenticator code')).toBeVisible();
    await expect(page).toHaveURL('/two-factor-challenge');
    await expectAreaCookies(context, 'personal_service_pending');
    await service.getByRole('button', { name: 'Use a recovery code' }).click();
    await service.getByLabel('Recovery code').fill('browser-recovery-code');
    await service.getByRole('button', { name: 'Verify code' }).click();
    await expect(service.getByText(/No branches are available/)).toBeVisible();
    await expectAreaCookies(context, 'personal_service');
    await page.goto('/dashboard');
    await expect(page).toHaveURL('/login?dashboard=1');
});

test('Service requires a branch choice and signs out its tabs without ending Dashboard or account access', async ({
    page,
    context,
}) => {
    await page.goto('/login');
    await signIn(page, 'service@example.test');
    await page.getByRole('link', { name: /Service.*Casa Verde/ }).click();
    await expect(page).toHaveURL(/\/service-login\?restaurant=casa-verde$/);
    await signIn(page, 'service@example.test');
    await expect(
        page.getByRole('heading', { name: 'Choose a branch' }),
    ).toBeVisible();
    const otherRestaurant = page.getByRole('heading', { name: 'Casa Roja' });
    await expect(otherRestaurant).toHaveCount(0);
    await page.getByText('All restaurants').click();
    await expect(otherRestaurant).toBeVisible();
    await page.getByRole('link', { name: 'Mirador at Casa Verde' }).click();
    await expect(page.getByRole('heading', { name: 'Mirador' })).toBeVisible();
    const dashboard = await context.newPage();
    await dashboard.goto('/login?dashboard=1');
    await expect(dashboard.getByText('Casa Verde')).toBeVisible();
    await expectAreaCookies(context, 'personal_service');
    const other = await context.newPage();
    await other.goto('/service');
    await other.getByRole('link', { name: 'Centro at Casa Verde' }).click();
    await expect(other.getByRole('heading', { name: 'Centro' })).toBeVisible();
    await other.getByText('Switch branch').click();
    await other.getByRole('link', { name: 'Plaza at Casa Roja' }).click();
    await expect(other.getByRole('heading', { name: 'Plaza' })).toBeVisible();
    await expect(other.locator('body')).not.toContainText(/Centro|Casa Verde/);
    await other.getByText('Sign out of Service').click();
    await expect(other).toHaveURL(/\/service-login$/);
    await expect(page).toHaveURL(/\/service-login$/);
    await expectAreaCookies(context);
    await dashboard.reload();
    await expect(dashboard.getByText('Casa Verde')).toBeVisible();
    await page.goto('/settings/profile');
    await expect(page.locator('#email')).toHaveValue('service@example.test');
});

test('Service opens and signs out across tabs without BroadcastChannel', async ({
    page,
    context,
}) => {
    await context.addInitScript(() => {
        Reflect.deleteProperty(window, 'BroadcastChannel');
    });
    await page.goto('/service');
    await signIn(page, 'service@example.test');
    await page.getByRole('link', { name: 'Mirador at Casa Verde' }).click();
    await expect(page.getByRole('heading', { name: 'Mirador' })).toBeVisible();

    const other = await context.newPage();
    await other.goto('/service');
    await expect(
        other.getByRole('heading', { name: 'Choose a branch' }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Sign out of Service' }).click();
    await expect(page).toHaveURL('/service-login');
    await expect(other).toHaveURL('/service-login');
    await expectAreaCookies(context);
});

test('a direct branch survives sign-in even if another tab requests a different restaurant', async ({
    page,
    context,
}) => {
    await page.goto('/service');
    await signIn(page, 'service@example.test');
    const branch = await page
        .getByRole('link', { name: 'Plaza at Casa Roja' })
        .getAttribute('href');
    await page.getByText('Sign out of Service').click();
    await expect(page).toHaveURL(/\/service-login$/);
    await page.goto(branch!);
    const other = await context.newPage();
    await other.goto('/service/restaurants/casa-verde/branches');
    await signIn(page, 'service@example.test');
    await expect(page.getByRole('heading', { name: 'Plaza' })).toBeVisible();
    await page.goto('/casa-verde/dashboard');
    await signIn(page, 'service@example.test');
    await expect(page.getByText('Choose another restaurant')).toBeVisible();
    await expect(page).toHaveURL(/\/casa-verde\/dashboard$/);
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
        await expect(page).toHaveURL(/\/service\?unavailable=1$/);
        await expect(
            page.getByText(/Service is unavailable at that location/),
        ).toBeVisible();
        await expect(
            page.getByRole('link', { name: 'Centro at Casa Verde' }),
        ).toBeVisible();
        await expect(page.getByText(/Mirador/)).toHaveCount(0);
    } finally {
        setActive(true);
    }
});
