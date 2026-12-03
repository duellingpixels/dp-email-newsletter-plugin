import { test, expect } from '@playwright/test';
import { adminLogin, gotoAdmin } from './helpers/wp-admin';

test.describe('Settings', () => {
      test('provider selection exists and can be saved', async ({ page }) => {
            await adminLogin(page);
            await gotoAdmin(page, 'admin.php?page=emailit-wp-settings&tab=general');

            const providerSelect = page.locator('select[name="emailit_wp_settings[email_provider]"]');
            await expect(providerSelect).toBeVisible();

            // Change value if possible
            const options = await providerSelect.locator('option').allTextContents();
            if (options.length > 1) {
                  await providerSelect.selectOption({ index: 0 });
                  await page.click('button[type="submit"], input[type="submit"]');
                  await expect(page).toHaveURL(/emailit-wp-settings/);
            }
      });
});







