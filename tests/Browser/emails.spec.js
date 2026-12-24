import { readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test, expect } from '@playwright/test';

// Each golden compiled email under tests/Fixtures/email, captured at a phone and a desktop
// width, in light and in dark mode. The golden files pin the HTML byte for byte; these pin how a
// browser draws it. Remote images are refused, so a screenshot never depends on the network and
// shows what a client that blocks images shows. What a browser cannot show (Outlook for Windows,
// Gmail's rewriting and clipping, forced dark-mode inversion) is listed in docs/DEVELOPMENT.md.

const fixtures = fileURLToPath(new URL('../Fixtures/email/', import.meta.url));
const emails = readdirSync(fixtures).filter((file) => file.endsWith('.html')).sort();

const views = [
    { name: 'narrow-light', width: 375, colorScheme: 'light' },
    { name: 'wide-light', width: 700, colorScheme: 'light' },
    { name: 'narrow-dark', width: 375, colorScheme: 'dark' },
    { name: 'wide-dark', width: 700, colorScheme: 'dark' },
];

test('finds the golden emails', () => {
    expect(emails).toEqual(['button.html', 'newsletter.html', 'two-column.html', 'wrapper.html']);
});

for (const email of emails) {
    for (const view of views) {
        test(`${email} draws as its baseline, ${view.name}`, async ({ page }) => {
            // Refuse every request, so remote images fail as they do in a client that blocks them
            await page.route('**/*', (route) => route.abort());
            await page.setViewportSize({ width: view.width, height: 800 });
            await page.emulateMedia({ colorScheme: view.colorScheme });
            await page.setContent(readFileSync(fixtures + email, 'utf8'), { waitUntil: 'load' });

            await expect(page).toHaveScreenshot(`${email.replace(/\.html$/, '')}-${view.name}.png`, { fullPage: true });
        });
    }
}
