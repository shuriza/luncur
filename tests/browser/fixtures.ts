import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';

/**
 * The fixture the seeder published, read once per run.
 *
 * The project is addressed by its ULID, which no run can predict, so the seeder
 * writes it out (see `BrowserFixturesSeeder`) rather than any spec hard-coding
 * a value that would not survive the next `migrate`.
 */
const fixture = JSON.parse(
    readFileSync(
        resolve(process.cwd(), 'storage/framework/browser-fixtures.json'),
        'utf8',
    ),
) as {
    email: string;
    password: string;
    slug: string;
    projectId: string;
    customHost: string;
};

export const browserFixture = fixture;

/**
 * The absolute origin the test server answers on, which `addCookies` needs and
 * which cannot be hard-coded because the port is chosen per run.
 */
export function browserOrigin(): string {
    return `http://127.0.0.1:${process.env.BROWSER_PORT ?? '8001'}`;
}

/**
 * Signs in as the fixture account and waits for the dashboard, so a spec starts
 * from a session a real form produced rather than an injected cookie.
 */
export async function signIn(page: Page): Promise<void> {
    await page.goto('/login');
    await page.locator('input[name="email"]').fill(fixture.email);
    await page.locator('input[name="password"]').fill(fixture.password);
    await page.locator('[data-test="login-button"]').click();
    await expect(page).toHaveURL(/\/dashboard/);
}
