import { expect, test } from '@playwright/test';
import { browserFixture, signIn } from './fixtures';

/**
 * A verified custom domain, checked in a real browser.
 *
 * The HTTP suite already proves the routing: the right host serves the site, an
 * unverified one 404s, and the canonical header is correct. What it cannot prove
 * is the claim that matters most and is enforced by the browser alone — that
 * content served on someone else's hostname is still isolated from the visitor's
 * session with this application.
 *
 * `www.browser-fixture.test` is resolved to the test server through Chromium's
 * own resolver, so the request really arrives with that Host header.
 */
const HOST = browserFixture.customHost;

// Resolve the fixture hostname to the test server, so the request really arrives
// with that Host header instead of a loopback one.
test.use({
    launchOptions: {
        args: [`--host-resolver-rules=MAP ${HOST} 127.0.0.1`],
    },
});

test.describe('verified custom domain', () => {
    test('visitors unlock each host separately and load nested styles in the sandbox', async ({
        page,
        browser,
        baseURL,
    }) => {
        await signIn(page);
        await page.goto(`/projects/${browserFixture.projectId}?tab=settings`);
        const password = 'kunci-pengunjung';
        await page.getByLabel('Kata sandi baru').fill(password);
        await page.getByLabel('Ulangi kata sandi').fill(password);
        await page.getByRole('button', { name: 'Pasang kata sandi' }).click();
        const remove = page.getByRole('button', { name: 'Lepas kata sandi' });
        await expect(remove).toBeVisible();

        const visitor = await browser.newPage();
        const origin = new URL(baseURL ?? '');
        try {
            for (const url of [
                `${origin.origin}/s/${browserFixture.slug}/`,
                `http://${HOST}:${origin.port}/`,
            ]) {
                await visitor.goto(url);
                await expect(visitor.getByRole('heading')).toHaveText(
                    'Situs ini terkunci',
                );
                await visitor.getByLabel('Kata sandi').fill(password);
                await visitor
                    .getByRole('button', { name: 'Buka situs' })
                    .click();
                const heading = visitor.locator('#fixture');
                await expect(heading).toHaveText('Fixture content');
                await expect
                    .soft(heading, url)
                    .toHaveCSS('color', 'rgb(23, 91, 147)');
            }
        } finally {
            await visitor.close();
            page.once('dialog', (dialog) => dialog.accept());
            await remove.click();
            await expect(
                page.getByRole('button', { name: 'Pasang kata sandi' }),
            ).toBeVisible();
        }
    });

    test('serves the site on the custom host', async ({ page, baseURL }) => {
        const origin = new URL(baseURL ?? '');
        const url = `http://${HOST}:${origin.port}/`;

        const response = await page.goto(url);

        expect(response?.status()).toBe(200);
        await expect(page.locator('#fixture')).toHaveText('Fixture content');
    });

    test('is isolated from the application session even on the custom host', async ({
        page,
        baseURL,
    }) => {
        const origin = new URL(baseURL ?? '');
        const url = `http://${HOST}:${origin.port}/`;

        // Sign in on the application host first, so the session this test then
        // tries to steal is a real one the browser is holding.
        await page.goto('/login');
        await page.locator('input[name="email"]').fill(browserFixture.email);
        await page
            .locator('input[name="password"]')
            .fill(browserFixture.password);
        await page.locator('[data-test="login-button"]').click();
        await expect(page).toHaveURL(/\/dashboard/);

        // Content on a host the visitor does not own must not be able to read
        // the session either: the sandbox travels with the content, not with the
        // hostname that happens to serve it.
        await page.goto(url);
        await expect(page.locator('#fixture')).toHaveText('Fixture content');

        const stolen = await page.evaluate(() => {
            try {
                return `read:${document.cookie}`;
            } catch (error) {
                return `threw:${(error as Error).name}`;
            }
        });

        expect(stolen).toMatch(/^threw:/);
    });
});
