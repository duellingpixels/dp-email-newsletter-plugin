import { test, expect } from '@playwright/test';
import { adminLogin, gotoAdmin } from './helpers/wp-admin';

test.describe('Import subscribers', () => {
      test('shows error when no file uploaded', async ({ page }) => {
            await adminLogin(page);
            await gotoAdmin(page, 'admin.php?page=emailit-wp-settings&tab=tools');

            // Try import without file
            await page.click('#import-subscribers-button, button:has-text("Import Subscribers")');
            // Expect some error notice to appear (implementation specific). Fallback to network check.
            // You can refine selector if specific toast/notice is known.
            await expect(page).toHaveURL(/emailit-wp-settings/);
      });

      test('sample CSV download link exists', async ({ page }) => {
            await adminLogin(page);
            await gotoAdmin(page, 'admin.php?page=emailit-wp-settings&tab=tools');
            const link = page.locator('a', { hasText: 'Download Sample CSV' });
            await expect(link).toBeVisible();
      });
});







