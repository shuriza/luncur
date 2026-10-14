import { expect, test } from '@playwright/test';
import { browserFixture, signIn } from './fixtures';

/**
 * The editor workspace, checked in a real browser.
 *
 * Two behaviours here live entirely in the browser and therefore have no HTTP
 * test at all: drafts are mirrored to IndexedDB so a reload does not lose work,
 * and the preview embeds served content in a sandboxed frame. Both are claims
 * about what the browser does, so only a browser can settle them.
 */
test.describe('editor workspace', () => {
    test('a draft survives a reload before it is saved', async ({ page }) => {
        await signIn(page);

        await page.goto(`/projects/${browserFixture.projectId}?tab=files`);
        await expect(
            page.getByRole('button', { name: 'File & editor' }),
        ).toBeVisible();

        // Open the one file the fixture ships.
        await page.getByLabel('Pilih index.html').click();

        const editor = page.locator('.cm-content').first();
        await editor.click();
        await page.keyboard.press('Control+A');
        await page.keyboard.type('<h1>draft survives reload</h1>');

        // The save button only enables once something is actually pending.
        await expect(
            page.getByRole('button', { name: 'Simpan revisi kerja' }),
        ).toBeEnabled();

        // Nothing has reached the server yet — the draft is local state flushed
        // to IndexedDB, which is what an HTTP test cannot observe. The flush is
        // debounced, so reload only once it has certainly run; reloading sooner
        // races the timer and finds an empty store.
        await expect(
            page.getByText('1 file berubah', { exact: false }),
        ).toBeVisible();
        await page.waitForTimeout(1000);

        await page.reload();
        await page.getByLabel('Pilih index.html').click();

        // The editor keeps the file as served until the visitor accepts the
        // recovered draft, so a stale revision cannot be merged by accident.
        await expect(page.locator('.cm-content').first()).toContainText(
            'Fixture content',
        );

        await page.getByRole('button', { name: 'Pulihkan' }).click();

        await expect(page.locator('.cm-content').first()).toContainText(
            'draft survives reload',
        );
    });

    test('the preview embeds served content in a sandboxed frame', async ({
        page,
    }) => {
        await signIn(page);

        await page.goto(`/projects/${browserFixture.projectId}?tab=preview`);

        const frame = page.locator('iframe[title^="Preview"]').first();
        await expect(frame).toBeVisible();

        // The same content the public URL serves, embedded deliberately — and
        // the frame is sandboxed without `allow-same-origin`, so it cannot
        // reach the application that embedded it.
        const sandbox = await frame.getAttribute('sandbox');
        expect(sandbox).toContain('allow-scripts');
        expect(sandbox).not.toContain('allow-same-origin');

        // The frame really renders the site rather than an error page.
        const rendered = await page
            .frameLocator('iframe[title^="Preview"]')
            .locator('#fixture')
            .textContent();
        expect(rendered).toBe('Fixture content');
    });
});
