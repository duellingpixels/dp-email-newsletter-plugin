import { test, expect } from '@playwright/test';
import { adminLogin, gotoAdmin } from './helpers/wp-admin';

test.describe('Subscribers admin', () => {
      test('list loads and bulk action disabled/enabled', async ({ page }) => {
            await adminLogin(page);
            await gotoAdmin(page, 'admin.php?page=emailit-subscribers');
            await expect(page.getByRole('heading', { name: 'Subscribers' })).toBeVisible();

            const applyBtn = page.locator('#apply-bulk-action');
            await expect(applyBtn).toBeDisabled();

            const firstCheckbox = page.locator('tbody input[name="subscriber[]"]').first();
            if (await firstCheckbox.count()) {
                  await firstCheckbox.check();
                  await expect(applyBtn).toBeEnabled();
            }
      });
});







