import { test, expect } from '@playwright/test';

test.describe('Snapsay E2E smoke', () => {
  test.skip(!process.env.WP_BASE_URL, 'Requires running wp-env / WordPress instance');

  test('site homepage responds', async ({ page }) => {
    const response = await page.goto('/');
    expect(response?.ok()).toBeTruthy();
  });
});
