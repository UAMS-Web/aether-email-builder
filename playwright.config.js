import { defineConfig, devices } from '@playwright/test';

// Browser screenshots of the golden compiled emails (UAMS-Web/aether-email-builder#42). The
// baselines are made and compared on the CI's Linux runner only, because a screenshot depends on
// the platform's fonts and rendering: the platform is in each baseline's file name, so a run on
// Windows or macOS finds no baseline rather than a false difference. `docs/DEVELOPMENT.md` says how
// to refresh them.
export default defineConfig({
    testDir: 'tests/Browser',
    snapshotPathTemplate: '{testDir}/screenshots/{arg}-{platform}{ext}',
    fullyParallel: true,
    forbidOnly: !!process.env.CI,
    retries: 0,
    reporter: process.env.CI ? [['list'], ['html', { open: 'never', outputFolder: 'playwright-report' }]] : 'list',
    outputDir: 'test-results',
    expect: {
        toHaveScreenshot: { maxDiffPixels: 0, animations: 'disabled' },
    },
    projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
