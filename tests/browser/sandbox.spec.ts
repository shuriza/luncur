import { expect, test } from '@playwright/test';

/**
 * The isolation promise, checked in a real browser.
 *
 * Uploaded content is served under a sandbox CSP without `allow-same-origin`.
 * The claim is that such content cannot reach the application's cookies or
 * storage even when it shares the origin — a claim only a browser can settle,
 * because it is the browser that enforces the sandbox. An HTTP test can assert
 * the header is present; only this can assert the header actually isolates.
 */
const SLUG = 'browser-fixture';

test.describe('served content isolation', () => {
    test('content is served with a sandbox CSP and without frame-busting headers', async ({
        request,
    }) => {
        const response = await request.get(`/s/${SLUG}/`);
        expect(response.status()).toBe(200);

        const csp = response.headers()['content-security-policy'] ?? '';
        expect(csp).toContain('sandbox');
        // Without `allow-same-origin` the frame gets an opaque origin.
        expect(csp).not.toContain('allow-same-origin');
        expect(csp).toContain("frame-ancestors 'self'");

        // The application's frame-busting header must not be on content, or the
        // preview could not embed the very page it serves.
        expect(response.headers()['x-frame-options']).toBeUndefined();
    });

    test('content cannot read application cookies or storage', async ({
        page,
    }) => {
        // Give the browser a cookie on the application origin, then load served
        // content from that same origin. If the sandbox did not isolate it, the
        // document could read this cookie.
        await page.context().addCookies([
            {
                name: 'luncur_probe',
                value: 'secret',
                url: 'http://127.0.0.1:8001/',
            },
        ]);

        await page.goto(`/s/${SLUG}/`);

        // The fixture renders; the sandbox does not block the document itself.
        await expect(page.locator('#fixture')).toHaveText('Fixture content');

        const probe = await page.evaluate(() => {
            let cookie = 'read';
            let storage = 'read';

            try {
                cookie = document.cookie;
            } catch (error) {
                cookie = `threw:${(error as Error).name}`;
            }

            try {
                storage = String(localStorage.length);
            } catch (error) {
                storage = `threw:${(error as Error).name}`;
            }

            return { cookie, storage };
        });

        // An opaque origin throws on both, rather than returning empty values.
        expect(probe.cookie).toMatch(/^threw:/);
        expect(probe.storage).toMatch(/^threw:/);
        expect(probe.cookie).not.toContain('secret');
    });
});

test.describe('session isolation', () => {
    test("a signed-in visitor's session cookie is unreadable from served content", async ({
        page,
    }) => {
        // Signing in really happens in the browser, so the session cookie this
        // test then tries to steal is a genuine one rather than a header.
        await page.goto('/login');
        await page.locator('input[name="email"]').fill('browser@example.com');
        await page.locator('input[name="password"]').fill('password');
        await page.locator('[data-test="login-button"]').click();

        await expect(page).toHaveURL(/\/dashboard/);
        await expect(page.locator('body')).toContainText('Browser Fixture');

        const cookies = await page.context().cookies();
        // The name is derived from APP_NAME, so match the session by shape
        // rather than hard-coding it.
        const session = cookies.find((cookie) =>
            cookie.name.endsWith('-session'),
        );
        expect(
            session,
            'the dashboard must be backed by a session cookie',
        ).toBeDefined();

        // Same origin, same browser, an authenticated session in reach — the
        // sandbox is the only thing standing between the content and it.
        await page.goto(`/s/${SLUG}/`);
        await expect(page.locator('#fixture')).toHaveText('Fixture content');

        const stolen = await page.evaluate(() => {
            try {
                return `read:${document.cookie}`;
            } catch (error) {
                return `threw:${(error as Error).name}`;
            }
        });

        expect(stolen).toMatch(/^threw:/);
        expect(stolen).not.toContain('luncur_session');

        // The application's own session survives the visit, so the isolation is
        // one-way: content cannot read up, but the visitor is still signed in.
        await page.goto('/dashboard');
        await expect(page.locator('body')).toContainText('Browser Fixture');
    });
});
